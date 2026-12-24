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
├── EntityReferenceAdapter.php       # getReference для FK без загрузки агрегата
├── Entity/                          # модели таблиц
├── Mapper/                          # Application *Model ↔ Entity
├── Repository/                      # реализации Application *RepositoryInterface
├── Link/                            # межагрегатные M2M-связи (upsert/delete)
├── Utils/                           # статические хелперы под Doctrine
└── Query/
    ├── Common/                      # DoctrineFilterApplier, DoctrinePaginationApplier
    └── {Entity}/                    # fetcher, criteria applier, *DoctrineMap
```

| Папка | Что лежит | Примеры |
|-------|-----------|---------|
| корень `Doctrine/` | транзакции, ретрай и ссылки на Entity | `DoctrineTransactionManager`, `ResettableEntityManager`, `EntityReferenceAdapter` |
| `Entity/` | Doctrine-сущности таблиц | `TaskEntity`, `TaskUserEntity`, `UserEntity`, `AssetEntity`, `AssetFileEntity`, `FileEntity`, `TaskGroupEntity`, `UserNotificationPreferencesEntity` |
| `Mapper/` | `*Model` ↔ Entity (`toModel` / `toEntity`, для read-связей — `toViewModel` / `toDetailModel`) | `TaskMapper`, `UserMapper`, `AssetMapper`, `FileMapper`, `TaskGroupMapper`, `NotificationPreferenceMapper` |
| `Repository/` | Application Port (`*RepositoryInterface`, `*LockInterface`) | `DoctrineUserRepository`, `DoctrineAssetRepository`, `DoctrineFileRepository`, `DoctrineTaskRepository`, `DoctrineTaskGroupRepository`, `DoctrineNotificationPreferenceRepository` |
| `Link/` | Application Port (`*TaskLinkInterface`): межагрегатные M2M-связи | `DoctrineAssetTaskLink`, `DoctrineTaskGroupTaskLink` |
| `Utils/` | статические Doctrine-хелперы | `DoctrineUuidUtils`, `DoctrineLockUtils`, `DoctrineRetryUtils`, `DoctrineAssociationAssertUtils`, `DoctrineCollectionAssertUtils` |
| `Query/Common/` | общий operator→DQL, pagination/sort | `DoctrineFilterApplier`, `DoctrinePaginationApplier` |
| `Query/{Entity}/` | fetcher + field→DQL map + criteria applier | `UserEntityFetcher`, `UserListCriteriaApplier`, `UserFilterFieldDoctrineMap`, `AssetEntityFetcher`, `TaskEntityFetcher`, `FileEntityFetcher`, `TaskGroupEntityFetcher`, `NotificationPreferenceEntityFetcher` |

Application `*FilterFieldEnum` — whitelist API filter-полей (value, type). `*SortFieldEnum` — whitelist sort-полей.
**DQL path** — только в Infrastructure `*FilterFieldDoctrineMap` / `*SortFieldDoctrineMap`.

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

Репозиторий снаружи отдаёт Application `*Model` / `*ViewModel` / скаляр, внутри работает с Entity. Mapper — единственное место, где Model встречается с Doctrine Entity. Связи на запись — через `EntityReferenceAdapter::getReference`, без lazy-load.

**Локи и гонки.** Все блокировки строк — пессимистичные; оптимистичных (version-колонок) в модели нет. Лок берётся только когда без него ломается бизнес-результат (конкурентная запись может нарушить инвариант, потерять данные, дать неверный ответ) или бизнес явно требует, чтобы гонка (в том числе отзыв прав) ни при каких условиях не пропустила операцию; по возможности локов избегаем — идемпотентные мутации, порядок которых не важен, выполняются без блокировки, а гонка на отзыве прав после проверки по умолчанию допустима (проверки — в PREPARE без локов, целостность ссылок обеспечивают FK). Порты строковых локов — отдельные `*LockInterface` на агрегат (`UserLockInterface`, `TaskLockInterface`, `TaskGroupLockInterface`, `AssetLockInterface`, `FileLockInterface`, `FileUploadLockInterface`); их реализует тот же Doctrine-репозиторий, а `*RepositoryInterface` методов локов не содержит. Зависеть от `*LockInterface` может только `UseCase` (`ArchitectureTest::testOnlyUseCasesDependOnRowLocks`), `Service` получает уже залоченные модели/факты. Режим лока виден в имени метода порта: `lockForUpdateByIds()` — эксклюзивный `FOR UPDATE`, `lockForKeyShareByIds()` — слабый `FOR KEY SHARE`. Оба требуют активной транзакции: `DoctrineLockUtils::assertTransactionActive()` бросает `LogicException` вне `run()`. Строки, которые use case проверяет и меняет в одной транзакции под локом, читаются `SELECT … FOR UPDATE` в детерминированном порядке (по id — иначе deadlock). Конкурентное удаление обязано перепроверять предикат в той же инструкции (`DELETE … WHERE status = …`, `FOR UPDATE SKIP LOCKED`), иначе после ожидания лока оно удалит уже изменённую строку. Файл удаляется, только если на него не осталось ссылок (`asset_file`, `users.avatar_file_id`). Ссылки на чужие строки (FK) лочатся `FOR KEY SHARE` (`DoctrineLockUtils`): блокирует удаление и смену PK, но не обычные UPDATE. Состав `task_users` (участники задачи) защищён локом строки `tasks` `FOR UPDATE`: и проверка доступа, и изменение участников (`TaskChangeStatusUseCase`, `TaskUnassignUserUseCase`) держат лок корня задачи, иначе между проверкой и записью можно не увидеть удаление/добавление участника. Read-only ссылка на задачи (`lockForKeyShareByIds` + `lockUsersForKeyShareByTaskIds`) берёт `FOR KEY SHARE` на `tasks` и явно на строки `task_users`: блокирует удаление, конфликтует с `FOR UPDATE` писателей (они ждут commit), но не мешает обычным UPDATE не-ключевых полей. Привязка файлов к агрегату локи файлов не берёт: существование и владение проверяются до транзакции, а целостность ссылки обеспечивает FK. Единый порядок захвата локов, когда они берутся, — `users → tasks → task_groups → assets → files`, внутри типа — по `id`. Порядок снижает вероятность дедлоков, но не исключает их (неявные блокировки FK/уникальности, вставки, конфликты при `flush`); retryable-конфликты БД покрывает повтор транзакции (§ «Транзакция и flush»).

**Транзакция и flush.** Репозиторий не владеет ни транзакцией, ни flush: `save`/`delete` только `persist`/`remove`. Единственный flush — в `TransactionManagerInterface::run` перед `commit`: один flush на юнит работы, даже если в нём несколько `save`. Вне `run` запись не сохраняется, поэтому любой write-путь (use case, job, тест) открывает транзакцию. `save` возвращает модель из уже загруженной/созданной сущности, без повторного `findById`.

**Ретраи транзакции.** `DoctrineTransactionManager::run()` для внешнего вызова повторяет юнит работы целиком при retryable-ошибке БД: классификация — `DoctrineRetryUtils::classify()` → `DoctrineRetryKindEnum` (`Conflict` — `DeadlockException` `40P01`/`40001`, `OptimisticLockException` с сущностью (version/lock conflict), `OptimisticLockException('Commit failed', previous)` с retryable-`previous`; `LockWaitTimeout` — `LockWaitTimeoutException` `55P03`). Constraint violations, `ConnectionLost` и прочие ошибки не повторяются. Лимит попыток: `Conflict` — `app.db.retry_max_attempts` (5 всего), `LockWaitTimeout` — `min(app.db.retry_max_attempts, app.db.retry_lock_wait_max_attempts)` (2), т.к. транзакция уже простояла полный `lock_timeout`. Задержка перед повтором — `min(app.db.retry_max_delay_ms, app.db.retry_base_delay_ms * app.db.retry_multiplier^(attempt-1))` (50/2/500), пауза `JitterUtils::pause()` (случайные `0..delay`). Каждый повтор (`WARNING`), исчерпание и сбой отката (`ERROR`) пишутся в канал `db` через `app.logger.db` (`SafeLoggerAdapter` → `monolog.logger.db`; профиль в `monolog.yaml`, prod — always-on JSON `*.db.log`) с полями `event` (`retry`/`exhausted`/`rollback_failed`), `kind`, `attempt`, `max_attempts`, `delay_ms`, `operation` (класс use case из `ReflectionFunction`), `exception_class`, `sqlstate`, `exception`. После последней попытки исходное исключение пробрасывается без изменения контракта. Вложенный `run()` присоединяется к родителю и не повторяется отдельно.

**Восстановление EntityManager.** `DoctrineTransactionManager` инжектит `ResettableEntityManager` (декоратор `EntityManagerInterface`, алиас `EntityManagerInterface` → он; внутри завернут `@doctrine.orm.entity_manager`). ORM закрывает `EntityManager` при ошибке `flush`; после любого сбоя транзакции менеджер вызывает `clear()` для открытого EM или `reset()` для закрытого — декоратор создаёт новый `EntityManager` на том же `Connection`, `Configuration` и `EventManager`. Перед восстановлением выполняется безопасный откат: `rollBack()` только если `isTransactionActive()`, ошибка отката логируется и не маскирует исходное исключение (`commit()`-ошибки ORM заворачивает в `OptimisticLockException`, DBAL уже без активной транзакции). Новый EM не проходит `ManagerConfigurator` DoctrineBundle; ORM-фильтры в проекте не настроены — при их появлении `reset()` должен их применять.

**Outbox.** `outbox_messages` — durable-журнал post-commit эффектов (`dispatch_message`, `storage_purge`). `DoctrineOutboxRepository::add*` пишет `persist`-ом в транзакции агрегата (тот же единственный flush); `Application\UseCase\Outbox\Action\OutboxRelayUseCase` вызывает только job `app:outbox:relay` (планировщик — раз в секунду). Relay разделяет claim и доставку: короткая транзакция захватывает батч lease-арендой (`UPDATE … SET claimed_until, attempts = attempts + 1 … FOR UPDATE SKIP LOCKED … RETURNING`), доставка через порты идёт вне DB-транзакции, результат пишется отдельной короткой транзакцией (`markProcessed`/`markFailed` условны по `claimed_until` — потерянный lease не перезаписывает чужой claim). Истёкший lease переподхватывается следующим проходом. Между батчами — случайный jitter через `JitterUtils` (`app.batch_jitter_ms`). Обработанные строки старше `app.outbox.retention_hours` удаляются батчами (`app.outbox.cleanup_batch_size`), частичные индексы — `IDX_OUTBOX_PENDING`/`IDX_OUTBOX_PROCESSED`. Payload — JSON, кодирует/декодирует `OutboxMessageMapper` (whitelist классов событий). Id интента уходит в `MessageBusInterface::dispatch($message, $idempotencyKey)` → `MessengerMessageBus` вешает `AmqpStamp` с `message_id` и `TransportMessageIdStamp`. Доставка at-least-once: `delete` storage идемпотентен, повтор события возможен; дедупликация — на консьюмере по ключу. `claimBatch` возвращает `attempts` после инкремента в `OutboxIntentModel`; сбои декодирования payload (в `claimBatch`) и сбои доставки (`OutboxRelayUseCase`) логируются в канал `command`: `WARNING` до лимита попыток, `ERROR` при `attempts >= max_attempts`. Запись в канал `command` идёт через `SafeLoggerAdapter` (`app.logger.command`, `Infrastructure/Logging/`): сбой обработчика логов не прерывает `markFailed`/`reportOutcome` и не меняет семантику батча.

**Межагрегатные связи.** Owned-дети агрегата (`task_users`) пишет `save` через ORM. Связи с другими корнями — отдельные адаптеры `Link/` и порты `*LinkInterface`: `AssetImageLinkInterface` (`asset_file`, внутри — owned-коллекция `assetFiles` ORM с позициями), `AssetTaskLinkInterface` (`asset_task`), `TaskGroupTaskLinkInterface` (`task_group_task`) — `replace` задаёт полный набор, `attach`/`detach` — идемпотентные операции над одной связью. Link-адаптер, как и репозиторий, не флашит: raw-запись выполняется сразу в текущей транзакции и требует, чтобы строка корня уже была в БД. После raw-записи адаптер забывает затронутый корень через `DoctrineIdentityMap`: иначе следующий read в том же юните работы вернёт из identity map устаревшую коллекцию. Не смешивать raw-запись связи и `save` того же агрегата в одном юните работы.

**Soft delete.** Сущности, которым нужна логическая пометка удаления, реализуют `SoftDeletableInterface` и используют `SoftDeletableTrait` (`deleted_at`, `markDeleted`); fetcher'ы скрывают удалённые через `SoftDeleteQueryTrait` в `baseQuery()`. Maintenance-методы (выборка удалённых, физическое удаление) строят запрос без фильтра. Сейчас так удаляется `users`: HTTP-запрос помечает пользователя и удаляет refresh-токены, фоновый use case `UserDeletionCleanupUseCase` батчами вызывает доменные use case'ы очистки и затем физически удаляет строку.

**Ссылки на файл.** `FileRepositoryInterface::isReferenced(string $fileId)` — композиция `Reference/FileReferenceProviderInterface`: `AssetFileReferenceProvider` (`asset_file`) и `UserAvatarReferenceProvider` (`users.avatar_file_id`), тег `app.file_reference_provider`. Write-UseCase не удаляет файлы: при отвязке пишет `FileDetachedEvent` в outbox; `FileDeleteUnreferencedUseCase` (handler `FileDetachedMessageHandler`) после commit'а лочит `files`, проверяет `isReferenced()` без исключений и при отсутствии ссылок удаляет строку + пишет `storage_purge`. Новый агрегат со ссылкой на `files` добавляет провайдер и индекс на колонку.

**Гидратация:** fetcher загружает ровно те связи, которые читает mapper. `toModel` для light-пути не трогает коллекции. Неинициализированная коллекция на view/detail → `LogicException` (`DoctrineCollectionAssertUtils`). Пустая коллекция ок. Inverse-связи, не нужные модели, не грузим.

| Модель | Fetcher | Что загружено |
|--------|---------|----------------|
| Asset | `AssetEntityFetcher` | light: корень (`ownerId` scalar); view / detail: `tasks`, `assetFiles` |
| Task | `TaskEntityFetcher` | light: корень (`parentId` scalar); view: `taskUsers` (`userId` scalar) |
| User | `UserEntityFetcher` | корень (`avatarFileId` scalar) |
| File | `FileEntityFetcher` | корень (`ownerId` scalar) |
| NotificationPreference | `NotificationPreferenceEntityFetcher` | корень (`userId` scalar) |
| TaskGroup | `TaskGroupEntityFetcher` | корень (`ownerId` scalar) |

Application Model (criteria, pagination) читается в Infrastructure только в search/query path (`*CriteriaApplier`, search repository).

#### Каскадные удаления

Удаление видно в коде: БД не удаляет данные неявно, если из этого следует
вычисляемое состояние другого агрегата.

Каскад в БД (`ON DELETE CASCADE` / `SET NULL`) допустим, если удаление связи
**не меняет вычисляемое состояние** другого агрегата (статус, счётчик, прогресс,
кеш) и Application **не обязан реагировать** на её удаление. Тогда связь —
чистая link-строка или nullable-ссылка, и каскад остаётся в схеме.

| FK | Правило | Почему |
|----|---------|--------|
| `task_group_task.task_group_id` | `CASCADE` | удаляется сама группа, её статус никому не нужен; каскад покрывает bulk-удаление групп (DQL) в обход ORM |
| `asset_task.asset_id` | `CASCADE` | удаляется сам ассет, его прогресс не важен |
| `tasks.parent_id` | `SET NULL` | статус задачи из иерархии не вычисляется, кеша нет — подзадача остаётся корневой |
| `users.avatar_file_id` | `SET NULL` | аватар — не вычисляемое поле; удаление файла не ломает удаление пользователя |
| `task_group_task.task_id` | **NO ACTION** | удаление связи меняет статус группы → Application отвязывает явно и запрашивает пересчёт |
| `asset_task.task_id` | **NO ACTION** | удаление связи меняет прогресс ассета → то же |
| `*.owner_id` | **NO ACTION** | удаление агрегата — решение use case (`UserDeleteUseCase` и др.) |

Удаление и побочные эффекты **между агрегатами** — ответственность Application (`*UseCase` и `*Service`), не FK и не молчаливый ORM cascade. Infrastructure отражает уже принятое решение и чистит **внутренности** одного агрегата.

| Механизм | Где | Когда допустим |
|----------|-----|----------------|
| `onDelete: 'CASCADE'` на `JoinColumn` | FK в БД | только по таблице выше: link-строка без своих атрибутов, удаление которой ничего не вычисляет |
| `onDelete: 'SET NULL'` | опциональный FK | только для nullable-ссылок, чьё значение не вычисляется из других данных: `Task.parent`, `User.avatarFile` |
| `cascade: ['remove']` / `orphanRemoval: true` | Doctrine ORM | **Только** коллекции того же aggregate root: `Task` → `TaskUser`, `Asset` → `AssetFile`. |

```php
// ❌ каскад по связи, удаление которой меняет вычисляемое состояние
// Application не увидит, что связь исчезла, и не пересчитает статус группы
#[ORM\InverseJoinColumn(name: self::JOIN_COLUMN_TASK_ID, referencedColumnName: TaskEntity::COLUMN_ID, onDelete: 'CASCADE')]

// ✅ FK без cascade; TaskDeleteUseCase явно отвязывает задачу от групп и ассетов
#[ORM\InverseJoinColumn(name: self::JOIN_COLUMN_TASK_ID, referencedColumnName: TaskEntity::COLUMN_ID)]
```

```php
// ✅ внутри агрегата — owned-строки чистятся явно через link-порт и репозиторий
// (asset_file удаляется до assets, asset_task — FK cascade)
```

Side effects (object storage, cache, events) **никогда** не делегировать БД-cascade — только Application.
Эталон: `AssetLifecycleService::deleteBatch` (БД + интент `storage_purge` в outbox), доставка storage — после commit через `OutboxRelayUseCase`.

Межагрегатные связи Application отвязывает **явно, до `delete()`**: `TaskDeleteUseCase`
снимает связь с группами и ассетами и удаляет задачу в одной транзакции — иначе
FK violation вместо тихой потери связи.

Оркестрация delete — `api/src/Application/AGENTS.md` → Delete orchestration.

### Cache

Реализация `CacheInterface` (Application Port). Не знает о Task/User/Asset — только ключ, TTL и callback. Потребителей в Application сейчас нет: роль `*Cache` пуста, порт и адаптер оставлены как готовая инфраструктура.

| Класс | Роль |
|-------|------|
| `RedisCacheService` | Адаптер Symfony Cache / Redis |

### Mutex

Адаптеры Application-портов мьютексов на `symfony/lock`. Один named resource `task_group_recalc`: Redis в dev/prod, `in-memory` в тестах (`config/packages/lock.yaml`).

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
| `MessengerMessageBus` | Реализация Application-порта `MessageBusInterface`: единственная точка, где Application достаёт Symfony Messenger |
| `TaskCreatedMessageHandler` | Логирует `TaskCreatedEvent` |
| `RecalculateTaskGroupsByTaskMessageHandler` | Пересчёт групп задачи: мьютекс канала «по задаче», `release()` в `finally` |
| `RecalculateTaskGroupsByGroupIdsMessageHandler` | Пересчёт указанных групп: мьютекс канала «по набору групп», `release()` в `finally` |
| `UserRegisteredMessageHandler` | `NotificationService::notify` (`UserRegistered`) |
| `UserUpdatedMessageHandler` | `NotificationService::notify` (`UserUpdated`) |

### Scheduler

Периодические задачи через Symfony Scheduler. Расписание — `Infrastructure/Scheduler/AppScheduleProvider.php`; запуск — worker `messenger:consume async scheduler_default` (сервис `messenger-worker`, profile `workers`). Периодичность — parameter `app.scheduler.*` / env `SCHEDULER_*_CRON`; задачи вызывают console commands через `RunCommandMessage`.

Сейчас задания: `app.scheduler.file_cleanup_cron` → `app:files:cleanup-tmp`, `app.scheduler.file_upload_cleanup_cron` → `app:files:cleanup-uploads`, `app.scheduler.refresh_token_cleanup_cron` → `app:auth:cleanup-refresh-tokens`, `app.scheduler.user_cleanup_cron` → `app:users:cleanup-deleted` и `app:outbox:relay` каждую секунду.

### Security

Адаптеры аутентификации: JWT, хеширование паролей, мост Symfony Security ↔ `UserModel`.

| Класс | Роль |
|-------|------|
| `LexikTokenProvider` | Выдаёт JWT (`TokenProviderInterface`) |
| `SymfonyPasswordHasher` | Хеш / проверка пароля (`PasswordHasherInterface`) |
| `DoctrineUserProvider` | `UserProviderInterface`: грузит пользователя через `UserRepositoryInterface` |
| `SecurityUser` | `UserInterface` Symfony из `id` / `email` / `passwordHash` |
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
2. Persistence: технология (`Doctrine/`), затем роль (`Entity/` / `Mapper/` / `Repository/` / `Query/`)
3. Messaging: адаптер порта — в корне слоя (`MessengerMessageBus`); обработчики — сущность (`Task/`), затем роль (`Handler/`)
4. Репозиторий реализует интерфейс из Application `Port/`; наружу — Application Model / скаляр по роли метода, **не** Entity
5. Mapper не уходит за пределы Persistence; направление — `*Model` ↔ Entity (`toModel` / `toEntity`)
6. `*MessageHandler` — не use case; побочный эффект через Application `*UseCase` или `*Service`
7. Именование классов — `api/AGENTS.md`
8. В DQL / QueryBuilder — `*Entity::FIELD_*`, не сырые имена свойств
9. В SQL / DBAL — `*Entity::TABLE` / `COLUMN_*` / `JOIN_*`, не литералы имён таблиц и колонок
10. Межагрегатный `onDelete: CASCADE` — нет (кроме M2M join-таблицы); ORM `cascade remove` / `orphanRemoval` — только внутри одного агрегата
