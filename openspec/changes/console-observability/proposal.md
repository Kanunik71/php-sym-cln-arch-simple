# Proposal

**Задача**: посмотри на мой проект, я хотел бы довести его до senior bigdata level например вот комманда CleanupDeletedUsersConsole и соседнии, у меня не так много комманд — доработать логирование консольных команд.

## Why

Пять консольных команд (`app:users:cleanup-deleted`, `app:files:cleanup-tmp`,
`app:auth:cleanup-refresh-tokens`, `app:outbox:relay`, `app:task-groups:recalculate`)
сейчас сообщают только строкой `writeln` в stdout. В prod цепочка Monolog —
`fingers_crossed` с порогом `error`: успешный прогон не оставляет в логах никакого
следа, а необработанное исключение Symfony Console перехватывает и печатает в stderr
без записи в Monolog (и без alert-письма). Фоновые задачи выполняются по расписанию
(в том числе `app:outbox:relay` раз в секунду), поэтому нужна наблюдаемость по
счётчикам и сбоям без потока записей на каждый пустой тик. Сбои доставки интентов
outbox сейчас сохраняются только в `last_error` и не логируются; исчерпание
`maxAttempts` не видно в логах.

## What Changes

- Отдельный канал Monolog `command` с always-on обработчиком: логи команд
  сохраняются и при успешном прогоне, независимо от error-цепочки; в prod — JSON
  в отдельный файл, error-цепочка и alert-письма сохраняются.
- Подписчик на события Symfony Console: одна запись о завершении прогона с
  `command`, `run_id`, `outcome`, `exit_code`, `duration_ms`; успешное завершение —
  `DEBUG`, необработанное исключение — `ERROR` с `exception` в контексте.
- Сводки фоновых команд на уровне `INFO` только при выполненной работе (счётчики
  `purged`, `deleted`, `processed`); пустой прогон остаётся только `DEBUG`-записью
  завершения. Ручной `app:task-groups:recalculate` логирует `INFO` с
  `task_group_id` или `WARNING`, если группа не найдена.
- Outbox relay: `attempts` возвращается из claim в модель интента; провал доставки
  логируется как `WARNING` с `intent_id`, `kind`, `attempt`, `max_attempts`,
  `exception`, а достижение лимита попыток — как `ERROR` (dead-letter) без
  изменения семантики повторов и lease.
- Тесты на формат/уровни логов, уровни тишины и outbox-предупреждения/ошибки;
  обновление раздела Console в `api/src/Presentation/AGENTS.md`.

**Вне scope**: изменение cron-расписаний, stdout-сообщений и кодов возврата команд;
внедрение метрик/OpenTelemetry и доставки логов; изменение HTTP-логирования,
схемы БД, async-транспортов и безопасности.

## Capabilities

### New Capabilities

- `console-observability`: контракт структурированных логов консольных команд —
  канал `command`, событие завершения прогона, сводки фоновых задач без idle-шума,
  логирование ручного пересчёта и сбоев доставки outbox.

### Modified Capabilities

Нет.

## Impact

- **Presentation**: `Console/ConsoleRunSubscriber`, пять существующих `*Console`.
- **Application**: `UseCase/Outbox/Action/OutboxRelayUseCase`,
  `Model/Outbox/OutboxIntentModel`; `LoggerInterface` в use case/командах.
- **Infrastructure**: `Persistence/Doctrine/Repository/DoctrineOutboxRepository`,
  `Persistence/Doctrine/Mapper/OutboxMessageMapper`, `config/packages/monolog.yaml`,
  `config/services.yaml`.
- **Тесты**: новый `tests/Presentation/Console/ConsoleRunSubscriberTest`, тесты
  команд и `OutboxRelayUseCaseTest`/`DoctrineOutboxRepositoryTest`.
- Миграции БД, async-сообщения и безопасность не затрагиваются.
