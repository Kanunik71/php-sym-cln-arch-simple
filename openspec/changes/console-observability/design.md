# Design

## Context

Мотивация и границы — в `proposal.md`; наблюдаемый контракт — в
`specs/console-observability/spec.md`.

Текущее состояние, на которое опирается дизайн:

- Пять команд только пишут `writeln`; `LoggerInterface` в них не инжектируется.
- В prod `config/packages/monolog.yaml` использует `fingers_crossed` с порогом
  `error`: записи ниже `error` буферизуются и выбрасываются без ошибки. Symfony
  Console ловит исключение команды, рендерит его в stderr и возвращает `1`, поэтому
  без явного логирования в Monolog оно не попадает.
- `app:outbox:relay` планируется раз в секунду, `app:users:cleanup-deleted` — раз в
  минуту по умолчанию: `INFO` на каждый пустой прогон недопустим.
- `OutboxRelayUseCase` ловит `Throwable` по интенту и сохраняет только
  `getMessage()` в `last_error`; `claimBatch` не возвращает `attempts`, поэтому
  исчерпание `maxAttempts` в логах не видно.
- `Monitoring`/метрик-стека в проекте нет; логи — единственный наблюдаемый канал.

Архитектурные опоры: `Presentation/AGENTS.md` → «Console» (тонкая команда,
разбор `InputAssertUtils`, итог `writeln`, `SUCCESS`/`FAILURE`);
`Application/AGENTS.md` → «UseCase и Service», «Масштаб и batch-переборы»;
`Infrastructure/AGENTS.md` → «Persistence», «Scheduler»; `tests/AGENTS.md`.

## Goals / Non-Goals

**Goals:**

- Структурированный след каждого прогона команды и счётчики выполненной работы в
  отдельном канале `command`, без потери успешных прогонов и с сохранением
  alert-цепочки ошибок.
- Ошибки доставки интентов outbox видны по `intent_id`/`attempt`/`max_attempts`,
  исчерпание попыток отличается от повторяемой ошибки.
- Presentation остаётся тонким: завершение прогона и uncaught-исключение — один
  framework-подписчик, доменные счётчики — в командах, где они уже есть.

**Non-Goals:**

- Метрики/OpenTelemetry, доставка логов, изменение cron, stdout-форматов и
  кодов возврата.
- Логирование HTTP-запросов, всех шагов batch-обходов и каждого обработанного
  пользователя/файла.
- Изменение схемы БД, async-сообщений, lease/retry-семантики outbox.

## Decisions

### 1. Канал `command` и конфигурация Monolog

Объявляем канал `command` в корне `monolog.yaml`
(`monolog: channels: ["command"]`) — сервис `monolog.logger.command` доступен во
всех окружениях.

В `when@prod` добавляем top-level обработчик `command`:

- `rotating_file`, путь `%kernel.logs_dir%/%kernel.environment%.command.log`,
  `max_files: 14`, `level: info`, `formatter: monolog.formatter.json`;
- `channels: ["command"]`.

Почему отдельный top-level, а не член существующей `grouped`-группы:
`fingers_crossed` намеренно отдаёт записи только при ошибке; успешные `INFO`
команды должны писаться всегда. `main` остаётся с `channels: ["!event"]`,
поэтому `error`-записи команд дополнительно проходят error-цепочку и alert-письмо;
дубль в общий `prod.log` при ошибке осознан. `level: info` отсекает `DEBUG`
завершения в prod (idle-шум), но сохраняет `ERROR`/`WARNING`/`INFO`.

В `when@dev` отдельный обработчик не нужен: `main` (`!event`) и `console`
(`!event,!doctrine,!console`) уже принимают `command`. В `when@test` обработчик
канала не добавляем — канал не должен шуметь в тестах; юнит-тесты используют
`Monolog\Handler\TestHandler` напрямую.

Альтернатива: писать всё в stdout/stderr контейнера. Отклонено: текущий prod
хранит логи в файлах, а `writeln` уже занят пользовательским выводом;
отдельный JSON-файл проще забирать сборщику и фильтровать по каналу.

### 2. Завершение прогона: `Presentation/Console/ConsoleRunSubscriber`

Новый `Subscriber` на CLI-крае (по аналогии с `Presentation/Http/ApiExceptionSubscriber`,
суффикс `Subscriber` из таблицы `api/AGENTS.md`) подписан на:

- `ConsoleEvents::COMMAND` — фиксирует `run_id = UidUtils::generateString()` и
  старт `hrtime(true)`, сбрасывает сохранённую ошибку;
- `ConsoleEvents::ERROR` — запоминает `Throwable` из `ConsoleErrorEvent`, не меняя
  exit code и не останавливая распространение;
- `ConsoleEvents::TERMINATE` — пишет одну запись в `monolog.logger.command`:
  контекст `command` (`getName()` или `unknown`), `run_id`, `outcome`
  (`success`/`failure`), `exit_code`, `duration_ms`;
  - есть сохранённое исключение → `ERROR`, сообщение
    `Console command failed.`, дополнительно `exception => Throwable`;
  - иначе → `DEBUG`, сообщение `Console command finished.`.

После записи состояние сбрасывается — подписчик безопасен для worker-процесса,
где команды запускаются многократно. Symfony Console гарантирует
`TERMINATE` после `ERROR` (проверено в `vendor/symfony/console/Application.php`),
поэтому одно исключение даёт одну `ERROR`-запись без отдельного `DEBUG`.
`exitCode !== 0` без исключения (`TaskGroupRecalculateUseCase` вернул `false`)
остаётся `DEBUG` с `outcome = failure`: штатный отказ по данным не должен
поднимать alert.

Альтернатива: логировать в каждом `Command::execute()` через try/catch. Отклонено:
дублирование в пяти командах и риск забыть новую команду; подписчик одинаково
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
| `app:auth:cleanup-refresh-tokens` | `deletedCount > 0` | `INFO` | `Refresh tokens cleanup finished.` | `command`, `deleted` |
| `app:outbox:relay` | `processedCount > 0` | `INFO` | `Outbox relay finished.` | `command`, `processed` |
| `app:task-groups:recalculate` | найдена | `INFO` | `Task group recalculated.` | `command`, `task_group_id` |
| `app:task-groups:recalculate` | не найдена | `WARNING` | `Task group not found.` | `command`, `task_group_id` |

Имя команды хранится константой класса (`private const NAME`) и используется и в
`#[AsCommand(name: self::NAME)]`, и в контексте — без расхождения строк.
Пустой прогон фоновых команд не пишет `INFO`: остаётся только `DEBUG`-событие
завершения от подписчика (в prod оно отсекается `level: info`).

Альтернатива: логировать сводки в use case. Отклонено для cleanup-команд:
use case возвращает счётчик, а каноническое имя CLI-команды — деталь
Presentation; дублировать имя job'а в Application не нужно. Для outbox-сбоев
исключение — логирование в use case (п. 4), потому что там известны интент и
исключение.

`writeln`-вывод и коды возврата команд не меняются.

### 4. Outbox: `attempts` в модели интента и логи провалов

Слои и роли:

- **Application / Model**: `Model/Outbox/OutboxIntentModel` (модель
  захваченного интента) получает поле `attempts` (int) — число попыток после
  инкремента в claim; фабрики `message()`/`storagePurge()` принимают его
  аргументом.
- **Application / Port**: `Port/Outbox/OutboxRepositoryInterface` — контракт
  сигнатур не меняется; уточняется docblock `claimBatch` (возвращаемые интенты
  несут `attempts` после инкремента).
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
  интента не роняет батч» сохраняется.
- **Infrastructure / Repository**: `DoctrineOutboxRepository::claimBatch`
  добавляет `attempts` в `RETURNING` (константа
  `OutboxMessageEntity::COLUMN_ATTEMPTS`, без SQL-литералов).
- **Infrastructure / Mapper**: `OutboxMessageMapper::toIntent` читает
  `attempts` из строки `RETURNING` (int или numeric-string → int, иначе
  `LogicException`) и передаёт в фабрику `OutboxIntentModel`.

Миграция БД не нужна: `attempts` уже есть в `outbox_messages` и
инкрементируется в `UPDATE`. Схема, индексы и async-контракты не затрагиваются.

### 5. Документация и границы

- `api/src/Presentation/AGENTS.md` → «Console»: добавить подписчика завершения
  прогона, правила уровней (`DEBUG` завершения, `INFO` только при работе, idle
  без `INFO`, `WARNING` ручного «не найдено»), канал `command` и запрет сырых
  аргументов/секретов в контексте.
- `api/src/Infrastructure/AGENTS.md` → «Persistence» (Outbox): отметить, что
  claim возвращает `attempts`, а сбои доставки логируются в канал `command`.
- `api/config/packages/monolog.yaml`: канал `command` и prod-обработчик.
- `api/config/services.yaml`: `$logger` для `OutboxRelayUseCase`.

Отступлений от архитектурных правил нет: `ConsoleRunSubscriber` — framework-edge
listener слоя Presentation (как `ApiExceptionSubscriber`), `LoggerInterface` в
Application — существующий PSR-3 прецедент, Infrastructure не покидает своих
границ.

## Тесты

- `tests/Presentation/Console/ConsoleRunSubscriberTest` (Unit, `TestCase`):
  успешный прогон (`DEBUG`, поля, валидный `run_id`), исключение (`ERROR`,
  `exception`, `outcome = failure`), `FAILURE` без исключения (`DEBUG`,
  без `exception`), повторный прогон даёт новый `run_id`.
- `tests/Presentation/Console/**` (Unit/DatabaseTestCase по командам):
  `CleanupDeletedUsersConsoleTest`, `CleanupTmpFilesConsoleTest`,
  `CleanupRefreshTokensConsoleTest`, `RelayOutboxConsoleTest`,
  `RecalculateTaskGroupsConsoleTest` — `CommandTester`, `stdout`/exit code,
  `TestHandler`: `INFO`-сводка при работе, отсутствие `INFO` при нуле,
  `WARNING`/`INFO` у пересчёта с `task_group_id`.
- `tests/Application/UseCase/Outbox/Action/OutboxRelayUseCaseTest`: провал
  доставки → `WARNING` с `intent_id`/`kind`/`attempt`/`max_attempts`/`exception`;
  последняя попытка → `ERROR` `Outbox intent delivery exhausted.`; батч
  продолжает обработку.
- `tests/Infrastructure/Persistence/Doctrine/DoctrineOutboxRepositoryTest`:
  `claimBatch` возвращает интент с `attempts = 1`, повторный claim — `2`.

## Risks / Trade-offs

- **Дублирование ошибки команды в `prod.log` и `command.log`.** Принято: общий
  лог нужен для alert-цепочки и контекста ошибки, `command.log` — для
  структурированного потока команд; оба файла дополняют друг друга.
- **`DEBUG`-событие завершения в dev/test.** В prod отсекается `level: info`;
  в dev полезно для отладки длительности/exit code. Риск шума на
  `app:outbox:relay` — только dev/test, в тестах канал без обработчика.
- **`JsonFormatter` в prod не задаёт обязательную схему полей.** Поля контекста
  фиксируются тестами на уровне формирования записей; добавление обязательных
  полей в будущем — через изменения контракта/спек.
- **Исключение в `LoggerInterface`-обработчике не должно ломать команду.**
  Monolog по умолчанию не бросает наружу при сбое записи в файл? Нет:
  `StreamHandler` кидает при недоступном потоке в конструкторе, но запись в
  открытый поток с `ignore_write_errors` по умолчанию false; риск минимален для
  локального файла, отдельный try/catch вокруг логирования не добавляем, чтобы
  не маскировать проблемы конфигурации.
- **`attempts` в `OutboxIntentModel` расширяет модель.** Поле приходит из уже
  существующей колонки; совместимость внутренняя, публичный контракт outbox не
  меняется.

## Migration Plan

Миграций БД нет. Выкатка: обновить `monolog.yaml` (канал и prod-обработчик),
код и `services.yaml`, очистить/прогреть кэш Symfony в prod
(`composer deploy:prod`). Откат — реверт изменений; формат `outbox_messages` не
менялся, накопленные `attempts`/`last_error` остаются валидными.
