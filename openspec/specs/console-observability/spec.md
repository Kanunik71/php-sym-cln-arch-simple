# Console Observability Specification

## Purpose

Контракт структурированных логов консольных команд: отдельный канал `command`, событие завершения прогона с длительностью и кодом возврата, сводки фоновых задач без idle-шума и видимость сбоев доставки и декодирования transactional outbox.

## Requirements

### Requirement: Канал логов консольных команд

The API SHALL записывать логи консольных команд в отдельный канал `command`. В prod записи канала `INFO` и выше SHALL сохраняться в отдельный JSON-лог независимо от наличия ошибки; `DEBUG`-записи могут отсекаться порогом. Записи канала `command` SHALL NOT запускать дублирующий alert по ошибке команды, а dev-консоль SHALL NOT дублировать их в stderr.

#### Scenario: Успешный прогон с работой сохраняется в логе

- **GIVEN** prod-конфигурация логирования и команда, выполнившая работу
- **WHEN** команда пишет `INFO`-сводку в канал `command`
- **THEN** запись сохранена в отдельном JSON-логе канала `command`, даже если error-цепочка не срабатывала

#### Scenario: Ошибка команды не дублирует alert

- **GIVEN** команда упала с необработанным исключением
- **WHEN** ошибка логируется каналом `command` и существующим механизмом логирования ошибок консоли
- **THEN** alert-письмо формируется существующим механизмом логирования ошибок консоли, а запись канала `command` пишется только в лог канала и не запускает alert повторно

#### Scenario: Dev console не дублирует логи команд

- **GIVEN** dev-конфигурация логирования
- **WHEN** команда пишет `INFO`/`WARNING`-запись в канал `command`
- **THEN** запись попадает в файл логов, а dev-консоль её не выводит

### Requirement: Устойчивость к сбою записи лога

The API SHALL NOT менять результат консольной команды, код возврата, stdout, разметку `last_error`/lease и обработку остальных интентов outbox из-за сбоя записи в канал `command`.

#### Scenario: Сбой записи в лог на команде

- **GIVEN** запись в канал `command` падает с исключением
- **WHEN** команда логирует `INFO`/`WARNING`-сводку или журналируется завершение её прогона
- **THEN** stdout и код возврата команды совпадают с обычным прогоном без сбоя записи

#### Scenario: Сбой записи в лог в outbox

- **GIVEN** запись в канал `command` падает с исключением
- **WHEN** relay или claim логирует провал доставки или декодирования интента
- **THEN** интент помечается failed/processed по обычным правилам, lease освобождается или не теряется, остальные интенты батча обрабатываются

### Requirement: Событие завершения прогона

The API SHALL на каждое выполнение консольной команды (включая служебные команды, например `cache:clear`) писать в канал `command` запись завершения с полями `command`, `run_id`, `outcome`, `exit_code`, `duration_ms`. Без исключения запись SHALL быть уровня `DEBUG`; с необработанным исключением — `ERROR` с полем `exception`.

#### Scenario: Успешное завершение

- **GIVEN** команда выполняется и возвращает `SUCCESS`
- **WHEN** прогон завершён
- **THEN** на уровне `DEBUG` записано событие с `outcome = success`, `exit_code = 0`, уникальным `run_id` и `duration_ms >= 0`

#### Scenario: Необработанное исключение

- **GIVEN** выполнение команды прерывается необработанным исключением
- **WHEN** прогон завершается с ошибкой
- **THEN** на уровне `ERROR` записано событие с `outcome = failure`, ненулевым `exit_code`, `duration_ms >= 0` и исходным `exception`

#### Scenario: Команда вернула FAILURE без исключения

- **GIVEN** команда штатно возвращает `FAILURE` (данные не найдены)
- **WHEN** прогон завершён
- **THEN** событие завершения остаётся на уровне `DEBUG` с `outcome = failure` и соответствующим `exit_code`, без поля `exception`

#### Scenario: Служебная команда

- **GIVEN** выполняется служебная команда, например `cache:clear`
- **WHEN** она завершается без исключения
- **THEN** пишется `DEBUG`-событие завершения с `command = cache:clear`, `run_id`, `outcome`, `exit_code` и `duration_ms`

### Requirement: Сводки фоновых задач без idle-шума

The API SHALL писать `INFO`-сводку фоновой команды только при выполненной работе: `app:users:cleanup-deleted` — с `purged`, `app:files:cleanup-tmp`, `app:files:cleanup-uploads` и `app:auth:cleanup-refresh-tokens` — с `deleted`, `app:outbox:relay` — с `processed`. При нулевом счётчике `INFO`-запись SHALL NOT писаться; в каждой сводке SHALL быть поле `command`.

#### Scenario: Очистка пользователей выполнила работу

- **GIVEN** есть soft-deleted пользователи для физической очистки
- **WHEN** выполняется `app:users:cleanup-deleted`
- **THEN** написана `INFO`-запись с `command = app:users:cleanup-deleted` и `purged > 0`

#### Scenario: Пустой прогон фоновой очистки

- **GIVEN** подходящих записей нет
- **WHEN** выполняется любая из команд `app:users:cleanup-deleted`, `app:files:cleanup-tmp`, `app:files:cleanup-uploads`, `app:auth:cleanup-refresh-tokens` или `app:outbox:relay`
- **THEN** `INFO`-сводка не пишется; остаётся только `DEBUG`-событие завершения прогона (`command`, `run_id`, `outcome`, `exit_code`, `duration_ms`)

#### Scenario: Очистка временных файлов выполнила работу

- **GIVEN** есть временные файлы старше TTL
- **WHEN** выполняется `app:files:cleanup-tmp`
- **THEN** написана `INFO`-запись с `command = app:files:cleanup-tmp` и `deleted > 0`

#### Scenario: Очистка upload-сессий выполнила работу

- **GIVEN** есть устаревшие upload-сессии
- **WHEN** выполняется `app:files:cleanup-uploads`
- **THEN** написана `INFO`-запись с `command = app:files:cleanup-uploads` и `deleted > 0`

#### Scenario: Очистка refresh-токенов выполнила работу

- **GIVEN** есть просроченные или отозванные refresh-токены старше retention
- **WHEN** выполняется `app:auth:cleanup-refresh-tokens`
- **THEN** написана `INFO`-запись с `command = app:auth:cleanup-refresh-tokens` и `deleted > 0`

#### Scenario: Relay обработал интенты

- **GIVEN** в outbox есть готовые интенты
- **WHEN** выполняется `app:outbox:relay`
- **THEN** написана `INFO`-запись с `command = app:outbox:relay` и `processed > 0`

### Requirement: Логирование ручного пересчёта

The API SHALL логировать команду `app:task-groups:recalculate <id>`: при успехе — `INFO` с `command` и `task_group_id`, при отсутствии группы — `WARNING` с теми же полями. Код возврата и вывод `writeln` при этом не меняются.

#### Scenario: Пересчёт найденной группы

- **GIVEN** группа задач с переданным id существует
- **WHEN** выполняется `app:task-groups:recalculate <id>`
- **THEN** написана `INFO`-запись с `command = app:task-groups:recalculate` и `task_group_id = <id>`

#### Scenario: Группа не найдена

- **GIVEN** группы задач с переданным id нет
- **WHEN** выполняется `app:task-groups:recalculate <id>`
- **THEN** написана `WARNING`-запись с `command = app:task-groups:recalculate` и `task_group_id = <id>`, команда возвращает `FAILURE`

### Requirement: Сбои доставки outbox в логах

The API SHALL логировать провал доставки каждого интента outbox в канал `command` с полями `intent_id`, `kind`, `attempt`, `max_attempts`, `exception`. Если `attempt < max_attempts`, запись SHALL быть `WARNING` (`Outbox intent delivery failed.`); при `attempt >= max_attempts` — `ERROR` (`Outbox intent delivery exhausted.`). Остальные интенты батча SHALL обрабатываться как раньше; семантика lease, повторов и разметки ошибки SHALL NOT меняться.

#### Scenario: Провал попытки с повтором

- **GIVEN** интент outbox не доставлен и лимит попыток не исчерпан
- **WHEN** relay завершает батч с ошибкой доставки
- **THEN** написана `WARNING`-запись с `intent_id`, `kind`, `attempt`, `max_attempts` и `exception`; интент помечен к повтору с задержкой, остальные интенты батча обработаны

#### Scenario: Исчерпание попыток

- **GIVEN** интент outbox не доставлен на последней допустимой попытке
- **WHEN** relay завершает батч с ошибкой доставки
- **THEN** написана `ERROR`-запись `Outbox intent delivery exhausted.` с `intent_id`, `kind`, `attempt = max_attempts`, `max_attempts` и `exception`; интент помечен `last_error`/`available_at` как при обычном провале и больше не выбирается условием `attempts < max_attempts`

### Requirement: Сбои декодирования payload outbox в логах

The API SHALL логировать сбой декодирования payload интента при claim в канал `command` с полями `intent_id`, `kind`, `attempt`, `max_attempts`, `exception`: `WARNING` до исчерпания попыток и `ERROR` на последней попытке. Интент SHALL помечаться failed как раньше; остальные интенты батча SHALL возвращаться и обрабатываться.

#### Scenario: Битый payload интента

- **GIVEN** в outbox есть интент с payload, который не декодируется, и лимит попыток не исчерпан
- **WHEN** relay захватывает батч
- **THEN** интент помечен failed, а в канал `command` написана `WARNING`-запись с `intent_id`, `kind`, `attempt`, `max_attempts` и `exception`; валидные интенты батча возвращены для доставки

#### Scenario: Исчерпание попыток декодирования

- **GIVEN** у интента с битым payload последняя допустимая попытка
- **WHEN** relay захватывает батч
- **THEN** интент помечен failed, а в канал `command` написана `ERROR`-запись с `intent_id`, `kind`, `attempt = max_attempts`, `max_attempts` и `exception`
