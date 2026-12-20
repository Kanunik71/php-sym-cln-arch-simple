# Design

## Context

Мотивация и границы — в `proposal.md`; наблюдаемый контракт — в
`specs/console-observability/spec.md`.

Текущее состояние, на которое опирается дизайн:

- Шесть команд (`CleanupDeletedUsersConsole`, `CleanupTmpFilesConsole`,
  `CleanupUploadsConsole`, `CleanupRefreshTokensConsole`, `RelayOutboxConsole`,
  `RecalculateTaskGroupsConsole`) только пишут `writeln`; `LoggerInterface` в них не
  инжектируется.
- В prod `config/packages/monolog.yaml` использует `fingers_crossed` с порогом
  `error`: записи ниже `error` буферизуются и выбрасываются без ошибки. Успешный
  прогон команды в логах не виден, счётчиков работы нет.
- Необработанные исключения команд **уже** логируются Symfony:
  `console.error_listener` (`Symfony\Component\Console\EventListener\ErrorListener`)
  пишет `critical` с `exception` в канал `console` (`monolog.logger`), а prod
  `main` (`channels: ["!event"]`) пропускает `console` через
  `fingers_crossed` → `grouped` → `errors` → `mail`. Alert-письмо уже работает;
  ценность нового канала — структурированное событие прогона и успешные сводки,
  а не замена alert-механизма.
- `app:outbox:relay` планируется раз в секунду, `app:users:cleanup-deleted` — раз в
  минуту по умолчанию: `INFO` на каждый пустой прогон недопустим.
- Worker `messenger:consume async scheduler_default` выполняет scheduled-команды
  через `RunCommandMessage` → `Application::run()` на общем `event_dispatcher`.
  Вложенные `COMMAND`/`TERMINATE` приходят поверх внешней команды
  `messenger:consume`, поэтому подписчик завершения обязан быть reentrant.
- `OutboxRelayUseCase` ловит `Throwable` по интенту и сохраняет только
  `getMessage()` в `last_error`; `claimBatch` не возвращает `attempts`, поэтому
  исчерпание `maxAttempts` в логах не видно. При сбое декодирования payload
  `DoctrineOutboxRepository::claimBatch` сам вызывает `markFailed` и интент
  не возвращает — сбой тоже не логируется.
- Стеков метрик/сбора логов в проекте нет.

Архитектурные опоры: `Presentation/AGENTS.md` → «Console»; `Application/AGENTS.md`
→ «UseCase и Service», «Модель», «Port», «Масштаб и batch-переборы»;
`Infrastructure/AGENTS.md` → «Persistence», «Scheduler»; `tests/AGENTS.md`.
Существующий прецедент PSR-3 `LoggerInterface` в Application —
`Service/Notification/Lifecycle/NotificationService`.

## Goals / Non-Goals

**Goals:**

- Структурированный след каждого прогона консольной команды и счётчики
  выполненной работы в канале `command`, без потери успешных прогонов и без
  дублирования существующей alert-цепочки.
- Ошибки доставки и декодирования интентов outbox видны по
  `intent_id`/`attempt`/`max_attempts`; исчерпание попыток отличается от
  повторяемой ошибки.
- Presentation остаётся тонким: завершение прогона и uncaught-исключение — один
  framework-подписчик, доменные счётчики — в командах, где они уже есть.

**Non-Goals:**

- Метрики/Prometheus/OpenTelemetry, доставка логов в сборщик, heartbeat для
  idle-прогонов.
- Изменение cron, stdout-форматов и кодов возврата, логирование HTTP-запросов,
  шагов batch-обходов и каждого обработанного пользователя/файла.
- Изменение схемы БД, async-сообщений, lease/retry-семантики outbox.

## Decisions

### 1. Канал `command` и конфигурация Monolog

Объявляем канал `command` в корне `monolog.yaml`
(`monolog: channels: ["command"]`) — сервис `monolog.logger.command` доступен во
всех окружениях.

В `when@prod`:

- добавляем top-level обработчик `command`: `rotating_file`, путь
  `%kernel.logs_dir%/%kernel.environment%.command.log`, `max_files: 14`,
  `level: info`, `formatter: monolog.formatter.json`, `channels: ["command"]`;
- у `main` меняем каналы на `["!event", "!command"]`, чтобы `ERROR` нового
  подписчика не проходил второй раз через `fingers_crossed` → `errors` → `mail`.
  Существующий `console.error_listener` продолжает писать `critical` в канал
  `console` и формировать единственное alert-письмо; при ошибке команды в
  `prod.log` будет запись Symfony `critical`, а в `command.log` — структурированная
  запись `command`/`ERROR`.

В `when@dev` у `console`-обработчика добавляем `!command`
(`channels: ["!event", "!doctrine", "!console", "!command"]`): логи команд остаются
в `dev.log`, но не дублируются в stderr рядом с `writeln` (существующий
`ConsoleHandler` всё равно пропускает `WARNING+` при обычной verbosity).
В `when@test` у `main` добавляем `!command`
(`channels: ["!event", "!command"]`) и не добавляем обработчик канала: записи
канала `command` не попадают в `test.log`; тесты перехватывают их локальным
`Monolog\Handler\TestHandler` (или `pushHandler` на `monolog.logger.command`).

`rotating_file` с `level: info` намеренно отсекает `DEBUG`: idle-прогоны
фоновых команд в prod следа не оставляют (heartbeat вне scope), а прогон с
работой пишет сохраняемую `INFO`-сводку.

Проверка конфигурации — `tests/Infrastructure/Logging/MonologConfigTest.php`
(Yaml-парсинг `config/packages/monolog.yaml`): канал `command` объявлен; в
`when@prod` есть обработчик `command` с `rotating_file`/`json`/`level: info`/
`channels: ["command"]`; `main` в prod и test содержит `!command`; `console` в
dev содержит `!command`; `main` в prod сохраняет error/alert-цепочку.

Альтернатива: писать всё в stdout/stderr контейнера. Отклонено: текущий prod
хранит логи в файлах, а `writeln` уже занят пользовательским выводом;
отдельный JSON-файл проще забирать сборщику и фильтровать по каналу.

### 2. Завершение прогона: `Presentation/Console/ConsoleRunSubscriber`

Новый подписчик на CLI-крае (суффикс `Subscriber`, аналог
`Presentation/Http/ApiExceptionSubscriber`; правило для CLI-края фиксируется в
`api/AGENTS.md` и `Presentation/AGENTS.md`) подписан на:

- `ConsoleEvents::COMMAND` — сохраняет состояние прогона в массиве
  `array<int, array{run_id: string, started_at_ns: int|float, error: ?Throwable}>`
  по ключу `spl_object_id(Command)` из события: `run_id = Uuid::v7()->toRfc4122()`
  (Symfony Uid, без импорта `Shared` в Presentation), старт `hrtime(true)`, `error = null`;
- `ConsoleEvents::ERROR` — если для команды из события есть активное состояние,
  запоминает `Throwable` из `ConsoleErrorEvent`, не меняя exit code и не
  останавливая распространение; без активного состояния (например,
  `CommandNotFoundException` без `COMMAND`) событие игнорируется;
- `ConsoleEvents::TERMINATE` — берёт состояние по объекту команды; без состояния
  игнорирует событие; иначе извлекает и удаляет состояние и пишет одну запись в
  `monolog.logger.command`: контекст `command` (`getName()` или `unknown`),
  `run_id`, `outcome` (`success`/`failure`), `exit_code`, `duration_ms`;
  - есть сохранённое исключение → `ERROR`, сообщение
    `Console command failed.`, дополнительно `exception => Throwable`;
  - иначе → `DEBUG`, сообщение `Console command finished.`.

Привязка состояния к объекту команды делает подписчика reentrant: в worker'е
внешний `messenger:consume` держит своё состояние, пока `RunCommandMessage`
запускает внутренние `app:*`-команды; каждая внутренняя команда пишет свою запись
и не портит состояние внешней. Symfony Console гарантирует `TERMINATE` после
`ERROR` (`vendor/symfony/console/Application.php`), поэтому одно исключение
даёт одну `ERROR`-запись без отдельного `DEBUG`. `exitCode !== 0` без исключения
(`TaskGroupRecalculateUseCase` вернул `false`) остаётся `DEBUG` с
`outcome = failure`: штатный отказ по данным не поднимает alert.

Подписчик пишет завершение **всех** консольных команд, включая служебные
Symfony (`cache:clear`, `messenger:consume`, `debug:*`): в prod `DEBUG`
отсекается порогом, а `ERROR` служебных команд попадает в `command.log` без
второго alert-письма. Новый подписчик пишет в контекст только имя команды (без
аргументов/опций); существующий `console.error_listener` Symfony по-прежнему
логирует строку ввода в канале `console` — это поведение не меняется.
`CommandNotFoundException` не диспатчит `COMMAND`/`TERMINATE` — запись
завершения для него не формируется, его логирует Symfony `console.error_listener`.

Альтернатива: логировать в каждом `Command::execute()` через try/catch. Отклонено:
дублирование в шести командах и риск забыть новую команду; подписчик одинаково
покрывает все команды.

### 3. Доменные сводки и ручной пересчёт

Логирование сводок — в `*Console` (роль Presentation Console): только команда
знает каноническое имя и получает результат use case. Команды получают
`LoggerInterface` с `#[Autowire(service: 'monolog.logger.command')]`; в
`services.yaml` для этого ничего менять не нужно. Поля контекста — только
счётчики и id, без сырых аргументов/секретов.

| Команда | Условие | Уровень | Сообщение | Контекст |
|---|---|---|---|---|
| `app:users:cleanup-deleted` | `purgedUsers > 0` | `INFO` | `Deleted users cleanup finished.` | `command`, `purged` |
| `app:files:cleanup-tmp` | `deletedCount > 0` | `INFO` | `Temporary files cleanup finished.` | `command`, `deleted` |
| `app:files:cleanup-uploads` | `deletedCount > 0` | `INFO` | `Upload sessions cleanup finished.` | `command`, `deleted` |
| `app:auth:cleanup-refresh-tokens` | `deletedCount > 0` | `INFO` | `Refresh tokens cleanup finished.` | `command`, `deleted` |
| `app:outbox:relay` | `processedCount > 0` | `INFO` | `Outbox relay finished.` | `command`, `processed` |
| `app:task-groups:recalculate` | найдена | `INFO` | `Task group recalculated.` | `command`, `task_group_id` |
| `app:task-groups:recalculate` | не найдена | `WARNING` | `Task group not found.` | `command`, `task_group_id` |

Имя команды хранится константой класса (`private const NAME`) и используется и в
`#[AsCommand(name: self::NAME)]`, и в контексте — без расхождения строк.
Пустой прогон фоновых команд не пишет `INFO`: остаётся только `DEBUG`-событие
завершения от подписчика (в prod отсекается `level: info`).

Альтернатива: логировать сводки в use case. Отклонено для cleanup-команд:
use case возвращает счётчик, а каноническое имя CLI-команды — деталь
Presentation; дублировать имя job'а в Application не нужно. Для outbox-сбоев
исключение — логирование в use case/репозитории (п. 4), потому что там известны
интент и исключение.

`writeln`-вывод и коды возврата команд не меняются.

### 4. Outbox: `attempts` в модели интента и логи провалов

Слои и роли:

- **Application / Model**: `Model/Outbox/OutboxIntentModel` (модель
  захваченного интента) получает поле `attempts` (int) — число попыток после
  инкремента в claim; фабрики `message()`/`storagePurge()` принимают его
  аргументом.
- **Application / Port**: `Port/Outbox/OutboxRepositoryInterface` — контракт
  сигнатур не меняется; уточняется docblock `claimBatch` (возвращаемые интенты
  несут `attempts` после инкремента; недекодируемые интенты помечаются failed и
  в результат не входят).
- **Application / UseCase**: `UseCase/Outbox/Action/OutboxRelayUseCase` (Action,
  вход job'а) получает `LoggerInterface $logger`; канал `monolog.logger.command`
  передаётся в `services.yaml` аргументом `$logger` — Application остаётся без
  Symfony DI-атрибутов, только PSR-3 (прецедент — `NotificationService`).
  В `catch (Throwable $exception)` по интенту, до сохранения `last_error`:
  контекст `intent_id`, `kind` (`$intent->kind->value`), `attempt`
  (`$intent->attempts`), `max_attempts`, `exception => $exception`;
  - `attempt >= maxAttempts` → `ERROR`, `Outbox intent delivery exhausted.`;
  - иначе → `WARNING`, `Outbox intent delivery failed.`.

  Доставка остальных интентов батча, `reportOutcome`, lease и retry-задержка не
  меняются. Исключение не пробрасывается: существующее поведение «провал
  интента не роняет батч» сохраняется. «Dead-letter» в терминах outbox нет:
  после `attempts >= maxAttempts` строка остаётся в `outbox_messages` с
  `last_error`/`available_at` и просто не выбирается условием
  `attempts < :maxAttempts`.
- **Infrastructure / Repository**: `DoctrineOutboxRepository::claimBatch`
  добавляет `attempts` в `RETURNING` (константа
  `OutboxMessageEntity::COLUMN_ATTEMPTS`, без SQL-литералов). В `catch` вокруг
  `OutboxMessageMapper::toIntent` (сбой декодирования payload) репозиторий
  получает `LoggerInterface $logger` (канал `monolog.logger.command` через
  `services.yaml`) и логирует контекст `intent_id`, `kind` (сырое значение
  колонки или `unknown`), `attempt` (из `RETURNING`), `max_attempts`
  (аргумент claim), `exception`: `WARNING` `Outbox payload decode failed.` при
  `attempt < maxAttempts`, `ERROR` `Outbox payload decode exhausted.` при
  `attempt >= maxAttempts`; затем, как и раньше, `markFailed`. Валидные строки
  батча возвращаются без изменения порядка.
- **Infrastructure / Mapper**: `OutboxMessageMapper::toIntent` читает
  `attempts` из строки `RETURNING` (int или numeric-string → int, иначе
  `LogicException`) и передаёт в фабрику `OutboxIntentModel`.

Миграция БД не нужна: `attempts` уже есть в `outbox_messages` и
инкрементируется в `UPDATE`. Схема, индексы и async-контракты не затрагиваются.
Объём логов при массовом сбое ограничен `batch_size` записей на батч (не чаще
`retry_delay_seconds` на интент) — управляемо для целевого масштаба.

Логирование в outbox-путях не оборачивается в собственный `try/catch`:
`Monolog\Logger::addRecord` сам перехватывает `Throwable` обработчиков и передаёт
в `handleException`, поэтому сбой записи в лог не прерывает `markFailed`/
`reportOutcome` и не меняет семантику батча (проверено по
`vendor/monolog/monolog/src/Monolog/Logger.php`).

### 5. Документация и границы

- `api/AGENTS.md`: в таблице суффиксов `Subscriber` — слушатель ядра на краю
  (`Presentation/Http` и `Presentation/Console`); `ConsoleRunSubscriber` —
  единственный общий класс CLI-края, не второй shared-хелпер.
- `api/src/Presentation/AGENTS.md` → «Форма слоя» и «Console»: `Console/` —
  сущности-команды плюс framework-край (`ConsoleRunSubscriber`); в разрешённый
  список импортов Presentation добавляются `Psr\Log\LoggerInterface` и
  `Symfony\Component\DependencyInjection\Attribute\Autowire` (для канала
  `monolog.logger.command`); канал `command`, уровни (`DEBUG` завершения, `INFO`
  только при работе, idle без `INFO`, `WARNING` ручного «не найдено»), поля
  контекста и запрет сырых аргументов/секретов.
- `api/src/Infrastructure/AGENTS.md` → «Persistence» (Outbox): claim возвращает
  `attempts`, сбои доставки и декодирования логируются в канал `command`.
- `api/tests/AGENTS.md`: `tests/Presentation/Console/` — зеркало консольного
  края (подписчик и команды); тесты используют локальный `Logger`+`TestHandler`,
  а не контейнерный канал.
- `api/config/packages/monolog.yaml`: канал `command`, prod-обработчик, исключение
  `!command` из `main` и dev `console`.
- `api/config/services.yaml`: `$logger` для `OutboxRelayUseCase` и
  `DoctrineOutboxRepository`.

Отдельного отступления от архитектуры нет: `ConsoleRunSubscriber` —
framework-edge listener Presentation (как `ApiExceptionSubscriber`), правило
явно дописывается в `api/AGENTS.md` и `Presentation/AGENTS.md`;
`LoggerInterface` в Application — существующий PSR-3 прецедент; Infrastructure
не покидает своих границ.

## Тесты

- `tests/Presentation/Console/ConsoleRunSubscriberTest` (Unit, `TestCase`):
  успешный прогон (`DEBUG`, поля, валидный `run_id`), исключение (`ERROR`,
  `exception`, `outcome = failure`), `FAILURE` без исключения (`DEBUG`, без
  `exception`), повторный прогон даёт новый `run_id`, служебная команда;
  вложенные команды (`messenger:consume` → `COMMAND`/`TERMINATE` внутренней
  команды) дают две независимые записи и не портят состояние внешней; `ERROR`
  без активного `COMMAND` игнорируется.
- `tests/Presentation/Console/**` (`DatabaseTestCase`, `CommandTester`,
  локальный `Logger`+`TestHandler`, команда собирается вручную):
  `User/CleanupDeletedUsersConsoleTest`, `File/CleanupTmpFilesConsoleTest`,
  `File/CleanupUploadsConsoleTest`, `Auth/CleanupRefreshTokensConsoleTest`,
  `Outbox/RelayOutboxConsoleTest`, `TaskGroup/RecalculateTaskGroupsConsoleTest` —
  `stdout`/exit code, `INFO`-сводка при работе, отсутствие `INFO` при нуле,
  `WARNING`/`INFO` у пересчёта с `task_group_id`.
- `tests/Application/UseCase/Outbox/Action/OutboxRelayUseCaseTest`: захват логов
  через общий `Support/Trait/Common/CommandLogCaptureTrait` (`withCommandLogger`:
  `pushHandler(new TestHandler())` на `monolog.logger.command` из тестового
  контейнера с `popHandler()` в `finally`); провал доставки → `WARNING` с
  `intent_id`/`kind`/`attempt`/`max_attempts`/`exception`; последняя попытка →
  `ERROR` `Outbox intent delivery exhausted.`; батч продолжает обработку.
- `tests/Infrastructure/Persistence/Doctrine/DoctrineOutboxRepositoryTest`:
  тот же `CommandLogCaptureTrait`; `claimBatch`
  возвращает интент с `attempts = 1`, повторный claim — `2`; битый payload →
  `WARNING`/`ERROR` `Outbox payload decode ...` с контекстом, интент помечен
  failed, валидные интенты батча возвращены.
- `tests/Infrastructure/Logging/MonologConfigTest`: проверка `monolog.yaml`
  (канал `command`, prod-обработчик `command` JSON/`info`, `!command` в prod
  `main`, dev `console` и test `main`, сохранность error/alert-цепочки).

## Risks / Trade-offs

- **Две записи об ошибке в разных файлах.** Symfony пишет `critical` в `prod.log`
  и шлёт alert, новый канал — структурированный `ERROR` в `command.log`; в
  alert-цепочку он не попадает, поэтому второго письма нет. Принято: оба файла
  дополняют друг друга.
- **Idle-прогон в prod следа не оставляет.** Осознанно: `level: info` защищает
  лог от 86 400 строк/сутки relay; heartbeat/метрики — вне scope. В dev/test
  `DEBUG`-событие есть.
- **`DEBUG`-событие завершения в dev/test.** В dev уходит в `dev.log`, не в
  консоль (исключён `!command`); в тестах `main` исключает `command`, отдельного
  обработчика канала нет — записи видны только через `TestHandler`.
- **Подписчик глобальный.** Пишет и служебные команды Symfony; вложенные
  `RunCommandMessage` внутри `messenger:consume` получают собственные записи
  благодаря состоянию по объекту команды. `CommandNotFoundException` не имеет
  `TERMINATE` и остаётся за Symfony `console.error_listener`.
- **Существующий `console.error_listener` логирует строку ввода.** Новый
  подписчик добавляет только имя команды, но Symfony по-прежнему пишет аргументы
  в канал `console` при ошибке; поведение не меняется и вынесено за scope.
- **Массовый сбой outbox.** До `batch_size` записей на батч; при `attempts`,
  распределённых по батчам, — не чаще `retry_delay_seconds` на интент.
- **`JsonFormatter` не валидирует схему полей.** Поля контекста зафиксированы
  тестами на уровне формирования записей; изменение контракта — через спеку.
- **Ошибка записи в лог.** `Monolog\Logger` перехватывает `Throwable` обработчиков
  (`handleException`), поэтому собственный `try/catch` вокруг логирования в
  outbox-путях не нужен и бизнес-поток батча не ломается.

## Migration Plan

Миграций БД нет. Выкатка: обновить `monolog.yaml` (канал, prod-обработчик,
`!command` в `main`/dev `console`), код и `services.yaml`, очистить/прогреть кэш
Symfony в prod (`composer deploy:prod`). Откат — реверт изменений; формат
`outbox_messages` не менялся, накопленные `attempts`/`last_error` валидны.
