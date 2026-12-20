# Spec Delta

## Purpose

Контракт структурированных логов консольных команд: отдельный канал `command`, событие завершения прогона с длительностью и кодом возврата, сводки фоновых задач без idle-шума и видимость сбоев доставки transactional outbox.

## ADDED Requirements

### Requirement: Канал логов консольных команд

The API SHALL записывать логи консольных команд в отдельный канал `command`. Записи канала SHALL сохраняться и при успешном прогоне, независимо от наличия ошибки, и не терять alert-цепочку ошибок (уровень `error` и выше).

#### Scenario: Успешный прогон сохраняется в логе

- **GIVEN** команда завершается успешно без ошибок
- **WHEN** формируется запись канала `command`
- **THEN** запись сохранена отдельным обработчиком канала `command`, даже если error-цепочка не срабатывала

#### Scenario: Ошибка команды доходит до alert-цепочки

- **GIVEN** команда упала с необработанным исключением
- **WHEN** пишется запись уровня `error` в канал `command`
- **THEN** запись попадает в обработчик ошибок и в alert-письмо

### Requirement: Событие завершения прогона

The API SHALL на каждое выполнение консольной команды писать запись о завершении прогона в канал `command` с полями контекста `command`, `run_id`, `outcome`, `exit_code`, `duration_ms`. Успешное завершение без исключения SHALL писаться на уровне `DEBUG`; необработанное исключение SHALL писаться на уровне `ERROR` с полем `exception` в контексте.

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

### Requirement: Сводки фоновых задач без idle-шума

The API SHALL писать `INFO`-сводку фоновой команды только при выполненной работе: `app:users:cleanup-deleted` — с полем `purged`, `app:files:cleanup-tmp` — с `deleted`, `app:auth:cleanup-refresh-tokens` — с `deleted`, `app:outbox:relay` — с `processed`. Если счётчик равен нулю, `INFO`-запись SHALL NOT писаться (остаётся только `DEBUG`-событие завершения прогона). В каждой сводке SHALL быть поле `command`.

#### Scenario: Очистка пользователей выполнила работу

- **GIVEN** есть soft-deleted пользователи для физической очистки
- **WHEN** выполняется `app:users:cleanup-deleted`
- **THEN** написана `INFO`-запись с `command = app:users:cleanup-deleted` и `purged > 0`

#### Scenario: Пустой прогон фоновой очистки

- **GIVEN** подходящих записей нет
- **WHEN** выполняется любая из команд `app:users:cleanup-deleted`, `app:files:cleanup-tmp`, `app:auth:cleanup-refresh-tokens` или `app:outbox:relay`
- **THEN** `INFO`-сводка не пишется; остаётся только `DEBUG`-событие завершения с нулевым счётчиком работы

#### Scenario: Очистка временных файлов выполнила работу

- **GIVEN** есть временные файлы старше TTL
- **WHEN** выполняется `app:files:cleanup-tmp`
- **THEN** написана `INFO`-запись с `command = app:files:cleanup-tmp` и `deleted > 0`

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

The API SHALL логировать провал доставки каждого интента outbox в канал `command` с полями `intent_id`, `kind`, `attempt`, `max_attempts`, `exception`. Если `attempt < max_attempts`, запись SHALL быть `WARNING` (`Outbox intent delivery failed.`); при достижении лимита попыток (`attempt >= max_attempts`) — `ERROR` (`Outbox intent delivery exhausted.`). Остальные интенты батча SHALL обрабатываться как раньше; семантика lease, повторов и разметки ошибки SHALL NOT меняться.

#### Scenario: Провал попытки с повтором

- **GIVEN** интент outbox не доставлен и лимит попыток не исчерпан
- **WHEN** relay завершает батч с ошибкой доставки
- **THEN** написана `WARNING`-запись с `intent_id`, `kind`, `attempt`, `max_attempts` и `exception`; интент помечен к повтору с задержкой

#### Scenario: Исчерпание попыток

- **GIVEN** интент outbox не доставлен на последней допустимой попытке
- **WHEN** relay завершает батч с ошибкой доставки
- **THEN** написана `ERROR`-запись `Outbox intent delivery exhausted.` с `intent_id`, `kind`, `attempt = max_attempts`, `max_attempts` и `exception`; сроки и lease обработаны как при обычном провале

