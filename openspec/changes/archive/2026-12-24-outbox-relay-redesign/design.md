# Design

## Context

См. `proposal.md` — Why. Текущее состояние: таблица `outbox_messages` хранит `kind` (`dispatch_message` / `storage_purge`) и текстовый `payload`; `OutboxRelayUseCase` сам разводит эффекты `match`-ем по `OutboxKindEnum` и зависит от `MessageBusInterface` и `FileStorageInterface`; `OutboxIntentModel` — tagged union (`?object $message`, `?string $storageKey`); порт `OutboxRepositoryInterface` смешивает запись продюсерами и worker-методы; payload сообщений кодируется/декодируется `OutboxMessageMapper` по whitelist PHP-классов; исчерпавшие `attempts` строки не имеют терминального состояния и не чистятся; lease один на батч и не продлевается.

Правила слоёв — `api/AGENTS.md`, `api/src/Application/AGENTS.md` (UseCase/Service, Model, Port, Оркестрация, Масштаб), `api/src/Infrastructure/AGENTS.md`, `api/tests/AGENTS.md`. Слоя Domain нет.

## Goals / Non-Goals

**Goals:**
- Outbox-ядро в Application — generic-механика, не знающая ни одного конкретного эффекта и канала.
- Нейтральный контракт строки: `type` (стабильное имя) + JSON `payload`, пригодный для внешних воркеров в будущем.
- Корректный жизненный цикл: lease-токен и продление, экспоненциальный backoff с jitter, терминальные dead-строки с очисткой.
- Миграция существующих строк без потери интентов; покрытие тестами, спеками и AGENTS.

**Non-Goals:**
- Claim/воркер по типам (`type IN (...)`, env-набор типов, type-leading индекс) — будущий change; `type` уже отдельная колонка.
- Dead-letter очередь/UI, ручной requeue, воркеры на других языках.
- Изменение HTTP-контрактов, состава событий RabbitMQ и их обработчиков (`*MessageHandler`), форматов сообщений на проводе.

## Decisions

### 1. Контракт строки и payload

`outbox_messages.type` — `varchar(100)`, `payload` — `text` с JSON-объектом полей эффекта (без `{"class": ...}`):

| `type` | Источник / эффект | Поля payload |
|--------|-------------------|--------------|
| `task.created` | `TaskCreatedEvent` → message bus | `taskId`, `name`, `estimateTime`, `parentId` |
| `file.detached` | `FileDetachedEvent` → message bus | `fileId` |
| `task_group.recalculation_by_task_requested` | `TaskGroupRecalculationByTaskRequestedEvent` → message bus | `taskId` |
| `task_group.recalculation_by_group_ids_requested` | `TaskGroupRecalculationByGroupIdsRequestedEvent` → message bus | `taskGroupIds` |
| `user.registered` | `UserRegisteredEvent` → message bus | `userId` |
| `user.updated` | `UserUpdatedEvent` → message bus | `userId` |
| `storage.purge` | удаление объекта storage | `storageKey` |

Application-события не меняются. Словарь типов и сериализация — в инфраструктуре:

- `Infrastructure/Outbox/OutboxTypeEnum.php` (`string` enum, семь кейсов);
- `Infrastructure/Outbox/OutboxPayloadMapper.php`:
  - `typeOfMessage(object $message): OutboxTypeEnum`
  - `encodeMessage(object $message): string`
  - `decodeMessage(OutboxTypeEnum $type, string $payload): object`
  - `encodeStoragePurge(string $storageKey): string`
  - `decodeStoragePurge(string $payload): string`

Поля перечисляются явно (не полагаемся на `json_encode` публичных свойств), при декодировании — строгая валидация типов полей и `LogicException` на неизвестный тип/битую форму (как сейчас в `OutboxMessageMapper`). Новый тип = кейс enum + ветки mapper'а + handler; ядро Application не трогается.

Рассматривались отдельные codec-классы на тип с тегом DI; отклонено — на 7 типов это лишние файлы, whitelist в одном mapper'е читается проще. `OutboxMessageMapper` (`Persistence/Doctrine/Mapper`) остаётся только для строки БД ↔ `OutboxIntentModel` (без сериализации событий и legacy-алиасов).

### 2. Application: роли и порты

Отступление от правила «закрытое множество — typed enum»: `OutboxIntentModel::$type` — `string`, а не enum. Причина: множество типов открыто (его пополняет инфраструктура/внешние воркеры), закрытый enum в Application как раз и был проблемой; словарь принадлежит `Infrastructure/Outbox`. В модели фиксируется комментарием.

- **Model** `Application/Model/Outbox/OutboxIntentModel` — `{id: string, type: string, payload: string, attempts: int}`; без nullable-полей и фабрик-union'ов. Раздел AGENTS — «Model».
- **Model** `Application/Model/Outbox/OutboxClaimModel` — `{claimToken: string, leaseUntil: DateTimeImmutable, intents: list<OutboxIntentModel>}`.
- **Model/Enum** `Application/Enum/Outbox/OutboxKindEnum` — удаляется.
- **Port** `OutboxWriterInterface` — продюсерская сторона, сигнатуры без изменений: `addMessage`, `addMessages`, `addStoragePurge`, `addStoragePurges`. Именование осознанное (не `*RepositoryInterface`, хотя это контракт к хранилищу: роль — «запись эффекта», а не агрегатный репозиторий; новый порт фиксируется в AGENTS). Продюсеры (`UserLifecycleService`, `FileLifecycleService`, `FileAssignmentService`, `TaskLifecycleService`, `FileCleanupUploadsUseCase`, `TaskGroupCreateUseCase`, `TaskGroupAttachTaskUseCase`, `TaskGroupRemoveTaskUseCase`) меняют тип зависимости на writer. Один Doctrine-адаптер реализует writer и relay-порт (как `*RepositoryInterface` + `*LockInterface`).
- **Port** `OutboxRelayRepositoryInterface` — worker-сторона:
  - `claimBatch(DateTimeImmutable $now, DateTimeImmutable $leaseUntil, int $limit, int $maxAttempts): OutboxClaimModel`;
  - `markExhaustedDead(DateTimeImmutable $now, int $maxAttempts): int` — помечает dead pending-строки с `attempts >= maxAttempts` (в т.ч. накопленные до обновления), возвращает число строк;
  - `renewLease(string $claimToken, DateTimeImmutable $leaseUntil): int` (число обновлённых строк);
  - `markProcessed(string $id, string $claimToken): void`;
  - `markFailed(string $id, string $error, DateTimeImmutable $availableAt, string $claimToken): void`;
  - `markDead(string $id, string $error, string $claimToken): void`;
  - `deleteFinishedBefore(DateTimeImmutable $processedBefore, DateTimeImmutable $deadBefore, int $limit): int`.
- **Port** `OutboxDispatcherInterface::deliver(OutboxIntentModel $intent): void` — единственная зависимость relay от доставки. Метод назван `deliver`, а не `dispatch`, чтобы `ArchitectureTest::testOnlyOutboxRelayDispatchesMessages` (`->dispatch(`) продолжал ловить вызовы `MessageBusInterface::dispatch` и допускал только handler и адаптер шины. Ошибка любого рода (исключение handler'а, неизвестный тип, ошибка decode) — временный сбой доставки; постоянных ошибок с немедленным dead нет.
- **UseCase** `OutboxRelayUseCase` (Action, `UseCase/Outbox/Action`, раздел AGENTS «UseCase и Service», «Масштаб и batch-переборы», «Повторяемость run()»): зависимости — `OutboxRelayRepositoryInterface`, `OutboxDispatcherInterface`, `TransactionManagerInterface`, `LoggerInterface`, конфиг. Ни `MessageBusInterface`, ни `FileStorageInterface`.

### 3. Infrastructure/Outbox

Новый технический слой `Infrastructure/Outbox/` (первый уровень — техническая задача «доставка эффектов outbox», допустимо по `Infrastructure/AGENTS.md`):

- `OutboxDispatcher` реализует `OutboxDispatcherInterface`; в конструктор получает `iterable $handlers` (тег `app.outbox.handler`), строит карту `type → handler`; дубликат типа — `LogicException` на сборке; неизвестный тип при `deliver` — `LogicException` (relay трактует как сбой доставки).
- `OutboxHandlerInterface` (внутренний контракт инфраструктуры, Application его не видит): `types(): list<string>`, `handle(OutboxIntentModel $intent): void`.
- `Handler/DispatchMessageOutboxHandler` — `types()` = все типы событий; decode payload → событие, `MessageBusInterface::dispatch($event, $intent->id)` (id интента — idempotency key, как сейчас).
- `Handler/StoragePurgeOutboxHandler` — `types()` = `[storage.purge]`; decode → `FileStorageInterface::delete($key)`.

`MessageBusInterface::dispatch` по-прежнему вызывает только адаптер (теперь `DispatchMessageOutboxHandler`), а не use case; `ArchitectureTest::testOnlyOutboxRelayDispatchesMessages` обновляется: allowlist — `DispatchMessageOutboxHandler` и `MessengerMessageBus`, `OutboxRelayUseCase` из allowlist убирается (он вызывает `deliver`).

### 4. Doctrine-адаптер и лексика запросов

`DoctrineOutboxRepository` реализует `OutboxWriterInterface` и `OutboxRelayRepositoryInterface`; logger из конструктора убирается (логирует только relay), инжектится `OutboxPayloadMapper`. Все записи и worker-запросы — raw SQL через `EntityManagerInterface::getConnection()`, имена таблицы/колонок — из констант `OutboxMessageEntity`.

- Writer: `addMessages` — bulk `INSERT` как сейчас, но колонки `type`/`payload` (`typeOfMessage`/`encodeMessage`); `addStoragePurge(s)` — тот же путь (`type = storage.purge`, `encodeStoragePurge`). Разнобойность (raw INSERT для сообщений vs `persist` для purge) убирается.
- `claimBatch`: генерирует `claimToken` (`UidUtils::generate()->toRfc4122()`, в `OutboxClaimModel` — строка RFC 4122; в БД `claim_token` типа `uuid` конвертируется через `DoctrineUuidUtils`), в одной инструкции:
  `UPDATE ... SET claimed_until = :leaseUntil, claim_token = :claimToken, attempts = attempts + 1 WHERE id IN (SELECT id ... WHERE processed_at IS NULL AND failed_at IS NULL AND available_at <= :now AND attempts < :maxAttempts AND (claimed_until IS NULL OR claimed_until <= :now) ORDER BY created_at, id LIMIT :limit FOR UPDATE SKIP LOCKED) RETURNING id, type, payload, attempts`. Возвращает `OutboxClaimModel`; декодирования payload в claim нет.
- `markExhaustedDead(now, maxAttempts)`: `UPDATE ... SET failed_at = :now, last_error = COALESCE(last_error, 'Outbox attempts exhausted.'), claimed_until = NULL, claim_token = NULL WHERE processed_at IS NULL AND failed_at IS NULL AND attempts >= :maxAttempts AND (claimed_until IS NULL OR claimed_until <= :now)`; минимум раз в прогон relay. Условие по аренде обязательно: строку на последней попытке, которую прямо сейчас доставляет другой воркер (`claimed_until > now`), параллельный прогон трогать не должен, иначе `markProcessed` по токену не сработает и успешная доставка потеряется. Это заменяет backfill dead в миграции: лимит берётся из актуального конфига, а не из константы.
- `renewLease`: `UPDATE ... SET claimed_until = :leaseUntil WHERE claim_token = :claimToken AND processed_at IS NULL AND failed_at IS NULL`, возвращает affected rows.
- `markProcessed` / `markFailed` / `markDead`: `UPDATE ... WHERE id = :id AND claim_token = :claimToken AND processed_at IS NULL AND failed_at IS NULL`; сбрасывают `claim_token`, `claimed_until`; ставят `processed_at` / `last_error+available_at` / `failed_at+last_error`. Потерянный lease — 0 строк, no-op.
- `deleteFinishedBefore`: `DELETE ... WHERE id IN (SELECT id ... WHERE (processed_at IS NOT NULL AND processed_at < :processedBefore) OR (failed_at IS NOT NULL AND failed_at < :deadBefore) LIMIT :limit FOR UPDATE SKIP LOCKED)`.
- `OutboxMessageEntity`: `COLUMN_TYPE` (string 100) вместо `COLUMN_KIND`, `COLUMN_CLAIM_TOKEN` (uuid nullable; свойство `?Uuid`, маппинг `type: 'uuid'` как у `id`), `COLUMN_FAILED_AT` (nullable `TIMESTAMP(0) WITHOUT TIME ZONE`, в Doctrine — `datetime_immutable` как остальные даты модели); удалить `OutboxKindEnum` из маппинга; индекс-аннотации `IDX_OUTBOX_PENDING`, `IDX_OUTBOX_PROCESSED`, новый `IDX_OUTBOX_FAILED` (partial-предикаты — в миграции, как сейчас).
- `OutboxMessageMapper`: только `toIntent(array $row, AbstractPlatform $platform): OutboxIntentModel`.

### 5. Алгоритм relay

Конфиг `OutboxRelayUseCase`: `batchSize`, `maxAttempts`, `retryBaseDelaySeconds`, `retryMultiplier`, `retryMaxDelaySeconds`, `retentionHours`, `deadRetentionHours`, `leaseSeconds`, `batchJitterMs`, `cleanupBatchSize`.

1. `isActive()` → 0 (как сейчас).
2. Подготовка (в коротких транзакциях): `markExhaustedDead(now, maxAttempts)` (только незахваченные или с истёкшей арендой строки — `claimed_until IS NULL OR claimed_until <= now`); затем цикл `deleteFinishedBefore(now − retentionHours, now − deadRetentionHours, cleanupBatchSize)`, пока удалено == cleanupBatchSize — jitter-пауза и повтор.
3. Батч-цикл: claim в короткой транзакции (`now`, `leaseUntil = now + leaseSeconds`, `batchSize`, `maxAttempts`). Пустой `intents` → возврат `delivered`.
4. Доставка вне транзакции. Перед каждой доставкой: если с последнего claim/продления прошло ≥ половины `leaseSeconds` — `renewLease(claimToken, now + leaseSeconds)` в короткой транзакции. Продление должно обновить все строки батча (`updated === count($intents)`): строки помечаются только в конце батча, поэтому все ещё «наши», если lease не потерян. Если обновилось меньше — lease потерян: **после** завершения `run()` пишется `WARNING` `Outbox lease lost during batch.` с контекстом `claim_token`, `intents`, `updated`; остаток батча не доставляем; уже доставленные/проваленные интенты всё равно идут в `reportOutcome` (их отметки с прежним токеном — no-op для перехваченных строк).
5. `reportOutcome` в короткой транзакции по `claimToken`:
   - успех → `markProcessed`;
   - ошибка и `attempts >= maxAttempts` → `markDead`;
   - ошибка и `attempts < maxAttempts` → `markFailed` с `availableAt = now + delay`;
   - `baseDelay = min(retryMaxDelaySeconds, retryBaseDelaySeconds × retryMultiplier^(attempts − 1))` секунд; `delay = min(retryMaxDelaySeconds, JitterUtils::addJitter(baseDelay, 10))`; `availableAt = now + delay` (`JitterUtils::addJitter(int $value, int $percent = 10): int` — новый чистый метод в `Shared/Utils/JitterUtils`; потолок жёсткий, jitter не выводит за `retry_max_delay_seconds`; `percent: 0` детерминирован). Формула — от `attempts`, уже увеличенного при claim.
   - **Логи (`Outbox intent delivery failed.` WARNING / `Outbox intent delivery exhausted.` ERROR) — после успешного `reportOutcome`, вне повторяемого замыкания `TransactionManagerInterface::run`:** исходы собираются в массив в памяти, логируются после commit, чтобы retry транзакции не дублировал записи и лог не опережал commit. Контекст: `intent_id`, `type`, `attempt`, `max_attempts`, `exception` (`kind` → `type`).
6. Сбой decode/неизвестный тип — такой же сбой доставки (retry с backoff → dead по `maxAttempts`). Это осознанно: при rolling deploy старый воркер может увидеть `type`, добавленный новым кодом; немедленный dead потерял бы интент, а ретраи переживают окно деплоя. `availableAt`/dead для неизвестного типа — как у прочих ошибок.
7. После батча — `JitterUtils::pause(batchJitterMs)`; счётчик возврата — только `processed`.

Продление возможно только между доставками (PHP-воркер синхронный): одиночная доставка должна укладываться в `leaseSeconds`; `leaseSeconds` (300 с) должен быть заведомо больше таймаута внешнего вызова — правило фиксируется в AGENTS/spec Notes.

### 6. Миграция БД

Новая миграция после максимальной существующей (сейчас `Version20261224120000` занят change `notification-preferences-json`; брать `Version20261224130000`, проверить max на момент apply), up:
1. Добавить `claim_token uuid NULL`, `failed_at TIMESTAMP(0) WITHOUT TIME ZONE NULL`.
2. Конвертировать данные до переименования колонки; SQL пишет новые значения типов в существующую колонку `kind` (не в `type` — её ещё нет), одним `UPDATE` на ветку:
   - `kind = 'dispatch_message'` и валидный JSON-объект с объектом `data` и известным `class` (полные FQCN):
     - `App\Application\Event\Task\TaskCreatedEvent` → `task.created`
     - `App\Application\Event\File\FileDetachedEvent`, legacy `App\Application\Event\File\FileReleasedEvent` → `file.detached`
     - `App\Application\Event\TaskGroup\TaskGroupRecalculationByTaskRequestedEvent` → `task_group.recalculation_by_task_requested`
     - `App\Application\Event\TaskGroup\TaskGroupRecalculationByGroupIdsRequestedEvent` → `task_group.recalculation_by_group_ids_requested`
     - `App\Application\Event\User\UserRegisteredEvent` → `user.registered`
     - `App\Application\Event\User\UserUpdatedEvent` → `user.updated`
     `payload = (payload::jsonb -> 'data')::text` (новые значения типов укладываются в текущий `varchar(50)`, расширение до 100 — после rename);
   - `kind = 'storage_purge'` → `kind = 'storage.purge'`, payload уже `{"storageKey": ...}` без изменений;
   - битый/неконвертируемый legacy `dispatch_message` (невалидный JSON, нет объекта `data`, неизвестный `class`) не валит миграцию: `kind = 'legacy.malformed'`, payload не трогаем, `failed_at = NOW()`, `last_error = 'Legacy outbox payload is malformed'`. Валидность проверяется до каста (`payload IS JSON` — PostgreSQL 16, затем `jsonb_typeof(...) = 'object'` и проверка `class`); `CASE` не вычисляет ветку с кастом для невалидного JSON;
3. `ALTER TABLE outbox_messages RENAME COLUMN kind TO type`, `ALTER COLUMN type TYPE varchar(100)`;
4. Индексы: пересоздать `IDX_OUTBOX_PENDING` (`available_at, created_at, id WHERE processed_at IS NULL AND failed_at IS NULL`), `IDX_OUTBOX_PROCESSED` (`processed_at WHERE processed_at IS NOT NULL`), добавить `IDX_OUTBOX_FAILED` (`failed_at WHERE failed_at IS NOT NULL`).

Backfill dead по `attempts` в миграцию не входит — его делает `markExhaustedDead` на первом прогоне relay с актуальным `app.outbox.max_attempts`.

Down: известные `type` → `kind = 'dispatch_message'`, `payload = jsonb_build_object('class', <FQCN>, 'data', payload::jsonb)::text` (`file.detached` → `FileDetachedEvent`; legacy `FileReleasedEvent` не восстанавливается); `storage.purge` → `kind = 'storage_purge'`, payload без изменений; неизвестные `type` (включая `legacy.malformed`) → `kind = 'dispatch_message'`, payload без изменений; `type` → `kind varchar(50)`, старые индексы, удалить `claim_token`/`failed_at`. Down проверяется на схеме; dead-строки теряют терминальность (осознанно — откат к старому поведению).

### 7. Конфигурация, Presentation, документация

- `api/config/services.yaml`: параметры `app.outbox.retry_base_delay_seconds: 60`, `app.outbox.retry_multiplier: 2`, `app.outbox.retry_max_delay_seconds: 3600`, `app.outbox.dead_retention_hours: 720` вместо `retry_delay_seconds` (остальные без изменений); алиасы `OutboxWriterInterface` и `OutboxRelayRepositoryInterface` → `DoctrineOutboxRepository`; `OutboxDispatcherInterface` → `OutboxDispatcher`; хендлерам тег `app.outbox.handler`, диспетчеру — `!tagged_iterator app.outbox.handler`; `OutboxRelayUseCase` получает новые параметры; у `DoctrineOutboxRepository` убирается `$logger`.
- `RelayOutboxConsole` не меняется (вызывает `relay()`, выводит `Processed N outbox intent(s).`, `processed` в лог).
- Документы: `api/AGENTS.md` (чеклист 8, production описание outbox, новые роли портов/слоя `Outbox/`), `api/src/Application/AGENTS.md` (UseCase/Service — outbox-абзац; Port — `MessageBusInterface`, `OutboxWriterInterface`; Оркестрация/Event; чеклист 3, 11), `api/src/Infrastructure/AGENTS.md` (слой `Outbox/` в дереве и таблице, абзац Outbox, Messaging, `OutboxMessageMapper`/persist-описание, чеклист; убрать `storage_purge`), `api/tests/AGENTS.md` (строка про логгер `DoctrineOutboxRepository` устаревает — логгера у репозитория нет; outbox-порты). Прямо в `openspec/specs/async/spec.md` (Notes/источники), `console-observability` (Purpose) и Notes доменов `files`, `files/cleanup`, `users/update`, `users/delete`, `assets/images`, `assets/update` обновить `storage_purge` → `storage.purge`; требование `files/cleanup` меняется дельтой.

### 8. Изменяемые файлы

Application:
- `Application/Model/Outbox/OutboxIntentModel.php`, `Application/Model/Outbox/OutboxClaimModel.php`;
- `Application/Port/Outbox/OutboxWriterInterface.php`, `OutboxRelayRepositoryInterface.php`, `OutboxDispatcherInterface.php`; удалить `OutboxRepositoryInterface.php`;
- удалить `Application/Enum/Outbox/OutboxKindEnum.php`;
- `Application/UseCase/Outbox/Action/OutboxRelayUseCase.php`;
- продюсеры (замена типа зависимости): `Service/User/Lifecycle/UserLifecycleService.php`, `Service/File/Lifecycle/FileLifecycleService.php`, `Service/File/Lifecycle/FileAssignmentService.php`, `Service/Task/Lifecycle/TaskLifecycleService.php`, `UseCase/File/Action/FileCleanupUploadsUseCase.php`, `UseCase/TaskGroup/Action/TaskGroupCreateUseCase.php`, `TaskGroupAttachTaskUseCase.php`, `TaskGroupRemoveTaskUseCase.php`.

Infrastructure:
- новые `Infrastructure/Outbox/OutboxDispatcher.php`, `OutboxHandlerInterface.php`, `OutboxTypeEnum.php`, `OutboxPayloadMapper.php`, `Handler/DispatchMessageOutboxHandler.php`, `Handler/StoragePurgeOutboxHandler.php`;
- `Persistence/Doctrine/Repository/DoctrineOutboxRepository.php`, `Mapper/OutboxMessageMapper.php`, `Entity/OutboxMessageEntity.php`;
- `api/config/services.yaml`;
- миграция `api/migrations/Version20261224130000.php`.

Shared: `Shared/Utils/JitterUtils.php` (new `addJitter`).

Тесты:
- `tests/Application/UseCase/Outbox/Action/OutboxRelayUseCaseTest.php` — обновить под новые порты/типы/`type` в логах; сценарии: backoff-границы и жёсткий потолок, `available_at` не выбирается до срока, исчерпание → `failed_at` + не выбирается, `markExhaustedDead` для накопленных `attempts >= max_attempts` и отсутствие пометки у строки с активной арендой (`claimed_until > now`), очистка processed и dead по своим retention (батчами), неизвестный тип и битый payload ретраятся и становятся dead, продление lease на долгом батче и потеря lease (короткий `leaseSeconds`, стаб `OutboxDispatcherInterface`; проверка `claimed_until`, лога `Outbox lease lost during batch.`, прерывания остатка), идемпотентность id, rollback, no-op в транзакции, `storage.purge`. Для тайминг-сценариев relay собирается в тесте вручную из реальных портов TestBed + stub-диспетчер, а для сценария повтора транзакции результата — с обёрткой `TransactionManagerInterface` (осознанное отступление от `$this->bed->get(*UseCase)` из-за фиксированного конфига DI; прочие сценарии используют контейнерный use case через `CommandLogCaptureTrait`).
- `tests/Infrastructure/Persistence/Doctrine/DoctrineOutboxRepositoryTest.php` — тест получает оба порта (`OutboxWriterInterface` для записи, `OutboxRelayRepositoryInterface` для worker-методов); claim возвращает `claimToken`/`leaseUntil`/сырой payload без декодирования; `markExhaustedDead` (в т.ч. не трогает строку с `claimed_until > now` и чужим `claim_token`), `renewLease`, все `mark*` условны по токену и сбрасывают claim; `deleteFinishedBefore` уважает limit и два retention; запись `type`/`payload` для события и purge; удалить тесты legacy decode/декодирования из claim.
- новый `tests/Infrastructure/Outbox/OutboxPayloadMapperTest.php` — round-trip всех 7 типов, неизвестный класс/тип, битые поля payload; `OutboxDispatcherTest` — маршрутизация по типу, дубликат типа, неизвестный тип.
- новый `tests/Infrastructure/Persistence/Doctrine/OutboxMigrationTest.php` — на legacy-таблице: конвертация `kind`/`{class, data}` (все 7 типов, включая `FileReleasedEvent`), `storage_purge`, битый JSON/нет `data`/неизвестный class → `legacy.malformed` dead, индексы/колонки; down-восстановление (в т.ч. unknown/`legacy.malformed`).
- `tests/Utils/JitterUtilsTest.php` — `addJitter` в границах, `percent: 0`.
- `tests/Presentation/Console/Outbox/RelayOutboxConsoleTest.php` — импорт `OutboxWriterInterface`.
- `tests/Application/ArchitectureTest.php` — `testOnlyOutboxRelayDispatchesMessages`: allowlist `Infrastructure\Outbox\Handler\DispatchMessageOutboxHandler` + `MessengerMessageBus`; `OutboxRelayUseCase` убран (вызывает `deliver`), сообщение обновить.
- существующие тесты, использующие `OutboxRepositoryInterface::add*` для seed/записи, перевести на `OutboxWriterInterface`.

Async-сообщения RabbitMQ и их обработчики, кэш, лок-ключи — не меняются.

## Risks / Trade-offs

- [Rolling deploy несовместим со сменой `kind`→`type`] → миграция и код выкатываются одним релизом с остановкой всех писателей (`php` HTTP + `messenger-worker`) на окно миграции; expand-contract не делаем (проект — один релиз, окно короткое). Зафиксировано в Migration Plan.
- [Ошибка или битый JSON в legacy-строках] → валидность проверяется до каста (`IS JSON`, `jsonb_typeof`), неконвертируемые строки карантинятся в `legacy.malformed` dead, миграция не падает; миграционный тест на все кейсы + down.
- [Неизвестный тип во время деплоя] → трактуется как обычный сбой доставки (retry до `maxAttempts`), а не немедленный dead: не теряем интент при rolling deploy; цена — диагностика unknown type в логе `WARNING`/`ERROR`.
- [Одиночная доставка дольше lease] → продление срабатывает только между доставками; `leaseSeconds` (300 с) должен быть заведомо больше таймаутов внешних адаптеров; правило в AGENTS/spec Notes.
- [Потеря lease посреди батча → возможные дубли] → at-least-once и идемпотентные адаптеры; при потере остаток не доставляется, снижает дубли; чужие claim'ы не перезаписываются благодаря `claim_token`; лог `Outbox lease lost during batch.` вне транзакции.
- [Jitter в тестах] → проверять границы и детерминированный `percent: 0`; потолок жёсткий (jitter не выводит за `retry_max_delay_seconds`); интеграционные проверки времени — с допусками.
- [Исчерпанные строки раньше копились] → терминальный `failed_at` и очистка по `dead_retention_hours` (720 ч); накопленные строки помечает `markExhaustedDead` на первом прогоне relay с актуальным `max_attempts` (только без активной аренды, без константы 10 в миграции); ручной разбор dead — SQL по `failed_at IS NOT NULL`.
- [Логи внутри повторяемой транзакции] → исходы логируются после успешного `reportOutcome` вне `run()`, retry не дублирует записи; лог потери lease — после `renewLease` вне замыкания.
- [Новые роли/имена в AGENTS] → `OutboxWriterInterface` (порт записи, не `*RepositoryInterface`) и `OutboxPayloadMapper` (Mapper payload'а, не Model↔Entity) явно описываются в `Application/AGENTS.md`/`Infrastructure/AGENTS.md`, чтобы reviewer не счёл это недокументированным отступлением.

## Migration Plan

1. Остановить всех писателей outbox в БД на окно релиза: `messenger-worker` и HTTP `php` (API недоступен/на maintenance); иначе старый код вставляет `COLUMN_KIND` в переименованную таблицу.
2. Применить миграцию `Version20261224130000` (схема + конвертация данных + индексы; без backfill dead); проверить `doctrine:schema:validate`.
3. Выкатить код одной версией (Application/Infrastructure/config/документы) и поднять `php` + `messenger-worker`.
4. Первый прогон relay: `markExhaustedDead` переводит оставшиеся исчерпанные pending-строки в dead с актуальным `max_attempts`; очистка удаляет просроченные processed/dead; сконвертированные pending-интенты доставляются.
5. Откат: остановить всех писателей, выполнить down-миграцию, откатить код. Legacy-имя `FileReleasedEvent` после отката не восстанавливается (станет `FileDetachedEvent`); dead-строки теряют `failed_at` и снова не выбираются условием `attempts < max_attempts`, как в старой версии; `legacy.malformed` остаётся `dispatch_message` с битым payload.
