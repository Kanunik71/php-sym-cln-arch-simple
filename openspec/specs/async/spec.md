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
The API SHALL записывать побочные эффекты после commit (доменные события и удаление объектов storage) в `outbox_messages` в той же транзакции, что и изменение агрегата; пакет интентов из одного вызова пишется одним `INSERT` без разбиения на чанки. Строки читает только воркер `app:outbox:relay` (раз в секунду): короткая транзакция захватывает батч lease-арендой (`attempts = attempts + 1`, `FOR UPDATE SKIP LOCKED`), доставка идёт вне транзакции, результат пишется другой короткой транзакцией. Доставка at-least-once; id интента — ключ идемпотентности (AMQP `message_id`); между батчами — jitter.

#### Scenario: Сбой доставки после commit
- **GIVEN** агрегат сохранён и интент записан в outbox
- **WHEN** доставка (broker или storage) падает
- **THEN** изменение агрегата остаётся в БД; интент получает `last_error` и отложенный `available_at` и доставляется повтором воркера

#### Scenario: Откат транзакции
- **GIVEN** интент записан внутри транзакции
- **WHEN** транзакция откатывается
- **THEN** интент не сохраняется и не доставляется

### Requirement: Контракт записи outbox-эффекта
The API SHALL хранить интент как `type` и `payload` (JSON-объект без имени класса); типы: `task.created`, `file.detached`, `task_group.recalculation_by_task_requested`, `task_group.recalculation_by_group_ids_requested`, `user.registered`, `user.updated`, `storage.purge`. Payload: `accountId` (uuid) в `task.created`/recalc/`user.updated`, uuid|null в `user.registered`; `file.detached` — `fileId`; `storage.purge` — `storageKey`; батчи группируют по `accountId`.

#### Scenario: Событие записано с типом контракта
- **GIVEN** use case пишет `UserUpdatedEvent` в outbox
- **WHEN** транзакция закоммичена
- **THEN** в строке `type = user.updated`, payload — JSON-объект с полями `userId`, `accountId`, без имени класса

#### Scenario: Очистка storage записана с типом контракта
- **GIVEN** удаление файла пишет интент очистки storage
- **WHEN** транзакция закоммичена
- **THEN** строка имеет `type = storage.purge`, payload — JSON-объект с полем `storageKey` (без `accountId`)

#### Scenario: Legacy-строки конвертированы миграцией
- **GIVEN** данных в БД нет, миграции схлопнуты в одну начальную
- **WHEN** применяется миграция
- **THEN** таблица `outbox_messages` создаётся сразу с `type`/`payload`, legacy-колонок нет

#### Scenario: Битый legacy payload при миграции
- **GIVEN** данных в БД нет
- **WHEN** применяется единственная начальная миграция
- **THEN** legacy-конвертации нет, миграция не падает

#### Scenario: Отвязка файла без привязки к аккаунту события
- **GIVEN** общий аватар заменён под аккаунтом B, а файл загружен в аккаунте A
- **WHEN** записан `FileDetachedEvent`
- **THEN** payload содержит только `fileId`; обработчик находит файл глобально по id и soft-delete его при отсутствии ссылок

#### Scenario: Батч-пересчёт по нескольким аккаунтам
- **GIVEN** orphan cleanup нашёл затронутые группы аккаунтов A и B
- **WHEN** пишутся запросы пересчёта
- **THEN** записано отдельное событие на каждый аккаунт с его `accountId` и id групп; группы одного аккаунта в одном событии

### Requirement: Экспоненциальная задержка повтора
The API SHALL откладывать повтор неудачной доставки: `base = min(retry_max_delay_seconds, retry_base_delay_seconds × retry_multiplier^(attempts − 1))`, `delay = min(retry_max_delay_seconds, base + jitter 0..10 % от base)`; `available_at = now + delay`. Параметры — `app.outbox.retry_base_delay_seconds`, `app.outbox.retry_multiplier`, `app.outbox.retry_max_delay_seconds`. `available_at` в будущем запрещает выборку интента до его наступления.

#### Scenario: Растущая задержка
- **GIVEN** батч с падающей доставкой
- **WHEN** relay фиксирует провалы попыток 1 и 2
- **THEN** `available_at` растёт по формуле с учётом jitter; до его наступления интент не выбирается

#### Scenario: Потолок задержки
- **GIVEN** расчётная задержка превышает `retry_max_delay_seconds`
- **WHEN** relay фиксирует провал
- **THEN** итоговая задержка (включая jitter) не превышает `retry_max_delay_seconds`

### Requirement: Терминальное состояние исчерпанного интента
The API SHALL переводить интент в терминальное состояние `failed_at` с `last_error`, когда исчерпан `app.outbox.max_attempts`; терминальный интент больше не выбирается и не попадает в pending-выборку. Терминальные и обработанные строки старше своего retention (`app.outbox.dead_retention_hours`, `app.outbox.retention_hours`) удаляются батчами по `app.outbox.cleanup_batch_size`.

#### Scenario: Исчерпание попыток
- **GIVEN** интент не доставлен на последней допустимой попытке
- **WHEN** relay фиксирует результат батча
- **THEN** строка получает `failed_at` и `last_error` в той же транзакции результата, больше не выбирается и не мешает выборке следующих батчей

#### Scenario: Очистка терминальных строк
- **GIVEN** есть терминальный интент с `failed_at` старше `dead_retention_hours` и обработанный старше `retention_hours`
- **WHEN** воркер запускает очистку
- **THEN** обе строки удалены батчами; более свежие и pending строки не тронуты

#### Scenario: Неизвестный тип
- **GIVEN** строка с `type`, для которого нет обработчика
- **WHEN** relay доставляет батч
- **THEN** это сбой доставки: интент получает `last_error` и отложенный `available_at`, ретраится до `max_attempts` и затем становится терминальным `failed_at`; остальные интенты батча обрабатываются

#### Scenario: Оставшиеся исчерпанные строки
- **GIVEN** незахваченная или с истёкшей арендой pending-строка с `attempts >= max_attempts` (накопленная до обновления или не отмеченная dead)
- **WHEN** relay запускается
- **THEN** она получает `failed_at` и `last_error` и не остаётся в pending-выборке; активно арендованная строка не помечается

### Requirement: Аренда с токеном
The API SHALL выдавать захваченному батчу токен владения `claim_token`; отметки результата (`processed`, `failed`, `dead`) применяются только при совпадении токена. Аренда задаёт срок `app.outbox.lease_seconds`; по его истечении строки может захватить следующий проход. Если доставка батча заняла больше срока аренды, возможна повторная доставка (at-least-once), а прежний воркер не перезаписывает чужие отметки.

#### Scenario: Истёкшая аренда переподхватывается
- **GIVEN** воркер упал после захвата батча
- **WHEN** lease истёк
- **THEN** следующий проход захватывает интенты с новым токеном

#### Scenario: Потеря аренды старым воркером
- **GIVEN** аренда истекла, и часть или все интенты батча захвачены другим воркером с новым токеном
- **WHEN** прежний воркер пытается отметить результат
- **THEN** отметки для перехваченных строк не применяются, чужие отметки не перезаписываются

### Requirement: Планировщик

The API SHALL по расписанию `scheduler_default` выполнять зарегистрированные фоновые команды с политикой `processOnlyLastMissedRun`; другие консольные команды в планировщик не регистрируются.

#### Scenario: Пропущенный запуск

- **GIVEN** worker был недоступен в момент cron
- **WHEN** worker поднимается
- **THEN** запускается только последний пропущенный прогон

### Requirement: Состав фоновых команд планировщика

The API SHALL включать в расписание `scheduler_default` команды очистки и `app:outbox:relay`; периодичность задаётся env-переменными с указанными значениями по умолчанию.

#### Scenario: Расписание очисток и доставки outbox

- **GIVEN** переменные `SCHEDULER_*_CRON` не заданы
- **WHEN** строится расписание `scheduler_default`
- **THEN** запланированы `app:files:cleanup-tmp` (`*/10 * * * *`), `app:files:cleanup-uploads` (`*/10 * * * *`), `app:auth:cleanup-refresh-tokens` (`30 3 * * *`), `app:data:cleanup-deleted` (`0 * * * *`, env `SCHEDULER_DELETED_CLEANUP_CRON`), `app:orphans:cleanup` (`0 * * * *`, env `SCHEDULER_ORPHAN_CLEANUP_CRON`) и `app:outbox:relay` раз в секунду

## Notes

- Env: `MESSENGER_TRANSPORT_DSN`, `MESSENGER_FAILURE_TRANSPORT_DSN`, `SCHEDULER_FILE_CLEANUP_CRON` (`*/10 * * * *`), `SCHEDULER_FILE_UPLOAD_CLEANUP_CRON` (`*/10 * * * *`), `SCHEDULER_REFRESH_TOKEN_CLEANUP_CRON` (`30 3 * * *`), `SCHEDULER_DELETED_CLEANUP_CRON` (`0 * * * *`, параметр `app.scheduler.deleted_cleanup_cron`, retention `app.retention.deleted_days`/`DELETED_RETENTION_DAYS`, батч `app.retention.batch_size`), `SCHEDULER_ORPHAN_CLEANUP_CRON` (`0 * * * *`; параметр `app.scheduler.orphan_cleanup_cron`, батч `app.orphans.cleanup_batch_size`).
- Outbox: таблица `outbox_messages` (`type`: `task.created`, `file.detached`, `task_group.recalculation_by_task_requested`, `task_group.recalculation_by_group_ids_requested`, `user.registered`, `user.updated`, `storage.purge`; `payload` — JSON-объект полей эффекта без имён классов; `claim_token` — fencing-токен аренды; `failed_at` — терминальное состояние). `OutboxTypeEnum` живёт в `Application/Enum/Outbox`, payload'ы — Application-события с `fromArray`/`toArray`; соответствие `type` и класса payload'а и JSON-кодирование сосредоточены в `Infrastructure/Outbox/OutboxPayloadMapper` (`encode`/`decode`). `OutboxWriterInterface` принимает `OutboxTypeEnum` + объект payload; `DoctrineOutboxRepository` кодирует payload через `OutboxPayloadMapper` (весь батч до записи) и пишет единым raw-INSERT `type`/`payload`. `OutboxIntentModel::$type` — typed `OutboxTypeEnum`; pending-строки с `type` вне enum помечаются dead до claim (`markUnsupportedDead` по `OutboxTypeEnum::cases()`, guard `claimed_until IS NULL OR claimed_until <= now`) и не блокируют батч. `relay()` внутри активной транзакции ничего не доставляет — доставка принадлежит воркеру: `OutboxRelayUseCase` зависит от `OutboxRelayRepositoryInterface` и `OutboxDispatcherInterface::deliver`; `OutboxDispatcher` маршрутизирует `type` по handlers `app.outbox.handler` (`DispatchMessageOutboxHandler` → `MessageBusInterface::dispatch($event, $intent->id)`, `StoragePurgeOutboxHandler` → `FileStorageInterface::delete`). Параметры `app.outbox.batch_size`, `app.outbox.max_attempts`, `app.outbox.retry_base_delay_seconds`, `app.outbox.retry_multiplier`, `app.outbox.retry_max_delay_seconds` (расчёт: `min(max, base × multiplier^(attempts−1))`, затем jitter 0..10 %; итог ≤ `retry_max_delay_seconds`), `app.outbox.retention_hours`, `app.outbox.dead_retention_hours`, `app.outbox.lease_seconds`, `app.batch_jitter_ms`, `app.outbox.cleanup_batch_size`. `lease_seconds` задаёт срок аренды батча; если доставка батча дольше срока, строки могут быть захвачены повторно (at-least-once, обработчики идемпотентны). `markExhaustedDead` помечает dead накопленные pending-строки с `attempts >= max_attempts` (кроме активной аренды: `claimed_until IS NULL OR claimed_until <= now`). Логи сбоев доставки/исчерпания пишутся после commit транзакции результата с полями `intent_id`, `type`, `attempt`, `max_attempts`, `exception`. Частичные индексы `IDX_OUTBOX_PENDING` (`available_at, created_at, id WHERE processed_at IS NULL AND failed_at IS NULL`), `IDX_OUTBOX_PROCESSED` (`processed_at WHERE processed_at IS NOT NULL`) и `IDX_OUTBOX_FAILED` (`failed_at WHERE failed_at IS NOT NULL`). Id интента передаётся в `MessageBusInterface::dispatch()` как idempotency key (`AMQP message_id` / `TransportMessageIdStamp`); брокер ключ переносит, дедупликация — на стороне консьюмера. Повтор события возможен (at-least-once); обработчики должны быть идемпотентны.
- Очереди: `async` (рабочая), `failed` (dead-letter, не читается worker-ом), `sync` (`sync://`).
- Worker `messenger-worker` в docker-compose — профиль `workers`.
- Исполнение cron-задач: [files/cleanup](../files/cleanup/spec.md), [auth/cleanup](../auth/cleanup/spec.md), [data-retention](../data-retention/spec.md) (`app:data:cleanup-deleted`), [data-integrity](../data-integrity/spec.md) (`app:orphans:cleanup`); `app:task-groups:recalculate` в планировщике не зарегистрирована — [task-groups/recalculate](../task-groups/recalculate/spec.md).
- Источники: `api/config/packages/messenger.yaml`, `api/config/services.yaml`, `api/src/Infrastructure/Messaging/**`, `api/src/Infrastructure/Outbox/**`, `api/src/Infrastructure/Persistence/Doctrine/Repository/DoctrineOutboxRepository.php`, `api/src/Application/UseCase/Outbox/Action/OutboxRelayUseCase.php`, `api/src/Presentation/Console/Outbox/RelayOutboxConsole.php`, `api/src/Infrastructure/Scheduler/AppScheduleProvider.php`, `api/migrations/Version20261227090000.php`, `docker/**`.
