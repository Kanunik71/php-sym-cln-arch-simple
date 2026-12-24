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
- `Infrastructure/Outbox/OutboxPayloadMapper.php` — явные `encodeMessage(object $message): ...` / `decodeMessage(string $type, string $payload): object`, `encodeStoragePurge(string $storageKey): string` / `decodeStoragePurge(string $payload): string`. Поля перечисляются явно (не полагаемся на `json_encode` публичных свойств), при декодировании — строгая валидация типов полей и `LogicException` на неизвестный тип/битую форму (как сейчас в `OutboxMessageMapper`). Новый тип = кейс enum + ветки mapper'а + handler; ядро Application не трогается.

Рассматривались отдельные codec-классы на тип с тегом DI; отклонено — на 7 типов это лишние файлы, whitelist в одном mapper'е читается проще. `OutboxMessageMapper` (`Persistence/Doctrine/Mapper`) остаётся только для строки БД ↔ `OutboxIntentModel` (без сериализации событий и legacy-алиасов).

### 2. Application: роли и порты

Отступление от правила «закрытое множество — typed enum»: `OutboxIntentModel::$type` — `string`, а не enum. Причина: множество типов открыто (его пополняет инфраструктура/внешние воркеры), закрытый enum в Application как раз и был проблемой; словарь принадлежит `Infrastructure/Outbox`. В модели фиксируется комментарием.

- **Model** `Application/Model/Outbox/OutboxIntentModel` — `{id: string, type: string, payload: string, attempts: int}`; без nullable-полей и фабрик-union'ов. Раздел AGENTS — «Model».
- **Model** `Application/Model/Outbox/OutboxClaimModel` — `{claimToken: string, leaseUntil: DateTimeImmutable, intents: list<OutboxIntentModel>}`.
- **Model/Enum** `Application/Enum/Outbox/OutboxKindEnum` — удаляется.
- **Port** `OutboxWriterInterface` — продюсерская сторона, сигнатуры без изменений: `addMessage`, `addMessages`, `addStoragePurge`, `addStoragePurges`. Продюсеры (`UserLifecycleService`, `FileLifecycleService`, `FileAssignmentService`, `TaskLifecycleService`, `FileCleanupUploadsUseCase`, `TaskGroupCreateUseCase`, `TaskGroupAttachTaskUseCase`, `TaskGroupRemoveTaskUseCase`) меняют тип зависимости на writer. Это использование одного адаптера двумя портами (как `*RepositoryInterface` + `*LockInterface`).
- **Port** `OutboxRelayRepositoryInterface` — worker-сторона:
  - `claimBatch(DateTimeImmutable $now, DateTimeImmutable $leaseUntil, int $limit, int $maxAttempts): OutboxClaimModel`;
  - `renewLease(string $claimToken, DateTimeImmutable $leaseUntil): int` (число обновлённых строк);
  - `markProcessed(string $id, string $claimToken): void`;
  - `markFailed(string $id, string $error, DateTimeImmutable $availableAt, string $claimToken): void`;
  - `markDead(string $id, string $error, string $claimToken): void`;
  - `deleteFinishedBefore(DateTimeImmutable $processedBefore, DateTimeImmutable $deadBefore, int $limit): int`.
- **Port** `OutboxDispatcherInterface::dispatch(OutboxIntentModel $intent): void` — единственная зависимость relay от доставки. Ошибка любого рода (исключение handler'а, неизвестный тип, ошибка decode) — временный сбой доставки; постоянных ошибок с немедленным dead нет (см. решение 5).
- **UseCase** `OutboxRelayUseCase` (Action, `UseCase/Outbox/Action`, раздел AGENTS «UseCase и Service», «Масштаб и batch-переборы», «Повторяемость run()»): зависимости — `OutboxRelayRepositoryInterface`, `OutboxDispatcherInterface`, `TransactionManagerInterface`, `LoggerInterface`, конфиг. Ни `MessageBusInterface`, ни `FileStorageInterface`.

Разделение writer/relay-порта — по роли потребителя (продюсеры не видят worker-методы); один Doctrine-адаптер реализует оба.

### 3. Infrastructure/Outbox

Новый технический слой `Infrastructure/Outbox/` (первый уровень — техническая задача «доставка эффектов outbox», допустимо по `Infrastructure/AGENTS.md`):

- `OutboxDispatcher` реализует `OutboxDispatcherInterface`; в конструктор получает `iterable $handlers` (тег `app.outbox.handler`), строит карту `type → handler`; дубликат типа — `LogicException` на сборке; неизвестный тип при `dispatch` — `LogicException` (relay трактует как сбой доставки).
- `OutboxHandlerInterface` (внутренний контракт инфраструктуры, Application его не видит): `types(): list<string>`, `handle(OutboxIntentModel $intent): void`.
- `Handler/DispatchMessageOutboxHandler` — `types()` = все типы событий; decode payload → событие, `MessageBusInterface::dispatch($event, $intent->id)` (id интента — idempotency key, как сейчас).
- `Handler/StoragePurgeOutboxHandler` — `types()` = `[storage.purge]`; decode → `FileStorageInterface::delete($key)`.

`MessageBusInterface` по-прежнему вызывает только адаптер (теперь `DispatchMessageOutboxHandler`), а не use case; `ArchitectureTest::testOnlyOutboxRelayDispatchesMessages` обновляется на новый allowlist.

### 4. Doctrine-адаптер и лексика запросов

`DoctrineOutboxRepository` реализует `OutboxWriterInterface` и `OutboxRelayRepositoryInterface`; logger из конструктора убирается (логирует только relay), инжектится `OutboxPayloadMapper`. Все записи и worker-запросы — raw SQL через `EntityManagerInterface::getConnection()`, имена таблицы/колонок — из констант `OutboxMessageEntity`.

- Writer: `addMessages` — bulk `INSERT` как сейчас, но колонки `type`/`payload` (кодирует mapper); `addStoragePurge(s)` — тот же путь (единый формат). Существующая разнобойность (raw INSERT для сообщений vs `persist` для purge) убирается.
- `claimBatch`: генерирует `claimToken` (`UidUtils::generate()`), в одной инструкции:
  `UPDATE ... SET claimed_until = :leaseUntil, claim_token = :claimToken, attempts = attempts + 1 WHERE id IN (SELECT id ... WHERE processed_at IS NULL AND failed_at IS NULL AND available_at <= :now AND attempts < :maxAttempts AND (claimed_until IS NULL OR claimed_until <= :now) ORDER BY created_at, id LIMIT :limit FOR UPDATE SKIP LOCKED) RETURNING id, type, payload, attempts`. Возвращает `OutboxClaimModel`; декодирования payload в claim нет.
- `renewLease`: `UPDATE ... SET claimed_until = :leaseUntil WHERE claim_token = :claimToken AND processed_at IS NULL AND failed_at IS NULL`, возвращает affected rows.
- `markProcessed` / `markFailed` / `markDead`: `UPDATE ... WHERE id = :id AND claim_token = :claimToken AND processed_at IS NULL AND failed_at IS NULL`; сбрасывают `claim_token`, `claimed_until`; ставят `processed_at` / `last_error+available_at` / `failed_at+last_error`. Потерянный lease — 0 строк, no-op.
- `deleteFinishedBefore`: `DELETE ... WHERE id IN (SELECT id ... WHERE (processed_at IS NOT NULL AND processed_at < :processedBefore) OR (failed_at IS NOT NULL AND failed_at < :deadBefore) LIMIT :limit FOR UPDATE SKIP LOCKED)`.
- `OutboxMessageEntity`: `COLUMN_TYPE` (string 100) вместо `COLUMN_KIND`, `COLUMN_CLAIM_TOKEN` (uuid nullable), `COLUMN_FAILED_AT` (nullable); удалить `OutboxKindEnum` из маппинга; индекс-аннотации `IDX_OUTBOX_PENDING`, `IDX_OUTBOX_PROCESSED`, новый `IDX_OUTBOX_FAILED` (partial-предикаты — в миграции, как сейчас).
- `OutboxMessageMapper`: только `toIntent(array $row, AbstractPlatform $platform): OutboxIntentModel`.

### 5. Алгоритм relay

Конфиг `OutboxRelayUseCase`: `batchSize`, `maxAttempts`, `retryBaseDelaySeconds`, `retryMultiplier`, `retryMaxDelaySeconds`, `retentionHours`, `deadRetentionHours`, `leaseSeconds`, `batchJitterMs`, `cleanupBatchSize`.

1. `isActive()` → 0 (как сейчас).
2. Очистка: цикл `deleteFinishedBefore(now − retentionHours, now − deadRetentionHours, cleanupBatchSize)` в короткой транзакции; пока удалено == cleanupBatchSize — jitter-пауза и повтор.
3. Батч-цикл: claim в короткой транзакции (`now`, `leaseUntil = now + leaseSeconds`, `batchSize`, `maxAttempts`). Пустой `intents` → возврат `delivered`.
4. Доставка вне транзакции. Перед каждой доставкой: если с последнего claim/продления прошло ≥ половины `leaseSeconds` — `renewLease(claimToken, now + leaseSeconds)` в короткой транзакции. Продление должно обновить все строки батча (`updated === count($intents)`): строки помечаются только в конце батча, поэтому все ещё «наши», если lease не потерян. Если обновилось меньше — lease потерян: `WARNING` в лог, остаток батча не доставляем; уже доставленные/проваленные интенты всё равно идут в `reportOutcome` (их отметки с прежним токеном — no-op для перехваченных строк).
5. `reportOutcome` в короткой транзакции по `claimToken`:
   - успех → `markProcessed`;
   - ошибка и `attempts >= maxAttempts` → `markDead`, `ERROR`-лог `Outbox intent delivery exhausted.`;
   - ошибка и `attempts < maxAttempts` → `markFailed` с `availableAt = now + delay`, `WARNING`-лог `Outbox intent delivery failed.`;
   - `delay = min(retryMaxDelaySeconds, retryBaseDelaySeconds × retryMultiplier^(attempts − 1))` секунд + jitter 0..10 % (`JitterUtils::addJitter(int $value, int $percent = 10): int` — новый чистый метод в `Shared/Utils/JitterUtils`). Тесты проверяют границы, `percent: 0` даёт детерминированное значение.
6. Лог-контекст: `intent_id`, `type`, `attempt`, `max_attempts`, `exception` (`kind` → `type`). Сбой decode/неизвестный тип — такой же сбой доставки (retry с backoff → dead по `maxAttempts`). Это осознанно: при rolling deploy старый воркер может увидеть `type`, добавленный новым кодом; немедленный dead потерял бы интент, а ретраи переживают окно деплоя. `availableAt`/dead для неизвестного типа — как у прочих ошибок.
7. После батча — `JitterUtils::pause(batchJitterMs)`; счётчик возврата — только `processed`.

Продление не спасает одиночную доставку дольше lease (PHP-воркер синхронный): `leaseSeconds` должен быть заведомо больше таймаута внешнего вызова — фиксируется в AGENTS/spec Notes.

### 6. Миграция БД

Новая миграция после `Version20261223090000` (`Version20261224120000`), up:
1. Добавить `claim_token uuid NULL`, `failed_at timestamptz NULL`.
2. Конвертировать данные до переименования колонки:
   - `kind = 'dispatch_message'`: `payload::jsonb ->> 'class'` → новый `type` по карте (`TaskCreatedEvent` → `task.created`, `FileDetachedEvent` и legacy `FileReleasedEvent` → `file.detached`, `TaskGroupRecalculationByGroupIdsRequestedEvent` → `task_group.recalculation_by_group_ids_requested`, `TaskGroupRecalculationByTaskRequestedEvent` → `task_group.recalculation_by_task_requested`, `UserRegisteredEvent` → `user.registered`, `UserUpdatedEvent` → `user.updated`), `payload = (payload::jsonb -> 'data')::text` (одним `UPDATE`: SET-выражения видят старые значения строки);
   - `kind = 'storage_purge'` → `type = 'storage.purge'`, payload уже `{"storageKey": ...}` без изменений; неизвестные пары `kind`/`class` (если есть) остаются как есть и после релиза станут обычной ошибкой доставки → dead;
3. `ALTER TABLE outbox_messages RENAME COLUMN kind TO type`, `ALTER COLUMN type TYPE varchar(100)`;
4. Backfill dead: `UPDATE ... SET failed_at = NOW() WHERE processed_at IS NULL AND failed_at IS NULL AND attempts >= 10` (10 = дефолт `app.outbox.max_attempts`; если в окружении лимит другой — значение синхронизировать при выкатке);
5. Индексы: пересоздать `IDX_OUTBOX_PENDING` (`available_at, created_at, id WHERE processed_at IS NULL AND failed_at IS NULL`), `IDX_OUTBOX_PROCESSED` (`processed_at WHERE processed_at IS NOT NULL`), добавить `IDX_OUTBOX_FAILED` (`failed_at WHERE failed_at IS NOT NULL`).

Down: обратная конвертация `type` → `kind`/`{class, data}` (`file.detached` → `FileDetachedEvent`; legacy-имя `FileReleasedEvent` не восстанавливается), `type` → `kind varchar(50)`, старые индексы, удаление `claim_token`/`failed_at`. Down проверяется на схеме, данные dead-строк теряют терминальность (осознанно — откат к старому поведению).

### 7. Конфигурация, Presentation, документация

- `api/config/services.yaml`: параметры `app.outbox.retry_base_delay_seconds: 60`, `app.outbox.retry_multiplier: 2`, `app.outbox.retry_max_delay_seconds: 3600`, `app.outbox.dead_retention_hours: 720` вместо `retry_delay_seconds` (остальные без изменений); алиасы `OutboxWriterInterface` и `OutboxRelayRepositoryInterface` → `DoctrineOutboxRepository`; `OutboxDispatcherInterface` → `OutboxDispatcher`; хендлерам тег `app.outbox.handler`, диспетчеру — `!tagged_iterator app.outbox.handler`; `OutboxRelayUseCase` получает новые параметры; у `DoctrineOutboxRepository` убирается `$logger`.
- `RelayOutboxConsole` не меняется (вызывает `relay()`, выводит `Processed N outbox intent(s).`, `processed` в лог).
- Документы: `api/AGENTS.md` (чеклист 8, production описание outbox), `api/src/Application/AGENTS.md` (UseCase/Service — outbox-абзац; Port — `MessageBusInterface`; Оркестрация/Event; чеклист 3, 11), `api/src/Infrastructure/AGENTS.md` (слой `Outbox/` в дереве и таблице, абзац Outbox, Messaging, чеклист), `api/tests/AGENTS.md` (если упоминает `OutboxRepositoryInterface`/outbox). Прямо в `openspec/specs/async/spec.md` (Notes/источники) и `console-observability` (Purpose) обновить устаревшие места после archive/в apply; Notes других спек, ссылающиеся на `storage_purge` (files, files/cleanup, users/update, users/delete, assets/images, assets/update), обновить на `storage.purge`.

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
- миграция `api/migrations/Version20261224120000.php`.

Shared: `Shared/Utils/JitterUtils.php` (new `addJitter`).

Тесты:
- `tests/Application/UseCase/Outbox/Action/OutboxRelayUseCaseTest.php` — обновить под новые порты/типы/`type` в логах; сценарии: backoff-границы и потолок, `available_at` не выбирается до срока, исчерпание → `failed_at` + не выбирается, очистка processed и dead по своим retention (батчами), неизвестный тип и битый payload ретраятся и становятся dead, продление lease на долгом батче и потеря lease (короткий `leaseSeconds`, стаб `OutboxDispatcherInterface` в конструкции relay; проверка `claimed_until`/прерывания остатка), идемпотентность id, rollback, no-op в транзакции, `storage.purge`.
- `tests/Infrastructure/Persistence/Doctrine/DoctrineOutboxRepositoryTest.php` — claim возвращает `claimToken`/`leaseUntil`/сырой payload без декодирования; `renewLease`; все `mark*` условны по токену и сбрасывают claim; `deleteFinishedBefore` уважает limit и два retention; запись `type`/`payload` для события и purge; удалить тесты legacy decode/декодирования из claim.
- новый `tests/Infrastructure/Outbox/OutboxPayloadMapperTest.php` — round-trip всех 7 типов, неизвестный класс/тип, битые поля payload; `OutboxDispatcherTest` — маршрутизация по типу, дубликат типа, неизвестный тип.
- новый `tests/Infrastructure/Persistence/Doctrine/OutboxMigrationTest.php` — на отдельной legacy-таблице: конвертация `kind`/`{class, data}` (включая `FileReleasedEvent`), backfill dead, индексы/колонки; down-восстановление.
- `tests/Utils/JitterUtilsTest.php` — `addJitter` в границах, `percent: 0`.
- `tests/Presentation/Console/Outbox/RelayOutboxConsoleTest.php` — импорт `OutboxWriterInterface`.
- `tests/Application/ArchitectureTest.php` — `testOnlyOutboxRelayDispatchesMessages`: разрешён `Infrastructure\Outbox\Handler\DispatchMessageOutboxHandler` вместо `OutboxRelayUseCase`, сообщение обновить.
- существующие тесты, использующие `OutboxRepositoryInterface::add*` для seed/записи, перевести на `OutboxWriterInterface`.

Async-сообщения RabbitMQ и их обработчики, кэш, лок-ключи — не меняются.

## Risks / Trade-offs

- [Rolling deploy несовместим со сменой `kind`→`type`] → миграция и код выкатываются одним релизом с остановкой worker'а на окно миграции; expand-contract не делаем (проект — один релиз, окно короткое). Зафиксировать в Migration Plan.
- [Ошибка SQL-конвертации payload] → миграционный тест на legacy-строках всех типов + down-миграция.
- [Неизвестный тип во время деплоя] → трактуется как обычный сбой доставки (retry до `maxAttempts`), а не немедленный dead: не теряем интент при rolling deploy; цена — диагностика unknown type в логе `WARNING`/`ERROR`.
- [Одиночная доставка дольше lease] → продление не сработает внутри синхронного вызова; `leaseSeconds` (300 с) заведомо больше таймаутов внешних адаптеров, правило в Notes.
- [Потеря lease посреди батча → возможные дубли] → at-least-once и идемпотентные адаптеры; при потере остаток не доставляется, снижает дубли; чужие claim'ы не перезаписываются благодаря `claim_token`.
- [Jitter в тестах] → проверять границы и детерминированный `percent: 0`; интеграционные проверки времени — с допусками.
- [Исчерпанные строки раньше копились] → терминальный `failed_at` и очистка по `dead_retention_hours` (720 ч); бэкфилл в миграции; ручной разбор dead — SQL по `failed_at IS NOT NULL`.
- [Backfill dead в миграции завязан на дефолт `max_attempts = 10`] → синхронизировать значение при выкатке, если параметр переопределён; отметить в Migration Plan.

## Migration Plan

1. Остановить worker (`messenger-worker`) на время релиза (или принять короткое окно, когда запись в outbox невозможна).
2. Применить миграцию `Version20261224120000` (схема + конвертация данных + backfill dead + индексы); проверить `doctrine:schema:validate`.
3. Выкатить код одной версией (Application/Infrastructure/config/документы).
4. Запустить worker; первый прогон чистит просроченные processed/dead и доставляет сконвертированные pending-интенты.
5. Откат: остановить worker, выполнить down-миграцию, откатить код. Legacy-имя `FileReleasedEvent` после отката не восстанавливается (станет `FileDetachedEvent`); dead-строки снова невыбираемы по `attempts < max_attempts`, как в старой версии.
