# Async Specification

## Purpose

Асинхронная доставка доменных событий через RabbitMQ и планировщик: транспорт `async`, retry-политика с очередью `failed`, состав cron-задач. Имена и полезная нагрузка событий — в спеках доменов, которые их публикуют и обрабатывают.

## Requirements

### Requirement: Доставка событий

The API SHALL доставлять доменные события через транспорт `async` (RabbitMQ); в тестовом окружении — `in-memory://`. Обработчик события выполняется worker-процессом `messenger:consume async scheduler_default`.

#### Scenario: Обработка события worker-ом

- **GIVEN** событие опубликовано при доступном broker
- **WHEN** worker обрабатывает сообщение
- **THEN** handler приложения выполнен (события — в [auth](../auth/spec.md), [tasks](../tasks/spec.md), [task-groups](../task-groups/spec.md), [notifications](../notifications/spec.md))

### Requirement: Retry и разбор неудач

The API SHALL повторять неудачную обработку `async`-сообщения: 3 попытки, задержка 1000 мс, множитель 2; после исчерпания попыток сообщение SHALL уходить в очередь `failed`, которую worker автоматически не читает (разбор вручную — `messenger:failed:show`/`messenger:failed:retry`).

#### Scenario: Повторные неудачные доставки

- **GIVEN** handler падает
- **WHEN** 3 попытки исчерпаны
- **THEN** сообщение уходит в `failed` и далее не автоповторяется

### Requirement: Transactional outbox

The API SHALL записывать побочные эффекты после commit — доменные события и операции storage (`storage_purge`) — в таблицу `outbox_messages` в той же транзакции, что и изменение агрегата. Producer доставку не вызывает: таблицу читает только воркер-джоб `app:outbox:relay` (запускается планировщиком каждую секунду). Воркер работает фазами, без внешнего I/O внутри DB-транзакции: короткая транзакция захватывает батч lease-арендой (`claimed_until`, `attempts = attempts + 1`, `FOR UPDATE SKIP LOCKED`), доставка выполняется вне транзакции, результат (`markProcessed`/`markFailed`) пишется другой короткой транзакцией с проверкой lease. Строки с истёкшей арендой переподхватываются следующим проходом. Доставка at-least-once; id интента передаётся как ключ идемпотентности сообщения (AMQP `message_id`); неудачная попытка остаётся в outbox с `attempts`/`last_error` и повторяется после задержки, после исчерпания попыток больше не выбирается. Между батчами воркер делает случайную паузу (jitter). Обработанные строки старше retention (`app.outbox.retention_hours`) удаляются батчами по `app.outbox.cleanup_batch_size`.

#### Scenario: Сбой доставки после commit

- **GIVEN** агрегат сохранён и интент записан в outbox
- **WHEN** доставка (broker или storage) падает
- **THEN** изменение агрегата остаётся в БД; интент помечается ошибкой и доставляется повтором воркера

#### Scenario: Откат транзакции

- **GIVEN** интент записан внутри транзакции
- **WHEN** транзакция откатывается
- **THEN** интент не сохраняется и не доставляется

### Requirement: Планировщик

The API SHALL по расписанию `scheduler_default` выполнять `app:files:cleanup-tmp` (cron из `SCHEDULER_FILE_CLEANUP_CRON`, по умолчанию `*/10 * * * *`), `app:files:cleanup-uploads` (cron из `SCHEDULER_FILE_UPLOAD_CLEANUP_CRON`, по умолчанию `*/10 * * * *`), `app:auth:cleanup-refresh-tokens` (cron из `SCHEDULER_REFRESH_TOKEN_CLEANUP_CRON`, по умолчанию `30 3 * * *`), `app:users:cleanup-deleted` (cron из `SCHEDULER_USER_CLEANUP_CRON`, по умолчанию `* * * * *`) и `app:outbox:relay` (каждую секунду, `RecurringMessage::every('1 second')`), с политикой `processOnlyLastMissedRun`. Другие консольные команды в планировщик не регистрируются.

#### Scenario: Пропущенный запуск

- **GIVEN** worker был недоступен в момент cron
- **WHEN** worker поднимается
- **THEN** запускается только последний пропущенный прогон

## Notes

- Env: `MESSENGER_TRANSPORT_DSN`, `MESSENGER_FAILURE_TRANSPORT_DSN`, `SCHEDULER_FILE_CLEANUP_CRON`, `SCHEDULER_FILE_UPLOAD_CLEANUP_CRON`, `SCHEDULER_REFRESH_TOKEN_CLEANUP_CRON`, `SCHEDULER_USER_CLEANUP_CRON`.
- Outbox: таблица `outbox_messages` (`kind`: `dispatch_message`, `storage_purge`; payload — JSON, `claimed_until` — lease); `payload` сообщений кодирует/декодирует `OutboxMessageMapper` по whitelist классов событий. `relay()` внутри активной транзакции ничего не доставляет — доставка принадлежит воркеру; параметры `app.outbox.batch_size`, `app.outbox.max_attempts`, `app.outbox.retry_delay_seconds`, `app.outbox.retention_hours`, `app.outbox.lease_seconds`, `app.batch_jitter_ms`, `app.outbox.cleanup_batch_size`. Частичные индексы `IDX_OUTBOX_PENDING` (`available_at, created_at, id WHERE processed_at IS NULL`) и `IDX_OUTBOX_PROCESSED` (`processed_at WHERE processed_at IS NOT NULL`). Id интента передаётся в `MessageBusInterface::dispatch()` как idempotency key (`AMQP message_id` / `TransportMessageIdStamp`); брокер ключ переносит, дедупликация — на стороне консьюмера. Повтор события возможен (at-least-once); обработчики должны быть идемпотентны.
- Очереди: `async` (рабочая), `failed` (dead-letter, не читается worker-ом), `sync` (`sync://`).
- Worker `messenger-worker` в docker-compose — профиль `workers`.
- Исполнение cron-задач: [files/cleanup](../files/cleanup/spec.md), [auth/cleanup](../auth/cleanup/spec.md), [users/delete](../users/delete/spec.md); `app:task-groups:recalculate` в планировщике не зарегистрирована — [task-groups/recalculate](../task-groups/recalculate/spec.md).
- Источники: `api/config/packages/messenger.yaml`, `api/config/services.yaml`, `api/src/Infrastructure/Messaging/**`, `api/src/Infrastructure/Persistence/Doctrine/Repository/DoctrineOutboxRepository.php`, `api/src/Application/UseCase/Outbox/Action/OutboxRelayUseCase.php`, `api/src/Presentation/Console/Outbox/RelayOutboxConsole.php`, `api/src/Infrastructure/Scheduler/AppScheduleProvider.php`, `docker/**`.
