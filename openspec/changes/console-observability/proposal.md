# Proposal

**Задача**: посмотри на мой проект, я хотел бы довести его до senior bigdata level например вот комманда CleanupDeletedUsersConsole и соседнии, у меня не так много комманд

## Why

Шесть консольных команд (`app:users:cleanup-deleted`, `app:files:cleanup-tmp`,
`app:files:cleanup-uploads`, `app:auth:cleanup-refresh-tokens`, `app:outbox:relay`,
`app:task-groups:recalculate`) сейчас сообщают только строкой `writeln` в stdout. В prod цепочка Monolog —
`fingers_crossed` с порогом `error`: успешный прогон не оставляет в логах никакого
следа и счётчиков выполненной работы, поэтому фоновые задачи не наблюдаемы.
Необработанные исключения Symfony Console уже логируются `console.error_listener`
(`critical`, канал `console`) и доходят до alert-письма, но без структурированного
события прогона (`run_id`, `duration_ms`, `exit_code`, `outcome`). Фоновые задачи
выполняются по расписанию (в том числе `app:outbox:relay` раз в секунду), поэтому
нужна наблюдаемость по счётчикам и сбоям без потока записей на каждый пустой тик.
Сбои доставки и декодирования интентов outbox сейчас сохраняются только в
`last_error` и не логируются; исчерпание `maxAttempts` не видно в логах.

## What Changes

- Отдельный канал Monolog `command` с always-on prod-обработчиком (`INFO+`, JSON,
  rotating file): успешные прогоны с работой сохраняются независимо от
  error-цепочки. Канал `command` исключается из prod `main` и dev `console`, чтобы
  не дублировать существующее alert-письмо и stderr; alert-цепочка для ошибок
  команд остаётся за `console.error_listener`.
- Подписчик на события Symfony Console для всех консольных команд (включая
  служебные): запись о завершении прогона с `command`, `run_id`, `outcome`,
  `exit_code`, `duration_ms`; без исключения — `DEBUG`, с необработанным
  исключением — `ERROR` с `exception` в контексте.
- Сводки фоновых команд на уровне `INFO` только при выполненной работе (счётчики
  `purged`, `deleted`, `processed`); пустой прогон оставляет только `DEBUG`-запись
  (в prod отсекается порогом `INFO`). Ручной `app:task-groups:recalculate`
  логирует `INFO` с `task_group_id` или `WARNING`, если группа не найдена.
- Outbox relay: `attempts` возвращается из claim в модель интента; провал доставки
  интента логируется как `WARNING` с `intent_id`, `kind`, `attempt`,
  `max_attempts`, `exception`, достижение лимита попыток — как `ERROR`; сбой
  декодирования payload в claim логируется так же и не меняет разметку failed.
  Семантика lease и повторов не меняется.
- Тесты на формат/уровни логов, уровни тишины, конфигурацию Monolog и
  outbox-предупреждения/ошибки; обновление `api/AGENTS.md`,
  `api/src/Presentation/AGENTS.md`, `api/src/Infrastructure/AGENTS.md`,
  `api/tests/AGENTS.md`.

**Вне scope**: изменение cron-расписаний, stdout-сообщений и кодов возврата команд;
внедрение метрик/Prometheus/OpenTelemetry и доставки логов в сборщик; heartbeat
для idle-прогонов; изменение HTTP-логирования, схемы БД, async-транспортов и
безопасности.

## Capabilities

### New Capabilities

- `console-observability`: контракт структурированных логов консольных команд —
  канал `command`, событие завершения прогона, сводки фоновых задач без idle-шума,
  логирование ручного пересчёта и сбоев доставки/декодирования outbox.

### Modified Capabilities

Нет.

## Impact

- **Presentation**: `Console/ConsoleRunSubscriber`, шесть существующих `*Console`.
- **Application**: `UseCase/Outbox/Action/OutboxRelayUseCase`,
  `Model/Outbox/OutboxIntentModel`, docblock `Port/Outbox/OutboxRepositoryInterface`.
- **Infrastructure**: `Persistence/Doctrine/Repository/DoctrineOutboxRepository`,
  `Persistence/Doctrine/Mapper/OutboxMessageMapper`, `config/packages/monolog.yaml`,
  `config/services.yaml`.
- **Документация**: `api/AGENTS.md`, `api/src/Presentation/AGENTS.md`,
  `api/src/Infrastructure/AGENTS.md`, `api/tests/AGENTS.md`.
- **Тесты**: `tests/Presentation/Console/**`, обновления
  `tests/Application/UseCase/Outbox/Action/OutboxRelayUseCaseTest.php`,
  `tests/Infrastructure/Persistence/Doctrine/DoctrineOutboxRepositoryTest.php`,
  `tests/Infrastructure/Logging/MonologConfigTest.php`.
- Миграции БД, async-сообщения и безопасность не затрагиваются.
