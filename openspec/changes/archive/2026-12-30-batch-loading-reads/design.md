# Design

## Context

См. `proposal.md` → Why. Текущее состояние read-гидратации в Infrastructure:

- `AssetEntityFetcher::viewQuery()` (`leftJoin` `tasks` + `assetFiles` + `owner`) используется `findViewById`, `findDetailById`, `listViewByTaskId`, `listViewsByIdsInOrder` (второй этап `listViewPageByOwnerId`); декартово произведение двух коллекций сворачивается `uniqueById()`, пагинация идёт двумя запросами.
- `TaskEntityFetcher::viewQuery()` (`leftJoin` `taskUsers`) используется `findViewById`, `listViewByIds`, `listViewsByIdsInOrder` (второй этап `listViewPageByUserId`), `listUsersByTaskIds`, `lockUsersForKeyShareByTaskIds`; `DoctrineTaskRepository::save` через `findViewById` получает owned-коллекцию `taskUsers` для синхронизации в `TaskMapper::toEntity`.
- `AssetMapper::toViewModel/toDetailModel` читает `getTasks()`, `getAssetFiles()`, `getOwner()`; `TaskMapper::toViewModel/extractUsers` читает `getTaskUsers()`. Незагруженная связь сейчас ловится `DoctrineCollectionAssertUtils`/`DoctrineAssociationAssertUtils` (`LogicException`).
- `asset-owner-card` (активный change) временно грузит владельца ассета to-one JOIN'ом и маппит отсутствующего/удалённого в tombstone `UserLightModelMapper::deleted()`.
- Join'ы `DoctrineAccountRepository` (`listViewsByUserId`, `findActiveMembership`) — это scope/lookup по link-таблице и скалярная проекция `role`, не гидратация ассоциаций; их не трогаем. `TaskGroupEntityFetcher`, `FileEntityFetcher`, `UserEntityFetcher`, `NotificationPreferenceEntityFetcher` уже root-only.

Архитектурные рамки: `api/src/Infrastructure/AGENTS.md` (Persistence/Doctrine, Query/{Entity}, репозиторий не владеет транзакцией, константы Entity, «Гидратация»), `api/src/Application/AGENTS.md` (Port: наружу Model; Application не меняется).

## Goals / Non-Goals

**Goals:**
- Единый механизм read-гидратации связей: корень по id + связи батчем по id; никаких fetch-join'ов ассоциаций в read-запросах.
- Batch-загрузчик в Infrastructure, готовый к многоуровневым графам (дедуп id между вызовами/уровнями), но с явными типизированными методами и без состояния между read-операциями.
- Фиксированное (не зависящее от N) число запросов на read-метод; тесты, это подтверждающие.
- Поведение API (JSON, статусы, `codeId`) не меняется.

**Non-Goals:**
- Изменения Application, Port-интерфейсов, Presentation, JSON-контракта, БД/миграций, security, async/outbox.
- Write-пути и синхронизация связей: `TaskRepositoryInterface::save(..., $users)` сохраняет загрузку owned-коллекции `taskUsers` для `TaskMapper::toEntity`.
- Предикаты/scope/count: `EXISTS` (`visibleToUserExistsDql`), выборка ассетов задачи, count, join'ы Account-репозитория остаются в SQL.
- Чанкование, warning-логи, инварианты количества связей, кэш между HTTP-запросами.

## Decisions

### 1. Batch-загрузчик: stateless-сервис + контекст на read-операцию

- `DoctrineBatchLoader` (`Persistence/Doctrine/Query/Common/DoctrineBatchLoader.php`) — stateless DI-сервис с зависимостями-фетчерами (`UserEntityFetcher`, `TaskEntityFetcher`, `AssetFileEntityFetcher`, `TaskUserEntityFetcher`), фабрика `newContext(): DoctrineBatchLoaderContext`.
- `DoctrineBatchLoaderContext` (`Query/Common/DoctrineBatchLoaderContext.php`) — изменяемое состояние одной read-операции: карты `id → Entity` / `ownerId → list<Entity>` и множества уже запрошенных id. Создаётся локально в методе репозитория (`$loader = $this->batchLoader->newContext()`), живёт до конца вызова; после возврата — GC. Между запросами/сообщениями состояние не переживает (Messenger-воркеры и консоль долгоживущие).
- Альтернатива «DI-синглтон с состоянием» отклонена: утечка загруженного между запросами в долгоживущем процессе. Альтернатива «`new DoctrineBatchLoader(...)` с фетчерами в каждом репозитории» отклонена: тащит в репозиторий все зависимости загрузчика, даже неиспользуемые.

Методы контекста (типизированные, только нужные сейчас; новые добавляются по мере появления графов):

| Метод | Источник | Возврат |
|---|---|---|
| `usersByIds(list<string>)` | `UserEntityFetcher::listByIds()` (скрывает soft-deleted) | `array<string, UserEntity>` |
| `tasksByIds(list<string>, string $accountId)` | `TaskEntityFetcher::listByIds()` (скрывает soft-deleted) | `array<string, TaskEntity>` |
| `assetFilesByAssetIds(list<string>)` | `AssetFileEntityFetcher::listByAssetIds()` | `array<string, list<AssetFileEntity>>` (позиции ASC) |
| `taskUsersByTaskIds(list<string>, ?string $accountId = null)` | `TaskUserEntityFetcher::listByTaskIds()` | `array<string, list<TaskUserEntity>>` (id ASC) |

Правила контекста:
- Вход нормализуется `ArrayUtils::uniquePreservingOrder`; пустой список — пустой результат без запроса.
- Вычитаются уже запрошенные id; недостающие грузятся одним вызовом фетчера; найденное кладётся в карту, запрошенные id (включая промахи) помечаются загруженными — повторный вызов с пересекающимися/отсутствующими id не делает новый запрос. Промах в карте отсутствует (tombstone/скип решает маппер).
- Уже загруженное переиспользуется между уровнями графа: будущий граф «ассеты → задачи → пользователи» вызывает `usersByIds()` повторно и добирает только недостающих (владельцы ассетов уже в карте).
- Для list-методов возвращаются только непустые ключи; вызывающий использует `?? []` (существующие callers уже так делают для `taskUsers`).

### 2. Root-only фетчеры и новые batch-фетчеры

`AssetEntityFetcher`:
- Удалить `viewQuery()`, `uniqueById()`, `listViewsByIdsInOrder()`, `findViewById()`/`findDetailById()` (они повторяли `findById`) и алиасы связей.
- `findById` — корневой запрос по `(id, accountId)` + soft delete; `findView`/`findDetail` репозитория используют его.
- `listPageByOwnerId` (бывший `listViewPageByOwnerId`) — сразу возвращает страницу корней (baseQuery + owner/account + order + limit); второго view-запроса нет.
- `listByTaskId` (бывший `listViewByTaskId`) — корневой запрос + scope `innerJoin` `FIELD_TASKS` с условием `taskId` (без `addSelect`, без `uniqueById`; связь в `asset_task` уникальна по паре).
- Новый `listTaskIdsByAssetIds(list<string> $assetIds): array<string, list<string>>` — raw DBAL `SELECT asset_id, task_id FROM asset_task WHERE asset_id IN (...) ORDER BY asset_id, task_id` (константы `AssetEntity::JOIN_TABLE_TASK`/`JOIN_COLUMN_*`/`COLUMN_ID`, плейсхолдеры `DoctrineUuidUtils::expandInList`, UUID результата — `DoctrineUuidUtils::binaryToString`). DQL по ассоциации отклонён: это тот же join по связи.

`TaskEntityFetcher`:
- Удалить `viewQuery()`, `uniqueById()`, `listViewsByIdsInOrder()`, `findViewById()`, `listViewByIds()`, `ALIAS_TASK_USER` — читающих связь методов не остаётся.
- `findById`, `listByIds` — корневые запросы (account-scope/soft delete как раньше).
- `listPageByUserId` (бывший `listViewPageByUserId`) — сразу возвращает страницу корней (baseQuery + visibility `EXISTS` + order + limit).
- Новый `findForWriteById(string $id, string $accountId)` — единственный метод с `leftJoin` `taskUsers` + `addSelect` (owned-коллекция для `TaskMapper::toEntity`); используется только `DoctrineTaskRepository::save`.

Новые fetcher'ы:
- `AssetFileEntityFetcher` (`Query/Asset/`): `listByAssetIds(list<string>): array<string, list<AssetFileEntity>>` — DQL `SELECT af, IDENTITY(af.asset) AS assetId FROM AssetFileEntity af WHERE IDENTITY(af.asset) IN (:assetIds) ORDER BY af.position ASC`, параметр-массив UUID — `ArrayParameterType::STRING`; группировка по `assetId`. DQL `IN` с массивом уже используется (`DoctrineFilterApplier`), UUID в PostgreSQL — native uuid-строка.
- `TaskUserEntityFetcher` (`Query/Task/`): `listByTaskIds(list<string>, ?string $accountId = null): array<string, list<TaskUserEntity>>` — DQL `SELECT tu, IDENTITY(tu.task) AS taskId FROM TaskUserEntity tu JOIN tu.task t WHERE IDENTITY(tu.task) IN (:taskIds) AND t.deletedAt IS NULL [AND t.accountId = :accountId] ORDER BY tu.id ASC`; группировка по `taskId`. Фильтр по `t.deletedAt`/`accountId` сохраняет прежнюю семантику `findViewById`/`listViewByIds` (удалённая/чужая задача не даёт участников).
- `UserEntityFetcher::listByIds()` — сделать public (уже скрывает soft-deleted; удалённый/отсутствующий владелец → промах в карте → tombstone).
- Fallback, если DQL `IN` на `IDENTITY(...)` с UUID-массивом не заработает в ORM: явная дизъюнкция `IDENTITY(...) = :idN` (списки ограничены страницей ≤100); выбор фиксируется тестом.

### 3. Сборка read-моделей: карты связей, а не ассоциации Entity

`AssetReadRelations` (`Query/Asset/AssetReadRelations.php`, readonly Infrastructure-хелпер):
- поля-карты `tasksByAssetId: array<string, list<TaskEntity>>`, `assetFilesByAssetId: array<string, list<AssetFileEntity>>`, `ownersById: array<string, UserEntity>`; геттеры `tasksOf(assetId)`, `assetFilesOf(assetId)`, `ownerOf(ownerId): ?UserEntity` (отсутствие → `[]`/`null`). Нужен, чтобы не тащить три параллельных массива через сигнатуры маппера.

`DoctrineAssetRepository`:
- Инжектит `DoctrineBatchLoader` (контекст сам знает фетчеры); `AssetEntityFetcher` уже инжектится. В каждом read-методе (`findView`, `findDetail`, `listViewPageByOwnerId`, `listViewsByTaskId`) после получения корней вызывает приватный `loadRelations(list<AssetEntity>, string $accountId): AssetReadRelations`:
  1. `assetIds` → `AssetEntityFetcher::listTaskIdsByAssetIds`;
  2. все уникальные `task_id` → `context->tasksByIds(..., $accountId)`;
  3. `assetIds` → `context->assetFilesByAssetIds`;
  4. уникальные `ownerId` корней → `context->usersByIds`;
  5. сборка карт `assetId → list<TaskEntity>` (пропуская отсутствующие/удалённые задачи), карт файлов, владельцев; пустой список корней — пустые relations без запросов.
- `AssetMapper::toViewModel` / `toViewModelArray` / `toDetailModel` получают `AssetReadRelations`; читают только relations-карты: `tasks` → `taskIds`/`inProgress`/`tasks` detail, `assetFiles` → `mainImage`/`images` (порядок позиций из fetcher), `owner` → карточка через `UserMapper` + `UserLightModelMapper`, при `ownerOf() === null` — `UserLightModelMapper::deleted($entity->getOwnerId())`. Ассоциации `getTasks()/getAssetFiles()/getOwner()` в read-методах не читаются, `assertInitialized` из них уходит.

`DoctrineTaskRepository`:
- Инжектит `DoctrineBatchLoader`. Read-методы используют `context->taskUsersByTaskIds(...)`:
  - `findView`: корень + `taskUsersByTaskIds([$id], $accountId)`;
  - `listViewPageByUserId`: страница корней + один батч `taskUsers` по id страницы;
  - `listUsers($taskId)`: батч по `[$taskId]` без account (как раньше `findViewById` без accountId);
  - `listUsersByTaskIds($taskIds)`: один батч по всем id (карта без ключей для задач без участников — callers и `TaskAccessPolicy` используют `?? []`, существование задач проверяется отдельно);
  - `lockUsersForKeyShareByTaskIds($taskIds, $accountId)`: блокирующий SQL без изменений, затем батч `taskUsers` с `accountId` (вместо `listViewByIds` + `extractUsers`);
  - `save`: `findForWriteById` (owned-коллекция для синхронизации) — без изменений в `TaskMapper::toEntity`.
- `TaskMapper::toViewModel(TaskEntity, list<TaskUserEntity>)`, `toViewModelArray(list<TaskEntity>, array<string, list<TaskUserEntity>>)`, `extractUsers`/хелпер принимает `list<TaskUserEntity>` из батча вместо чтения коллекции Entity. `toEntity` по-прежнему работает с owned-коллекцией (write-путь).

### 4. Границы однотипности

- Read-гидратация связей — всегда batch loader по id (включая to-one `owner`); fetch-join'ов ассоциаций в read-запросах нет.
- Предикаты и scope остаются SQL: `visibleToUserExistsDql`, join `asset_task` в `listByTaskId`, `COUNT`, `EXISTS` в `findActiveMembership`/`listViewsByUserId` Account-репозитория, `lockRows`. Это фильтры/локи, а не загрузка данных ответа.
- Write-путь задачи — явное исключение с отдельным именем метода (`findForWriteById`), не смешивается с read-методами.

### 5. Изменяемые файлы

Infrastructure:
- new: `Query/Common/DoctrineBatchLoader.php`, `Query/Common/DoctrineBatchLoaderContext.php`, `Query/Asset/AssetFileEntityFetcher.php`, `Query/Asset/AssetReadRelations.php`, `Query/Task/TaskUserEntityFetcher.php`;
- modify: `Query/Asset/AssetEntityFetcher.php`, `Query/Task/TaskEntityFetcher.php`, `Query/User/UserEntityFetcher.php`, `Mapper/AssetMapper.php`, `Mapper/TaskMapper.php`, `Repository/DoctrineAssetRepository.php`, `Repository/DoctrineTaskRepository.php`, `api/src/Infrastructure/AGENTS.md` (таблица/правила «Гидратация», список классов Query).

Тесты:
- modify: `api/tests/Infrastructure/Persistence/Doctrine/DoctrineAssetRepositoryTest.php`, `api/tests/Infrastructure/Persistence/Doctrine/DoctrineTaskRepositoryTest.php`;
- new: `api/tests/Infrastructure/Persistence/Doctrine/DoctrineBatchLoaderTest.php`;
- существующие Application/Integration тесты остаются контрактом поведения (включая tombstone владельца из `asset-owner-card`) и должны пройти без изменения ожиданий.

Миграций БД, async-сообщений, ключей кэша нет.

## Risks / Trade-offs

- **[Рост числа запросов на чтение]** `findView`/`findDetail` ассета: 1 запрос → до 5 (корень + `asset_task` + задачи + владельцы + `asset_file`); страница: 3 → до 6. Число фиксированное, не зависит от N; БД локальная, для CRUD приемлемо; декартово произведение и `uniqueById` исчезают. → При необходимости оптимизации — локальные проекции/агрегаты отдельным change'ом, контракт маппера не меняется.
- **[Скрытый lazy-load]** если read-маппер случайно обратится к ассоциации Entity, Doctrine сходит в БД per-row. → Read-методы мапперов получают только карты/DTO; `assertInitialized` остаётся в write-пути; тесты фиксируют число SQL-запросов (1 vs N корней).
- **[Расхождение с fetch-join на «мусорных» ссылках]** join раньше мог показать soft-deleted задачу/владельца из link-строки; batch-фетчеры скрывают soft-deleted (`TaskEntityFetcher`/`UserEntityFetcher`), удалённый владелец даёт tombstone, удалённая задача пропускается. Штатно link-строки чистятся lifecycle; поведение согласуется со спекой (удалённые не отображаются).
- **[DQL `IN` с UUID-массивом]** возможны расхождения с кастомным типом `uuid`. → Параметр передаётся с `ArrayParameterType::STRING` (PostgreSQL uuid-строка); при отказе — fallback `IDENTITY(...) = :idN` для ограниченных страниц; проверяется тестами репозиториев.
- **[Порядок `taskUsers`]** прежний join не задавал порядок; новый батч сортирует `task_users.id ASC` (UUIDv7 ≈ порядок создания). → Детерминированно; тесты сверяют состав/статусы.

## Migration Plan

Миграций и изменений данных нет. Деплой — обычный релиз API; откат — возврат затронутых классов Infrastructure и тестов/документации к предыдущему состоянию. `asset-owner-card` (JOIN владельца) логично довести и заархивировать до/независимо от этого change; данный change заменяет его JOIN на batch-загрузку владельца без изменения контракта Application.

## Open Questions

Нет.
