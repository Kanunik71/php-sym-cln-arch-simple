# Design

## Context

См. `proposal.md` → Why. Текущее состояние после `batch-loading-reads`:

- `DoctrineBatchLoader` (`Query/Common/`) — stateless DI-сервис с фетчерами и `newContext()`; `DoctrineBatchLoaderContext` — состояние одной read-операции: типизированные методы `usersByIds`, `tasksByIds`, `assetFilesByAssetIds`, `taskUsersByTaskIds`, каждый сам нормализует вход `ArrayUtils::uniquePreservingOrder`, вычитает запрошенные id и отдаёт карты/списки.
- `DoctrineAssetRepository::loadRelations()` вручную собирает `assetIds`/`ownerIds`, дедуплицирует их, получает `taskIdsByAssetId` из `AssetEntityFetcher::listTaskIdsByAssetIds()`, вложенным циклом склеивает `taskIds`, вызывает три метода контекста и собирает `tasksByAssetId` обратно; возвращает `AssetReadRelations` для `AssetMapper`.
- `DoctrineTaskRepository` вызывает `taskUsersByTaskIds(...)` в пяти read-методах и передаёт карту участников в `TaskMapper` (`toViewModel`, `toViewModelArray`, `extractUsers`).
- `AssetReadRelations` (`Query/Asset/`) — readonly-обёртка над картами `tasksByAssetId`, `assetFilesByAssetId`, `ownersById`.

Архитектурные рамки: `api/src/Infrastructure/AGENTS.md` (Persistence/Doctrine, `Query/{Entity}`, «Гидратация», списки id на SQL-границе), `api/AGENTS.md` (слои и суффиксы, запись Entity не покидает Infrastructure), `api/tests/AGENTS.md` (DatabaseTestCase, SqlQueryCaptureTrait). В `hc-next` аналогичная задача решена `EntitiesMap` + `EntityMap<T>` (`addIds`/`load`/`getById`) и `*CollectionService::prepareMap*`; переносим каркас, адаптируя под Doctrine Entity, DI и link-таблицы.

## Goals / Non-Goals

**Goals:**
- Единый слой `Relations` в Infrastructure: общий сборщик с типизированными корзинами-очередями, явные `load()` и `loadFull`, переиспользование и кэш промахов, скоуп по `accountId` для account-scoped связей.
- Одинаковая форма read-методов репозиториев: сборка relations под модель → `load()` → маппер.
- Сборка связей под сущность/модель отдельно от репозитория (`AssetRelationsLoader::prepareView/prepareDetail`, `TaskRelationsLoader::prepareView/prepareUsers`); расширение под модель — цепочкой вызовов, без наследования.
- Дедуп id — только на SQL-границе; из контекста/сборщика и репозиториев `uniquePreservingOrder` уходит; ручной flatten id задач исчезает.
- Наблюдаемое поведение и число SQL-запросов не меняются (фиксированный batch, без N+1).

**Non-Goals:**
- Application, Presentation, JSON-контракт, публичные порты, БД/миграции, write-пути, локи и их порядок, async/outbox, кэш между запросами, чанкование.
- Загрузка связей новых сущностей (TaskGroup, File, NotificationPreference, User) — добавляются отдельными `*RelationsLoader`/корзинами по мере появления моделей.
- Наследование загрузчиков/relation-моделей; generic-«магия» через reflection или нетипизированные массивы.

## Decisions

### 1. Слой `Relations`: агрегат, корзины, фабрика

Каталог `Infrastructure/Persistence/Doctrine/Relations/`:

- `DoctrineRelations` (аналог `EntitiesMap`) — публичные типизированные корзины и `load()` (loadFull):
  - `users: EntityRelationMap<UserEntity>` — `id → UserEntity`, глобальная;
  - `assetFiles: ListRelationMap<AssetFileEntity>` — `assetId → list<AssetFileEntity>`, глобальная;
  - `assetTasks: ListRelationMap<TaskEntity>` — `assetId → list<TaskEntity>`, скоуп `accountId`;
  - `taskUsers: ListRelationMap<TaskUserEntity>` — `taskId → list<TaskUserEntity>`, скоуп `accountId` (для `listUsers`/`listUsersByTaskIds` — `''`).
  `load()` последовательно вызывает `load()` корзин; повторный вызов и пустые очереди — без запросов.
- `EntityRelationMap<T>` — корзина `id → Entity`: `addId(?string $id, string $scope = '')`, `addIds(list<string>, string $scope = '')`, `load()`, `getById(string $id, string $scope = ''): ?T`. Внутри — `pending`, `requested` (кэш промахов), `map` по скоупам; `addId` пропускает уже загруженный/запрошенный/pending id; `load()` шлёт загрузчику только ещё не запрошенные id. Дедуп очередей естественный (`id => true`), `uniquePreservingOrder` не нужен.
- `ListRelationMap<T>` — корзина `parentId → list<T>` с тем же контрактом (`addId/addIds/load/get`), плюс `all(string $scope = ''): array<string, list<T>>` — загруженная карта целиком, включая пустые списки, если загрузчик их вернул (нужно для контракта `listUsersByTaskIds`/`lockUsersForKeyShareByTaskIds`: активная задача без участников → `[]`).
- `DoctrineRelationsFactory` — stateless DI-сервис с фетчерами (`UserEntityFetcher`, `AssetEntityFetcher`, `AssetFileEntityFetcher`, `TaskUserEntityFetcher`), `create(): DoctrineRelations`; загрузчики корзин — `\Closure` с `\Closure(list<string>, string): ...` в docblock. Никаких `App::make`/статики: зависимости приходят через DI, состояние живёт только в `DoctrineRelations` одной read-операции.

Альтернатива «оставить `DoctrineBatchLoaderContext` с типизированными `*ByIds`» отклонена: она уже есть и требует ручного оркестратора в репозитории; очередь `addIds` + один `load()` снимает ручной сбор id/карт и даёт единый вид всем репозиториям.

### 2. Корзины хранят Doctrine Entity; мапперы читают relations

Слой остаётся внутри Infrastructure: Entity не пересекают границу, Application Models строят `AssetMapper`/`TaskMapper`. Мапперы получают `DoctrineRelations` (как `EntitiesMap` в hc) и читают типизированные корзины:
- `AssetMapper::ownerCard()` — `$relations->users->getById($ownerId)`; `null` или `isDeleted()` → существующий tombstone `UserLightModelMapper::deleted($ownerId)`;
- `AssetMapper::toViewModel/toDetailModel` — `assetTasks->get($assetId, $accountId)` и `assetFiles->get($assetId)`; `accountId` берётся из `AssetEntity`;
- `TaskMapper::toViewModel/toViewModelArray` — `taskUsers->get($taskId, $accountId)` (`accountId` из `TaskEntity`), `extractUsers()` без изменений.
`getByIdOrDeleted` из hc не переносим: он мутирует общий `deletedModel`; в Doctrine-сущностях tombstone/skip решает маппер, как сейчас. `AssetReadRelations` удаляется — его геттеры заменены корзинами.

### 3. Сборка связей под модель — `*RelationsLoader`

- `Relations/Asset/AssetRelationsLoader`: `prepareView(array $assets, string $accountId, ?DoctrineRelations $relations = null): DoctrineRelations` — `array_map` берёт `assetIds` и `ownerIds`, кладёт `users->addIds($ownerIds)`, `assetFiles->addIds($assetIds)`, `assetTasks->addIds($assetIds, $accountId)`; `prepareDetail(...)` вызывает `prepareView(...)` и оставляет место detail-only связям (сейчас набор тот же). Возвращает relations без загрузки — вызывающий делает `$relations->load()` (явный loadFull; промежуточный `->users->load()` возможен, когда нужно достать из загруженных сущностей следующие id).
- `Relations/Task/TaskRelationsLoader`: `prepareView(array $tasks, string $accountId, ?DoctrineRelations $relations = null)` — `taskUsers->addIds(taskIds, $accountId)`; `prepareUsers(array $taskIds, ?string $accountId = null, ?DoctrineRelations $relations = null)` — для `listUsers`, `listUsersByTaskIds`, `lockUsersForKeyShareByTaskIds`.
- Модели без связей (light-модели, write-путь) загрузчика не получают. Будущая модель с другим подмножеством получает свой `prepare*` (композиция вызовов) и при необходимости — новую корзину; наследование загрузчиков не используется.

### 4. Связи через link-таблицы: `assetTasks` одним загрузчиком

В Doctrine `asset_task` — M2M без сущности, `asset_file`/`task_users` — отдельные таблицы, поэтому кроме `id → Entity` нужны list-корзины по родителю:

- `assetTasks`: новый `AssetEntityFetcher::listTasksByAssetIds(list<string> $assetIds, string $accountId): array<string, list<TaskEntity>>` — существующий raw-запрос `asset_task` (`listTaskIdsByAssetIds`, сделать private) → `array_merge(...array_values($taskIdsByAssetId))` вместо вложенного flatten → `TaskEntityFetcher::listByIds($taskIds, $accountId)` (soft delete/account scope как раньше) → `ArrayUtils::keyBy` по id → `array_map` по группам, пропуская отсутствующие/удалённые задачи. Две SQL-операции на батч, как и раньше (link + tasks), без DQL fetch-join и без N+1.
- `assetFiles`: `AssetFileEntityFetcher::listByAssetIds()` (порядок позиций сохраняется).
- `taskUsers`: `TaskUserEntityFetcher::listByTaskIds($taskIds, $accountId !== '' ? $accountId : null)` — плоский raw DBAL-запрос `tasks LEFT JOIN task_users` (константы Entity, `expandInList`, фильтры `deleted_at IS NULL` и опциональный `account_id`, `ORDER BY t.id, tu.id`) в одном запросе; проекция `TaskUserRow(userId, status)` (без гидратации `TaskEntity`/коллекции `taskUsers` — запрет fetch-join в read-пути сохраняется): активная задача без участников даёт ключ с `[]`, отсутствующая/удалённая/чужая задача ключа не даёт (контракт `TaskLockInterface::lockUsersForKeyShareByTaskIds` — «an open task maps to an empty list»).
- `users`: `UserEntityFetcher::listByIds()` (скрывает soft-deleted).
Фетчеры продолжают нормализовать id на SQL-границе (`ArrayUtils::uniquePreservingOrder`), локи — `uniqueSorted`; это остаётся единственным местом дедупа в read-пути.

### 5. Репозитории и SQL-контракт

`DoctrineAssetRepository`: вместо `DoctrineBatchLoader` инжектится `AssetRelationsLoader`; приватный `loadRelations()` удаляется. Read-методы (`findView`, `findDetail`, `listViewPageByOwnerId`, `listViewsByTaskId`) после получения корней делают `prepareView/prepareDetail → load() → mapper`; пустой список корней даёт relations без запросов. Write-методы и `listByOwnerId` не меняются.

`DoctrineTaskRepository`: вместо `DoctrineBatchLoader` инжектится `TaskRelationsLoader`; `findView`/`listViewPageByUserId` — `prepareView → load() → mapper`; `listUsers` — `prepareUsers([$taskId]) → load() → get($taskId)`; `listUsersByTaskIds` — `prepareUsers($taskIds) → load() → all()`; `lockUsersForKeyShareByTaskIds` сохраняет блокирующий SQL и порядок `uniquePreservingOrder` перед ним, затем `prepareUsers(..., $accountId) → load() → all($accountId)`. `listUsersByTaskIds` и lock-метод возвращают карту по активным задачам запроса, включая активную задачу без участников (`[]`), отсутствующие/удалённые/чужие задачи в карту не попадают (как в BASE); `listUsers` — `[]` для отсутствующих участников.

Число запросов не растёт: ассет view/detail — корень + `asset_task` + tasks + asset_file + users; страница — те же батчи на все корни; задача — корень/страница + task_users (+ count для страницы). Существующие тесты фиксированного числа запросов остаются контрактом.

### 6. Изменяемые файлы

Infrastructure:
- new: `Relations/DoctrineRelations.php`, `Relations/DoctrineRelationsFactory.php`, `Relations/EntityRelationMap.php`, `Relations/ListRelationMap.php`, `Relations/Asset/AssetRelationsLoader.php`, `Relations/Task/TaskRelationsLoader.php`;
- modify: `Mapper/AssetMapper.php`, `Mapper/TaskMapper.php`, `Repository/DoctrineAssetRepository.php`, `Repository/DoctrineTaskRepository.php`, `Query/Asset/AssetEntityFetcher.php` (`listTasksByAssetIds`, private `listTaskIdsByAssetIds`), `Query/Task/TaskUserEntityFetcher.php` (плоская проекция `TaskUserRow`), `Entity/TaskUserEntity.php` (`COLUMN_STATUS`);
- new в Query: `Query/Task/TaskUserRow.php`;
- delete: `Query/Common/DoctrineBatchLoader.php`, `Query/Common/DoctrineBatchLoaderContext.php`, `Query/Asset/AssetReadRelations.php`.

Тесты:
- new: `api/tests/Infrastructure/Persistence/Doctrine/DoctrineRelationsTest.php` (`DatabaseTestCase`, `SqlQueryCaptureTrait`) — очереди/дедуп, `load()` идемпотентность, кэш промахов, пустой вход без SQL, скоупы `accountId`, группировка/порядок `assetFiles`/`taskUsers`/`assetTasks`, link→tasks без N+1;
- delete: `api/tests/Infrastructure/Persistence/Doctrine/DoctrineBatchLoaderTest.php`;
- существующие `DoctrineAssetRepositoryTest`, `DoctrineTaskRepositoryTest` и Application/Integration-тесты остаются контрактом поведения.

Документация: `api/src/Infrastructure/AGENTS.md` (дерево `Persistence/Doctrine`, «Гидратация», описание слоя Relations), `api/AGENTS.md` (семейства без суффикса), `api/tests/AGENTS.md` (`DoctrineRelationsTest` в перечне применений `SqlQueryCaptureTrait`).

Миграций БД, async-сообщений, ключей кэша, локов, Presentation/Application нет.

## Risks / Trade-offs

- **[Рост числа small-классов в Relations]** `EntityRelationMap`, `ListRelationMap`, фабрика, два загрузчика. → Все типизированы и малы; общий механизм один раз, дальше новые сущности добавляются корзиной + `prepare*` без копирования оркестрации.
- **[Скоуп `accountId` в ключе корзины]** забытый scope у `assetTasks`/`taskUsers` вернёт пустой список. → scope явный аргумент `addIds`/`get`, тесты на чужой аккаунт и на `''` для `listUsers`.
- **[Кэш промахов]** `requested` растёт в рамках одной read-операции; это O(число id запроса), как и раньше в контексте. → Состояние живёт только в `DoctrineRelations` одного вызова репозитория, между запросами не переиспользуется.
- **[Двойной SQL на `assetTasks`]** link + tasks вместо одного join. → Сохраняем запрет fetch-join'ов read-связей и семантику soft-delete/account-scope; число запросов фиксированное, как в текущем коде.
- **[Ошибка в маппинге scope]** `TaskMapper` берёт `accountId` из `TaskEntity`, а loader — параметр метода; значения должны совпадать. → В репозиториях источник один (`$accountId` метода), сущности загружены в этом же скоупе; тесты репозиториев покрывают выборки.

## Migration Plan

Миграций и изменений данных нет. Деплой — обычный релиз API; откат — возврат затронутых классов/тестов/документации к предыдущему состоянию (`DoctrineBatchLoader`/`Context`, `AssetReadRelations`, старые мапперы/репозитории). Поведение API не меняется, feature-флаги не нужны.

## Open Questions

Нет.
