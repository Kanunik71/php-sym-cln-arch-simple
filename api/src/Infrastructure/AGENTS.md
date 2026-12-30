# Infrastructure: Layer-first

В `Infrastructure/` каталоги группируются **по техническому слою** (что делает адаптер), а не по сущности.

`Application/` тоже layer-first, но первый уровень там — роль use case (`Service/`, `Model/`, `Port/`, …), и уже внутри — сущность. Здесь первый уровень — технология. Класть `Infrastructure/Task/` нельзя.

```
# ❌ сущность на первом уровне Infrastructure
Infrastructure/Task/DoctrineTaskRepository.php
Infrastructure/User/DoctrineUserRepository.php

# ✅ слой, затем технология и роль
Infrastructure/Persistence/Doctrine/Repository/DoctrineTaskRepository.php
Infrastructure/Persistence/Doctrine/Repository/DoctrineUserRepository.php
```

Новый класс кладётся в существующий слой по роли. Новый первый уровень появляется только для новой технической задачи (хранилище, брокер, внешний API).

---

## Слои

```
Infrastructure/
├── Persistence/    # БД: Entity, Mapper, Repository, транзакции
├── Cache/          # Redis-адаптер CacheInterface
├── Mutex/          # мьютексы на symfony/lock
├── Messaging/      # async MessageHandler по сущности
├── Outbox/         # доставка эффектов outbox: диспетчер, handlers, payload-Mapper
├── Scheduler/      # периодические задачи (Symfony Scheduler)
├── Logging/        # best-effort адаптер operational-каналов command/db (SafeLoggerAdapter)
├── Security/       # JWT, пароли, Symfony Security
├── Storage/        # файловое хранилище
├── Routing/        # URL скачивания файлов
└── Notification/   # почта, SMS, Twig-шаблоны
```

### Persistence

Хранение Application Model в БД. Сейчас единственная технология — Doctrine; при появлении другой (например Elasticsearch) она станет соседней папкой рядом с `Doctrine/`.

```
Persistence/Doctrine/
├── DoctrineTransactionManager.php   # TransactionManagerInterface + ретрай юнита работы
├── ResettableEntityManager.php      # EntityManagerInterface: подмена закрытого EM после сбоя flush
├── EntityReferenceAdapter.php       # getReference по id без загрузки агрегата
├── Entity/                          # модели таблиц
├── Mapper/                          # Application *Model ↔ Entity
├── Repository/                      # реализации Application *RepositoryInterface
├── Link/                            # межагрегатные связи и ссылки (upsert/delete/clear)
├── Schema/                          # NoForeignKeySchemaSubscriber (postGenerateSchema)
├── Utils/                           # статические хелперы под Doctrine
├── Relations/                       # read-связи: DoctrineRelations, корзины, *RelationsLoader
└── Query/
    ├── Common/                      # DoctrineFilterApplier, DoctrinePaginationApplier
    └── {Entity}/                    # fetcher, criteria applier, *DoctrineMap
```

| Папка | Что лежит | Примеры |
|-------|-----------|---------|
| корень `Doctrine/` | транзакции, ретрай и ссылки на Entity | `DoctrineTransactionManager`, `ResettableEntityManager`, `EntityReferenceAdapter` |
| `Entity/` | Doctrine-сущности таблиц | `AccountEntity`, `AccountUserEntity`, `TaskEntity`, `TaskUserEntity`, `UserEntity`, `AssetEntity`, `AssetFileEntity`, `FileEntity`, `TaskGroupEntity`, `UserNotificationPreferencesEntity` |
| `Mapper/` | `*Model` ↔ Entity (`toModel` / `toEntity`, для read-связей — `toViewModel` / `toDetailModel`) | `TaskMapper`, `UserMapper`, `AssetMapper`, `FileMapper`, `TaskGroupMapper`, `NotificationPreferenceMapper`, `AccountMapper` |
| `Repository/` | Application Port (`*RepositoryInterface`, `*LockInterface`) | `DoctrineAccountRepository`, `DoctrineUserRepository`, `DoctrineAssetRepository`, `DoctrineFileRepository`, `DoctrineTaskRepository`, `DoctrineTaskGroupRepository`, `DoctrineNotificationPreferenceRepository`, `DoctrineOrphanCleanupRepository`, `DoctrineRetentionRepository` |
| `Link/` | Application Port (`*LinkInterface`): межагрегатные связи и ссылки на файлы | `DoctrineAssetTaskLink`, `DoctrineTaskGroupTaskLink`, `DoctrineUserAvatarLink` |
| `Schema/` | подписчики генерации схемы Doctrine | `NoForeignKeySchemaSubscriber` |
| `Utils/` | статические Doctrine-хелперы | `DoctrineUuidUtils`, `DoctrineLockUtils`, `DoctrineRetryUtils`, `DoctrineCollectionAssertUtils` |
| `Query/Common/` | общий operator→DQL, pagination/sort | `DoctrineFilterApplier`, `DoctrinePaginationApplier` |
| `Query/{Entity}/` | fetcher + field→DQL map + criteria applier + строка-проекция read-связи | `UserEntityFetcher`, `UserListCriteriaApplier`, `UserFilterFieldDoctrineMap`, `AssetEntityFetcher`, `AssetFileEntityFetcher`, `TaskEntityFetcher`, `TaskUserEntityFetcher`, `TaskUserRow`, `FileEntityFetcher`, `TaskGroupEntityFetcher`, `NotificationPreferenceEntityFetcher` |
| `Relations/` | read-связи: сборщик, типизированные корзины-очереди, сборка под модель | `DoctrineRelations`, `DoctrineRelationsFactory`, `EntityRelationMap`, `ListRelationMap`, `AssetRelationsLoader`, `TaskRelationsLoader` |

Application `*FilterFieldEnum` — whitelist API filter-полей (value, type). `*SortFieldEnum` — whitelist sort-полей.
**DQL path** — только в Infrastructure `*FilterFieldDoctrineMap` / `*SortFieldDoctrineMap`.
Поле фильтра и сортировки — только колонка **корневой** таблицы агрегата: `*DoctrineMap`
тотален (каждый case enum имеет путь), `*CriteriaApplier` не делает `JOIN`/`DISTINCT`
и не добавляет подзапросы за связями; count — по корню с тем же WHERE. Связь — это
scope явного запроса/метода порта (`EXISTS` semi-join внутри отдельного Query),
а не поле generic-фильтра.

**DQL / QueryBuilder:** имена свойств Entity не хардкодить строками — брать из `*Entity::FIELD_*`
(Doctrine property name, не SQL column). Пример: `UserEntity::FIELD_EMAIL`, `AssetEntity::FIELD_OWNER`.
Алиасы QB (`'a'`, `'u'`) — локальные литералы, ок. API whitelist полей — Application `*Enum` + `*DoctrineMap`,
не `FIELD_*` напрямую из Application.

**SQL / DBAL (Connection):** имена таблиц и колонок БД не хардкодить строками — брать из констант Entity:

| Константа | Что | Пример |
|-----------|-----|--------|
| `TABLE` | имя таблицы | `TaskEntity::TABLE` |
| `COLUMN_*` | SQL column name | `TaskEntity::COLUMN_STATUS` |
| `JOIN_TABLE_*` | join-таблица (на owning Entity) | `TaskGroupEntity::JOIN_TABLE_TASK` |
| `JOIN_COLUMN_*` | колонка join-таблицы | `TaskGroupEntity::JOIN_COLUMN_TASK_ID` |

`FIELD_*` — только DQL/property. `COLUMN_*` / `TABLE` / `JOIN_*` — только raw SQL.
В `#[ORM\Table]` / `#[ORM\Column(name: …)]` / JoinColumn — тоже константы, не дублировать литералы.
Результат `fetch*`: ключи row — через те же `COLUMN_*` / `JOIN_COLUMN_*`.
Алиасы SQL (`tgt`, `t`) и computed-алиасы (`task_count`) — литералы, ок.

**Списки id.** Перед SQL-параметрами (`IN (...)` / DQL `OR`) список id нормализуется
`ArrayUtils::uniquePreservingOrder($ids)`, перед локами — `ArrayUtils::uniqueSorted($ids)`
(дедуп + порядок по возрастанию id). Это техническая санитизация границы «id → SQL»:
контракт `listByIds(list<string>)` не требует уникальности от вызывающего.

Репозиторий снаружи отдаёт Application `*Model` / `*ViewModel` / скаляр, внутри работает с Entity. Mapper — единственное место, где Model встречается с Doctrine Entity. Связи на запись — через `EntityReferenceAdapter::getReference`, без lazy-load.

**Локи и гонки.** Блокировки строк — пессимистичные (`*LockInterface`) или оптимистичные через version-колонку корня агрегата (`#[ORM\Version]`; сейчас `assets.version` для `AssetUpdateUseCase`). Оптимистичная версия принадлежит корню: любой писатель корня, включая raw soft-delete, обязан её инкрементировать; дочерние link-строки отдельной версии не имеют и защищены версией корня. Конфликт версии не повторяется менеджером транзакций: `DoctrineTransactionManager` откатывает транзакцию и бросает `TransactionConflictException` (порт); use case может повторить попытку целиком через `ConflictRetryUtils` (свежий PREPARE + транзакция) и после исчерпания замаппить конфликт в `409`; при этом зависящие от состояния ссылки и diff пересчитываются внутри `run()`, чтобы retry на дедлоке или конфликте версии перечитывал состояние. Лок берётся только когда без него ломается бизнес-результат (конкурентная запись может нарушить инвариант, потерять данные, дать неверный ответ) или бизнес явно требует, чтобы гонка (в том числе отзыв прав) ни при каких условиях не пропустила операцию; по возможности локов избегаем — идемпотентные мутации, порядок которых не важен, выполняются без блокировки, а гонка на отзыве прав после проверки по умолчанию допустима (проверки — в PREPARE без локов, целостность ссылок обеспечивают явные удаления в lifecycle/use case и фоновая сверка сирот; временная сирота при гонке допустима). Порты строковых локов — отдельные `*LockInterface` на агрегат (`UserLockInterface`, `TaskLockInterface`, `TaskGroupLockInterface`, `AssetLockInterface`, `FileLockInterface`, `FileUploadLockInterface`); их реализует тот же Doctrine-репозиторий, а `*RepositoryInterface` методов локов не содержит. Зависеть от `*LockInterface` может только `UseCase` (`ArchitectureTest::testOnlyUseCasesDependOnRowLocks`), `Service` получает уже залоченные модели/факты. Режим лока виден в имени метода порта: `lockForUpdateByIds()` — эксклюзивный `FOR UPDATE`, `lockForKeyShareByIds()` — слабый `FOR KEY SHARE`. Оба требуют активной транзакции: `DoctrineLockUtils::assertTransactionActive()` бросает `LogicException` вне `run()`. Строки, которые use case проверяет и меняет в одной транзакции под локом, читаются `SELECT … FOR UPDATE` в детерминированном порядке (по id — иначе deadlock). Конкурентное удаление обязано перепроверять предикат в той же инструкции (`DELETE … WHERE status = …`, `FOR UPDATE SKIP LOCKED`), иначе после ожидания лока оно удалит уже изменённую строку. Файл удаляется, только если на него не осталось ссылок (`asset_file`, `users.avatar_file_id`). Явный `FOR KEY SHARE` (`DoctrineLockUtils`) блокирует удаление и смену PK, но не обычные UPDATE; новых локов при создании ссылок не добавляем — гонка может дать временную сироту до `app:orphans:cleanup`. Состав `task_users` (участники задачи) защищён локом строки `tasks` `FOR UPDATE`: и проверка доступа, и изменение участников (`TaskChangeStatusUseCase`) держат лок корня задачи, иначе между проверкой и записью можно не увидеть удаление/добавление участника. Read-only ссылка на задачи (`lockForKeyShareByIds` + `lockUsersForKeyShareByTaskIds`) берёт `FOR KEY SHARE` на `tasks` и явно на строки `task_users`: блокирует удаление, конфликтует с `FOR UPDATE` писателей (они ждут commit), но не мешает обычным UPDATE не-ключевых полей. `FileLockInterface` лочит файлы по id только в `FileDeleteUnreferencedUseCase` (`FOR UPDATE`); очистка upload-кандидатов (`FileCleanupUploadsUseCase`) читает активные файлы через `FileRepositoryInterface::listByIds()` и hard-delete-ит их без ссылок без лока; привязка файлов к ассету/аватару локи не берёт — владение/активность добавляемых файлов проверяются в PREPARE через `FileAssignmentService::prepare` (`FileRepositoryInterface::listByIds` + `assertAttachable`), гонка с удалением даёт временную сироту до `app:orphans:cleanup`. Единый порядок захвата локов существующих строк (явные `*LockInterface` или первая `UPDATE`/`DELETE`-мутация строки) — по типам из `openspec/specs/transactions/spec.md` («Единый порядок типов строк»): `users → refresh_tokens → user_notification_preferences → file_uploads → accounts → account_users → tasks → task_users → task_groups → task_group_task → assets → asset_task → files → asset_file`; внутри типа явные локи — по `id`. Корень сущности блокируется раньше её подсущностей; owned-подсущности идут после своего корня, связь двух корней — после обоих (в блоке более позднего); `INSERT` новых строк и изменение уже заблокированной строки порядок не нарушают. `outbox_messages`, фоновые `app:data:cleanup-deleted` и `app:orphans:cleanup` вне порядка. Порядок снижает вероятность дедлоков, но не исключает их (пакетные операции, неявные блокировки уникальности, вставки, конфликты при `flush`); retryable-конфликты БД покрывает повтор транзакции (§ «Транзакция и flush»).

**Транзакция и flush.** Репозиторий не владеет ни транзакцией, ни flush: `save`/`delete` только `persist`/`remove`. Единственный flush — в `TransactionManagerInterface::run` перед `commit`: один flush на юнит работы, даже если в нём несколько `save`. Вне `run` запись не сохраняется, поэтому любой write-путь (use case, job, тест) открывает транзакцию. `save` возвращает модель из уже загруженной/созданной сущности, без повторного `findById`.

**Ретраи транзакции.** `DoctrineTransactionManager::run()` для внешнего вызова повторяет юнит работы целиком при retryable-ошибке БД: классификация — `DoctrineRetryUtils::classify()` → `DoctrineRetryKindEnum` (`Conflict` — `DeadlockException` `40P01`/`40001`, retryable-исключения DBAL, `OptimisticLockException('Commit failed', previous)` с retryable-`previous`; `LockWaitTimeout` — `LockWaitTimeoutException` `55P03`). Конфликт оптимистичной версии (`OptimisticLockException` с сущностью) не повторяется менеджером: `DoctrineRetryUtils::isOptimisticLockConflict()` → `TransactionConflictException` (порт) сразу после отката и восстановления EntityManager; повтор всего сценария и маппинг в `409` — на стороне use case (`ConflictRetryUtils`). Constraint violations, `ConnectionLost` и прочие ошибки не повторяются. Лимит попыток: `Conflict` — `app.db.retry_max_attempts` (5 всего), `LockWaitTimeout` — `min(app.db.retry_max_attempts, app.db.retry_lock_wait_max_attempts)` (2), т.к. транзакция уже простояла полный `lock_timeout`. Задержка перед повтором — `min(app.db.retry_max_delay_ms, app.db.retry_base_delay_ms * app.db.retry_multiplier^(attempt-1))` (50/2/500), пауза `JitterUtils::pause()` (случайные `0..delay`). Каждый повтор (`WARNING`), исчерпание и сбой отката (`ERROR`) пишутся в канал `db` через `app.logger.db` (`SafeLoggerAdapter` → `monolog.logger.db`; профиль в `monolog.yaml`, prod — always-on JSON `*.db.log`) с полями `event` (`retry`/`exhausted`/`rollback_failed`), `kind`, `attempt`, `max_attempts`, `delay_ms`, `operation` (класс use case из `ReflectionFunction`), `exception_class`, `sqlstate`, `exception`. После последней попытки исходное исключение пробрасывается без изменения контракта. Вложенный `run()` присоединяется к родителю и не повторяется отдельно.

**Восстановление EntityManager.** `DoctrineTransactionManager` инжектит `ResettableEntityManager` (декоратор `EntityManagerInterface`, алиас `EntityManagerInterface` → он; внутри завернут `@doctrine.orm.entity_manager`). ORM закрывает `EntityManager` при ошибке `flush`; после любого сбоя транзакции менеджер вызывает `clear()` для открытого EM или `reset()` для закрытого — декоратор создаёт новый `EntityManager` на том же `Connection`, `Configuration` и `EventManager`. Перед восстановлением выполняется безопасный откат: `rollBack()` только если `isTransactionActive()`, ошибка отката логируется и не маскирует исходное исключение (`commit()`-ошибки ORM заворачивает в `OptimisticLockException`, DBAL уже без активной транзакции). Новый EM не проходит `ManagerConfigurator` DoctrineBundle; ORM-фильтры в проекте не настроены — при их появлении `reset()` должен их применять.

**Outbox.** `outbox_messages` — durable-журнал post-commit эффектов: `type` (стабильный идентификатор контракта: `task.created`, `file.detached`, `task_group.recalculation_by_task_requested`, `task_group.recalculation_by_group_ids_requested`, `user.registered`, `user.updated`, `storage.purge`) + `payload` (JSON-объект полей эффекта, без имён классов). Типы и payload-объекты: `OutboxTypeEnum` живёт в `Application/Enum/Outbox` (семь стабильных типов), payload'ы — Application-события (включая `StoragePurgeEvent`) с `fromArray`/`toArray` своего wire-контракта. `Infrastructure/Outbox/OutboxPayloadMapper` (`encode`/`decode`) проверяет соответствие `type` и класса payload'а, сериализует явные поля, строгая валидация, `LogicException` на несовпадение/неизвестный тип/битую форму. `DoctrineOutboxRepository` реализует `OutboxWriterInterface` (продюсеры передают `type` + объект payload; payload'ы кодируются через `OutboxPayloadMapper` до единого raw-INSERT `type`/`payload`, без logger) и `OutboxRelayRepositoryInterface` (worker); `OutboxMessageMapper` — только строка ↔ `OutboxIntentModel` (`type` → `OutboxTypeEnum`, payload не декодирует). `OutboxRelayUseCase` вызывает только job `app:outbox:relay` (планировщик — раз в секунду): короткими транзакциями помечает pending-строки с `type` вне `OutboxTypeEnum` dead (`markUnsupportedDead`, guard `claimed_until IS NULL OR claimed_until <= now`) и исчерпанные pending-строки dead (`markExhaustedDead`, guard `claimed_until IS NULL OR claimed_until <= now`), чистит processed и dead по `app.outbox.retention_hours` / `app.outbox.dead_retention_hours` батчами `app.outbox.cleanup_batch_size`, затем claim-ит батч lease-арендой с fencing-токеном `claim_token` (`UPDATE … SET claimed_until, claim_token, attempts = attempts + 1 … FOR UPDATE SKIP LOCKED … RETURNING id, type, payload, attempts`). Доставка идёт вне DB-транзакции через `OutboxDispatcherInterface::deliver`: `Infrastructure/Outbox/OutboxDispatcher` маршрутизирует `type` по handlers (`app.outbox.handler`: `DispatchMessageOutboxHandler` → `MessageBusInterface::dispatch($event, $intent->id)`, `StoragePurgeOutboxHandler` → `FileStorageInterface::delete`); дубликат типа при сборке и неизвестный тип — `LogicException` (для relay это сбой доставки). Все `mark*` условны по `claim_token` и сбрасывают claim-поля; отметка с устаревшим токеном — no-op. `app.outbox.lease_seconds` задаёт срок аренды батча: если доставка дольше срока, строки могут быть захвачены повторно (at-least-once, обработчики идемпотентны). Неудачная попытка: `markFailed` с `availableAt = now + min(retry_max_delay_seconds, min(retry_max_delay_seconds, base × multiplier^(attempts−1)) + jitter 0..10 %)`; `attempts >= max_attempts` → `markDead` (`failed_at`, `last_error`); логи `WARNING`/`ERROR` (`Outbox intent delivery failed.` / `Outbox intent delivery exhausted.`) пишутся после commit транзакции результата. Сбой decode/неизвестный тип — обычный сбой доставки (retry → dead). Id интента уходит в `MessageBusInterface::dispatch` как idempotency key (`AMQP message_id`/`TransportMessageIdStamp`); доставка at-least-once, обработчики идемпотентны. Частичные индексы `IDX_OUTBOX_PENDING` (`WHERE processed_at IS NULL AND failed_at IS NULL`), `IDX_OUTBOX_PROCESSED`, `IDX_OUTBOX_FAILED`. Схема создаётся единой начальной миграцией `Version20261227090000`; payload-контракты: `accountId` (uuid) в `task.created`/recalc/`user.updated`, uuid|null в `user.registered`, только `fileId` в `file.detached`, только `storageKey` в `storage.purge`. Параметры — `app.outbox.retry_base_delay_seconds`, `retry_multiplier`, `retry_max_delay_seconds`, `dead_retention_hours`. Запись в канал `command` — через `SafeLoggerAdapter` (`app.logger.command`): сбой обработчика логов не меняет семантику батча.

**Межагрегатные связи.** Owned-дети агрегата (`task_users`) пишет `save` через ORM. Связи с другими корнями — отдельные адаптеры `Link/` и порты `*LinkInterface`: `AssetImageLinkInterface` (`asset_file`, внутри — owned-коллекция `assetFiles` ORM с позициями; реализует `FileLinkInterface`), `AssetTaskLinkInterface` (`asset_task`), `TaskGroupTaskLinkInterface` (`task_group_task`) — `replace` задаёт полный набор (у `FileLinkInterface` `replaceFiles`/`deleteByEntityIds` возвращают отвязанные file ids для `FileDetachedEvent`), `attach`/`detach` — идемпотентные операции над одной связью. Link-адаптер, как и репозиторий, не флашит: raw-запись выполняется сразу в текущей транзакции и требует, чтобы строка корня уже была в БД. После raw-записи адаптер забывает затронутый корень через `DoctrineIdentityMap`: иначе следующий read в том же юните работы вернёт из identity map устаревшую коллекцию. Не смешивать raw-запись связи и `save` того же агрегата в одном юните работы.

**Soft delete.** Сущности, которым нужна логическая пометка удаления, реализуют `SoftDeletableInterface` и используют `SoftDeletableTrait` (`deleted_at`, `markDeleted`); fetcher'ы скрывают удалённые через `SoftDeleteQueryTrait` в `baseQuery()`. Maintenance-методы (выборка удалённых, физическое удаление) строят запрос без фильтра. Мягко удаляются `accounts`, `users`, `tasks`, `task_groups`, `assets`, `files`; технические строки (`refresh_tokens`, `account_users`, `user_notification_preferences`, `task_users`, join-таблицы, не-`Completed` `file_uploads`) чистятся сразу в use case'ах удаления. `DoctrineAccountRepository::softDelete()` и `DoctrineAssetRepository::deleteByIds()` выполняют raw immediate `UPDATE` (лок корня первым в порядке типов строк), а не ORM-persist, который ушёл бы в flush в конце `run()` после удаления связей. Физическая чистка soft-deleted — `UseCase/Retention/Action/DeletedCleanupUseCase` через `DoctrineRetentionRepository` (DBAL raw SQL, keyset-батчи, дерево данных удалённого аккаунта; после удаления связей/upload-кандидатов удаляет файлы без ссылок с `storage.purge`, файлы-аватары сохраняет), команда `app:data:cleanup-deleted`, retention — `app.retention.deleted_days` / `DELETED_RETENTION_DAYS`, `app.retention.batch_size`.

**Ссылки на файл.** `FileRepositoryInterface::isReferenced(string $fileId)` — композиция `Reference/FileReferenceProviderInterface`: `AssetFileReferenceProvider` (`asset_file`) и `UserAvatarReferenceProvider` (`users.avatar_file_id`), тег `app.file_reference_provider`. `FileEntityFetcher` скрывает soft-deleted файлы; `findById`/`FileLockInterface` ищут файл по id (для подписанного скачивания, отвязки аватара, `FileDeleteUnreferencedUseCase`), а проверки владения/активности добавляемых файлов идут в use case в PREPARE через `FileAssignmentService::prepare`/`assertAttachable` по активным файлам (`FileRepositoryInterface::listByIds`/`findById`). `files` не хранит `account_id`/`status`: привязка к ассету/аватару — только запись в link-таблице/колонке, один файл MAY иметь несколько ссылок. Write-UseCase не удаляет файлы: при отвязке пишет `FileDetachedEvent(fileId)` в outbox; `FileDeleteUnreferencedUseCase` (handler `FileDetachedMessageHandler`) после commit'а лочит файл, проверяет `isReferenced()` и при отсутствии ссылок мягко удаляет строку; `storage.purge` и физическое удаление выполняет retention. Очистка upload-кандидатов (`Completed` старше TTL) читает активные файлы через `FileRepositoryInterface::listByIds()` и hard-delete-ит их (`deleted_at IS NULL`) только без ссылок, без `FOR UPDATE`; soft-deleted кандидат остаётся retention-очистке. Новый агрегат со ссылкой на `files` добавляет провайдер и индекс на колонку.

**Гидратация:** read-связи загружаются только батчами по id через слой `Relations`, не fetch-join'ом.
Fetcher отдаёт корень (root-only); `DoctrineRelations` — per-read сборщик типизированных корзин:
`users` (`id → UserEntity`), `assetFiles` (`assetId → list<AssetFileEntity>`), `assetTasks`
(`assetId → list<TaskEntity>`, скоуп `accountId`), `taskUsers` (`taskId → list<TaskUserRow>`,
скоуп `accountId`/`''`; плоская SQL-проекция `tasks LEFT JOIN task_users` по id, без гидратации
коллекции `taskUsers`: активная задача без участников → `[]`). `EntityRelationMap`/`ListRelationMap` — очереди `addIds` (дедуп по
`map`/`pending`/`requested`, без `uniquePreservingOrder`), `load()` корзины и
`DoctrineRelations::load()` (loadFull) одним batch-запросом добирают только ещё не запрошенные id,
кэшируют промахи; состояние живёт только в экземпляре одной read-операции
(`DoctrineRelationsFactory::create()` в `*RelationsLoader::prepare*`, не синглтон, без static-состояния).
`AssetRelationsLoader`/`TaskRelationsLoader` описывают набор связей под модель (`prepareView`,
`prepareDetail`, `prepareUsers`; detail вызывает `prepareView` и добавляет связи); репозиторий делает
`prepare* → load() → mapper`. Маппер получает `DoctrineRelations` и в read-методах не читает ассоциации
Entity (`getTasks()`/`getTaskUsers()`/`getOwner()`); промах в корзине (удалённый/отсутствующий владелец,
удалённая задача) обрабатывает маппер — tombstone владельца через `UserLightModelMapper::deleted()`,
удалённые задачи/участники пропускаются. Предикаты, scope и count остаются в SQL (`EXISTS`, scope-join,
`COUNT`, join'ы Account-репозитория). Write-путь — явное исключение:
`TaskEntityFetcher::findForWriteById` грузит owned-коллекцию `taskUsers` для `TaskMapper::toEntity`/
`syncTaskUsers` (там `DoctrineCollectionAssertUtils` уместен). `toModel` для light-пути не трогает
коллекции. Inverse-связи, не нужные модели, не грузим.

| Модель | Fetcher | Что загружено |
|--------|---------|----------------|
| Asset | `AssetEntityFetcher` | корень (`ownerId` scalar); view / detail: `assetTasks`, `assetFiles`, `users` батчем через `DoctrineRelations` (`listTasksByAssetIds` для `asset_task`) |
| Task | `TaskEntityFetcher` | корень (`parentId` scalar); view: `taskUsers` батчем через `DoctrineRelations`; write (`findForWriteById`): owned-коллекция `taskUsers` |
| User | `UserEntityFetcher` | корень (`avatarFileId` scalar); `listByIds` для Relations |
| File | `FileEntityFetcher` | корень (`ownerId` scalar) |
| NotificationPreference | `NotificationPreferenceEntityFetcher` | корень (`userId` scalar) |
| TaskGroup | `TaskGroupEntityFetcher` | корень (`ownerId` scalar) |

Application Model (criteria, pagination) читается в Infrastructure только в search/query path (`*CriteriaApplier`, search repository).

#### Целостность ссылок без FK

В схеме **нет внешних ключей и `ON DELETE CASCADE/SET NULL`**; в маппинге нет
`onDelete`, `cascade remove`, `orphanRemoval` (допустим только `cascade persist`
для вставки owned-детей). Doctrine-ассоциации и `EntityReferenceAdapter::getReference()`
остаются для DQL-join'ов и гидратации; `NoForeignKeySchemaSubscriber`
(`postGenerateSchema`) вырезает FK из схемы, которую генерируют `SchemaTool`,
`migrations:diff` и `doctrine:schema:validate`. Схема создаётся единой начальной
миграцией `Version20261227090000`.

Целостность обеспечивает Application явными операциями в транзакции:

| Связь | Кто и как чистит |
|-------|------------------|
| `tasks.parent_id` | `TaskLifecycleService::delete()` → `TaskRepositoryInterface::clearChildrenParentId()` (обнуление) |
| `task_users` | `TaskMapper::syncTaskUsers()` — снятые участники `EntityManager::remove()`; `TaskLifecycleService::delete()` → `TaskRepositoryInterface::deleteUsersByTaskId()` |
| `task_group_task` | `TaskGroupLifecycleService::delete()` → `TaskGroupTaskLinkInterface::detachByGroupId()`; `TaskLifecycleService::delete()` — `detach` с пересчётом |
| `asset_task` | `AssetLifecycleService::deleteBatch()` → `AssetTaskLinkInterface::detachByAssetIds()`; `TaskLifecycleService::delete()` → `detachByTaskId()` |
| `asset_file` | `AssetLifecycleService::deleteBatch()` / `DoctrineAssetImageLink::replace()` — явные удаление/добавление строк |
| `users.avatar_file_id` | `UserDeleteUseCase::execute()` (soft delete) → `UserAvatarLinkInterface::clearByFileIds()` |
| `*.owner_id`, `user_id` | бизнес-сущности удалённого пользователя в общих аккаунтах сохраняются; технические строки чистятся `UserDeleteUseCase`/`AccountLifecycleService`, остатки — `app:orphans:cleanup` и retention |

Гонка создания ссылки с удалением родителя может оставить временную сироту —
её до ближайшего запуска чинит `app:orphans:cleanup`
(`Application/UseCase/Integrity/Action/OrphanCleanupUseCase`): job только находит
отсутствующих владельцев через read-only `DoctrineOrphanCleanupRepository`
и вызывает доменные use case'ы. Очистка link-строк, обнуление
`tasks.parent_id`/`users.avatar_file_id` и outbox-эффекты (`file.detached`,
пересчёт групп, `storage.purge`) живут в портах и cleanup-use case'ах самих
сущностей (`AssetCleanupOrphansUseCase`, `TaskCleanupOrphansUseCase`,
`TaskGroupCleanupOrphansUseCase`, `UserCleanupOrphansUseCase`); отсутствующие
пользователи/аккаунты чистят технические строки (`task_users`, upload-сессии,
prefs, `account_users`) и outbox-эффекты, не считая бизнес-сущности с `ownerId`
удалённого пользователя сиротами. Новые локи ради ссылок не добавляются.

Side effects (object storage, cache, events) **никогда** не делегировать БД-cascade — только Application.
Эталон: `AssetLifecycleService::deleteBatch` (БД + интент `storage.purge` в outbox), доставка storage — после commit через `OutboxRelayUseCase`.

Оркестрация delete — `api/src/Application/AGENTS.md` → Delete orchestration.

### Cache

Реализация `CacheInterface` (Application Port). Не знает о Task/User/Asset — только ключ, TTL и callback. Используется кэшем сводки групп (`TaskGroupSummaryCache`, ключ `task_group.summaries.{accountId}`).

| Класс | Роль |
|-------|------|
| `RedisCacheService` | Адаптер Symfony Cache / Redis |

### Mutex

Адаптеры Application-портов мьютексов на `symfony/lock`. Мьютекс — программная межпроцессная блокировка (`acquire(blocking: false)`, TTL, `refresh()`, `release()`), не строковый лок БД `*LockInterface`: транзакцию не открывает и инварианты БД не защищает. Один named resource `task_group_recalc`: Redis в dev/prod, `in-memory` в тестах (`config/packages/lock.yaml`).

Ресурс и TTL — деталь реализации: Application знает только «канал пересчёта» (задача или набор групп), но не формат ключа.

| Класс | Роль |
|-------|------|
| `TaskGroupMutex` | `TaskGroupMutexInterface`: ресурс `task_group_recalc.task.{taskId}` / `task_group_recalc.groups.{sha256(sorted ids)}`, TTL 120 с, `acquire(blocking: false)` |
| `SymfonyMutexHandle` | `MutexHandleInterface`: `refresh()` для длинной работы и `release()` в `finally` |

### Messaging

Асинхронная реакция на Application Event через Symfony Messenger. Это не use case: `*MessageHandler` вызывает Application `*UseCase` или `*Service` (и при необходимости берёт мьютекс).

Внутри `Messaging/` группировка по сущности, затем роль:

```
Messaging/
├── MessengerMessageBus.php       # MessageBusInterface (Port) на Symfony Messenger
├── Task/Handler/TaskCreatedMessageHandler.php
├── TaskGroup/Handler/
│   ├── RecalculateTaskGroupsByTaskMessageHandler.php
│   └── RecalculateTaskGroupsByGroupIdsMessageHandler.php
└── User/Handler/
    ├── UserRegisteredMessageHandler.php
    └── UserUpdatedMessageHandler.php
```

| Класс | Роль |
|-------|------|
| `MessengerMessageBus` | Реализация Application-порта `MessageBusInterface`: единственная точка, где Application достаёт Symfony Messenger; `dispatch` вызывает только `DispatchMessageOutboxHandler` |
| `TaskCreatedMessageHandler` | Логирует `TaskCreatedEvent` |
| `RecalculateTaskGroupsByTaskMessageHandler` | Пересчёт групп задачи: мьютекс канала «по задаче», `release()` в `finally` |
| `RecalculateTaskGroupsByGroupIdsMessageHandler` | Пересчёт указанных групп: мьютекс канала «по набору групп», `release()` в `finally` |
| `UserRegisteredMessageHandler` | `NotificationService::notify` (`UserRegistered`) |
| `UserUpdatedMessageHandler` | `NotificationService::notify` (`UserUpdated`) |

### Scheduler

Периодические задачи через Symfony Scheduler. Расписание — `Infrastructure/Scheduler/AppScheduleProvider.php`; запуск — worker `messenger:consume async scheduler_default` (сервис `messenger-worker`, profile `workers`). Периодичность — parameter `app.scheduler.*` / env `SCHEDULER_*_CRON`; задачи вызывают console commands через `RunCommandMessage`.

Сейчас задания: `app.scheduler.file_upload_cleanup_cron` → `app:files:cleanup-uploads`, `app.scheduler.refresh_token_cleanup_cron` → `app:auth:cleanup-refresh-tokens`, `app.scheduler.deleted_cleanup_cron` → `app:data:cleanup-deleted`, `app.scheduler.orphan_cleanup_cron` → `app:orphans:cleanup` и `app:outbox:relay` каждую секунду. Retention удалённых: `DELETED_RETENTION_DAYS` / `app.retention.deleted_days`.

### Security

Адаптеры аутентификации: JWT, хеширование паролей, мост Symfony Security ↔ `UserModel`.

| Класс | Роль |
|-------|------|
| `LexikTokenProvider` | Выдаёт JWT (`TokenProviderInterface`): claims `username`, `email`, nullable `accountId`, `roles` (`ROLE_USER` / `ROLE_ACCOUNT`) |
| `SymfonyPasswordHasher` | Хеш / проверка пароля (`PasswordHasherInterface`) |
| `DoctrineUserProvider` | `PayloadAwareUserProviderInterface`: грузит пользователя через `UserRepositoryInterface`; для не-null `accountId` проверяет активный аккаунт, участие и `lastAccountId`, иначе `BadCredentials`; для `null` возвращает accountless `SecurityUser` |
| `SecurityUser` | `UserInterface` + `AccountAwareUserInterface` из `id` / `email` / nullable `accountId` / `passwordHash`; роли `ROLE_USER` и `ROLE_ACCOUNT` при аккаунте |
| `JwtAuthenticationFailureSubscriber` | 401 от JWT (нет/истёк/невалидный токен) в конверте приложения (`INVALID_CREDENTIALS`) |

### Storage

| Класс | Роль |
|-------|------|
| `LocalFileStorageAdapter` | Локальная ФС (`FileStorageInterface`: write / read / delete / exists / stat / move по `storageKey`) |

### Routing

| Класс | Роль |
|-------|------|
| `LocalFileDownloadUrlProvider` | Абсолютный URL локального скачивания (`FileDownloadUrlProviderInterface`, маршрут `files_download`) |
| `FileDownloadSignature` | HMAC-подпись локального download-URL (`FileDownloadSignatureVerifierInterface`) |
| `LocalFileUploadTicketProvider` | Локальный upload-тикет (`FileUploadTicketProviderInterface`): подписанный URL на `PUT /api/files/uploads/{id}` |
| `FileUploadSignature` | HMAC-подпись локального upload-URL (`FileUploadSignatureVerifierInterface`) |

### Notification

Внешние каналы и рендер шаблонов. Решение «кому и что слать» остаётся в Application `NotificationService`.

```
Notification/
├── Adapter/     # MailerInterface, SmsSenderInterface
└── Template/    # Twig NotificationTemplateRendererInterface
```

| Класс | Роль |
|-------|------|
| `SymfonyMailerAdapter` | Письмо через Symfony Mailer |
| `LoggingSmsSenderAdapter` | Заглушка SMS: пишет в лог |
| `TwigNotificationTemplateRenderer` | `notification/{type}.{channel}.twig` → `RenderedNotificationModel` |
| `TwigEnvironmentFactory` | Twig environment для шаблонов уведомлений |

---

## Чеклист

1. Первый уровень — технический слой, не `Task/` / `User/` / `Asset/`
2. Persistence: технология (`Doctrine/`), затем роль (`Entity/` / `Mapper/` / `Repository/` / `Query/` / `Relations/`)
3. Messaging: адаптер порта — в корне слоя (`MessengerMessageBus`); обработчики — сущность (`Task/`), затем роль (`Handler/`)
4. Репозиторий реализует интерфейс из Application `Port/`; наружу — Application Model / скаляр по роли метода, **не** Entity
5. Mapper не уходит за пределы Persistence; направление — `*Model` ↔ Entity (`toModel` / `toEntity`); исключение — `Outbox/OutboxPayloadMapper` (сериализация payload'ов outbox, см. абзац «Outbox»)
6. `*MessageHandler` — не use case; побочный эффект через Application `*UseCase` или `*Service`
7. Именование классов — `api/AGENTS.md`
8. В DQL / QueryBuilder — `*Entity::FIELD_*`, не сырые имена свойств
9. В SQL / DBAL — `*Entity::TABLE` / `COLUMN_*` / `JOIN_*`, не литералы имён таблиц и колонок
10. FK и каскадных удалений БД нет; ORM `cascade remove` / `orphanRemoval` запрещены — ссылки и owned-строки чистятся явно, временные сироты чинит `app:orphans:cleanup`
11. Outbox: `OutboxTypeEnum` (`Application/Enum/Outbox`) + payload'ы-события с `fromArray`/`toArray`; проверка `type` ↔ класс payload'а и JSON — в `Outbox/OutboxPayloadMapper`; запись — `DoctrineOutboxRepository` (`OutboxWriterInterface`, payload кодируется `OutboxPayloadMapper` до raw-INSERT), доставка — через `OutboxDispatcher` и handlers с тегом `app.outbox.handler`; внешний эффект добавляется handler'ом и веткой mapper'а, ядро Application не трогается
