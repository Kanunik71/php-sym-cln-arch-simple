# Verification

**Задача**: переработать batch-загрузку read-связей в Infrastructure по образцу `EntityMap` / `EntitiesMap` / `*CollectionService` из `hc-next`: общий сборщик `Relations` с типизированными картами-очередями (`addIds` → `load` → `loadFull`), сборка связей под сущность и read-модель (light / view / detail), одинаковый вид read-методов во всех репозиториях; убрать дублирующий `ArrayUtils::uniquePreservingOrder` из пути загрузки (дедуп — только на SQL-границе) и ручной flatten в `DoctrineAssetRepository`; наблюдаемое поведение API не меняется.
**Трекер**: не использовался
**Риск**: обычный
**BASE**: 18173303f33143c33f1938e810d80b0ef4e18003
**Ветка**: feat/batch-loading-reads
**Роли**: reviewer — субагент (изолированный контекст); critic не запускался (риск обычный)
**Итог**: PASS

## Трассировка AC

### Критерии из текста `**Задача**`

| AC | Источник | Код | Тест | Статус |
|----|----------|-----|------|--------|
| AC1 | `**Задача**`: общий сборщик `Relations` с типизированными картами-очередями (`addIds` → `load` → `loadFull`) | `api/src/Infrastructure/Persistence/Doctrine/Relations/DoctrineRelations.php:23-62` (корзины `users`/`assetFiles`/`assetTasks`/`taskUsers`, `load()` — loadFull), `EntityRelationMap.php:48-98` (`addId/addIds/load/getById`, `requested` — кэш промахов), `ListRelationMap.php:46-99` (`get/all` + очереди), `DoctrineRelationsFactory.php:21-68` (stateless DI-фабрика с фетчерами) | `DoctrineRelationsTest::testUsersBucketDeduplicatesAcrossCallsAndCachesMisses`, `::testLoadFlushesOnlyQueuedBucketsAndIsIdempotent`, `::testAssetFilesBucketGroupsOrderedByPositionAndCachesEmptyResults`, `::testTaskUsersBucketGroupsByScopeAndHidesSoftDeletedTasks`, `::testAssetTasksBucketRelatesTasksPerAccountAndSkipsMissingTasks` | ✅ |
| AC2 | `**Задача**`: сборка связей под сущность и read-модель (light / view / detail), одинаковый вид read-методов в репозиториях | `Relations/Asset/AssetRelationsLoader.php:26-71` (`prepareView`/`prepareDetail`), `Relations/Task/TaskRelationsLoader.php:26-64` (`prepareView`/`prepareUsers`), `DoctrineAssetRepository.php:60-110` (`prepareView|prepareDetail → load() → mapper`), `DoctrineTaskRepository.php:54-159` (`prepareView|prepareUsers → load() → mapper/extractUsers`), `AssetMapper.php:78-144,209-222`, `TaskMapper.php:85-133` (мапперы читают корзины `DoctrineRelations`) | `DoctrineAssetRepositoryTest::testFindViewAndDetailAssembleTasksFilesAndOwnerFromBatches`, `::testAssetListQueryCountIsFixedRegardlessOfAssetCount`, `DoctrineTaskRepositoryTest::testListViewPageQueryCountIsFixedRegardlessOfTaskCount`, `::testListUsersByTaskIdsUsesSingleQueryAndReturnsStatuses`, `::testDeletedTaskReturnsNoParticipants` | ✅ |
| AC3 | `**Задача**`: убрать дублирующий `uniquePreservingOrder` из пути загрузки (дедуп только на SQL-границе) | `EntityRelationMap.php:48-73`, `ListRelationMap.php:46-63` (очереди `id => true`, без `uniquePreservingOrder`); `AssetRelationsLoader.php`/`TaskRelationsLoader.php` и репозитории without dedup; дедуп остался в `AssetEntityFetcher::listTaskIdsByAssetIds`/`listByIds`, `AssetFileEntityFetcher::listByAssetIds`, `TaskEntityFetcher::listByIds`, `TaskUserEntityFetcher::listByTaskIds`, `UserEntityFetcher::listByIds`, lock/raw SQL (`DoctrineTaskRepository.php:120-127`, `DoctrineAssetRepository.php:114-121`) | `DoctrineRelationsTest::testUsersBucketDeduplicatesAcrossCallsAndCachesMisses` (повторный/пересекающийся `addIds` → один запрос), `::testLoadFlushesOnlyQueuedBucketsAndIsIdempotent`; статическая проверка диффа: в `Relations/**` и read-методах репозиториев нет `ArrayUtils::uniquePreservingOrder` | ✅ |
| AC4 | `**Задача**`: убрать ручной flatten в `DoctrineAssetRepository` | `AssetEntityFetcher.php:209-242` (`listTasksByAssetIds`: `array_merge(...array_values($taskIdsByAssetId))`, `ArrayUtils::keyBy`, `array_map`), `DoctrineAssetRepository.php:60-110` (нет `loadRelations`/вложенных циклов; `listTaskIdsByAssetIds` private `:248-280`) | `DoctrineRelationsTest::testAssetTasksBucketRelatesTasksPerAccountAndSkipsMissingTasks`, `DoctrineAssetRepositoryTest::testFindViewAndDetailAssembleTasksFilesAndOwnerFromBatches`, `::testAssetListQueryCountIsFixedRegardlessOfAssetCount` | ✅ |
| AC5 | `**Задача**`: наблюдаемое поведение API не меняется | `skip_specs: true`; Application/Presentation не изменены; контракт `TaskLockInterface` сохранён: `TaskUserEntityFetcher.php:33-108` (плоский DBAL `tasks LEFT JOIN task_users` → `TaskUserRow`, активная задача без участников → `[]`), `DoctrineTaskRepository.php:105-159` (`all()`); SQL-ожидание страницы уточнено под новый плоский запрос (`DoctrineTaskRepositoryTest.php:133`), добавлены проверки пустого списка участников | полный `php bin/phpunit` 906/906 (6351 assertions); `AssetControllerTest`, `TaskAssetControllerTest`, `Asset.*UseCaseTest`, `TaskControllerTest`, `Task*UseCaseTest`; `ArchitectureTest` 18/18 | ✅ |

### Критерии из `design.md` / `tasks.md`

| AC | Источник | Код | Тест | Статус |
|----|----------|-----|------|--------|
| AC6 | `design.md` → Goals: корзины хранят Doctrine Entity/проекции, мапперы читают relations, Entity не покидают Infrastructure | `DoctrineRelations.php`, `Query/Task/TaskUserRow.php`, `AssetMapper.php`, `TaskMapper.php`; `api/src/Infrastructure/AGENTS.md` (Relations/Гидратация), `api/AGENTS.md` (`*Row` в «Без суффикса») | `ArchitectureTest` (18/18); `DoctrineAssetRepositoryTest`, `DoctrineTaskRepositoryTest`, `DoctrineRelationsTest` | ✅ |
| AC7 | `design.md` → Goals: без fetch-join'ов read-связей, плоские запросы по id, фиксированное число SQL | `TaskUserEntityFetcher.php:33-108` (raw DBAL `tasks LEFT JOIN task_users`, без гидратации `taskUsers` коллекции), `AssetEntityFetcher.php:209-280` (link-запрос + `TaskEntityFetcher::listByIds`), `DoctrineAssetRepositoryTest::testAssetListQueryCountIsFixedRegardlessOfAssetCount`, `DoctrineTaskRepositoryTest::testListViewPageQueryCountIsFixedRegardlessOfTaskCount`, `DoctrineRelationsTest` (2 statements на assetTasks: link + tasks) | `DoctrineRelationsTest::testAssetTasksBucketRelatesTasksPerAccountAndSkipsMissingTasks`, `DoctrineTaskRepositoryTest::testListViewPageQueryCountIsFixedRegardlessOfTaskCount`, `DoctrineAssetRepositoryTest::testAssetListQueryCountIsFixedRegardlessOfAssetCount` | ✅ |
| AC8 | `design.md` → Goals: write-путь и локи не меняются; удалены legacy `DoctrineBatchLoader`/`Context`/`AssetReadRelations`/`DoctrineBatchLoaderTest` | `TaskEntityFetcher::findForWriteById` без изменений; `DoctrineTaskRepository.php:120-159` lock SQL без изменений; удалённые файлы отсутствуют, ссылок в `api/` нет (`grep`) | `DoctrineTaskRepositoryTest::testSavingSameTaskUsersTwiceDoesNotDuplicateRows`, `::testFindByIdIsScopedToAccountAndHidesSoftDeletedRows`, `::testListUsersByTaskIdsUsesSingleQueryAndReturnsStatuses` | ✅ |

## Проверки

| Что | Окружение | Результат |
|-----|-----------|-----------|
| `composer cs-check` | Docker: `docker compose -f ../docker/docker-compose.yml run --rm --no-deps --entrypoint composer php cs-check` | OK (0 of 590 files) |
| `composer phpstan` | там же: `... --entrypoint composer php phpstan` | OK (No errors) |
| `php bin/phpunit` | там же: `... --entrypoint php php bin/phpunit` | 906/906, failed: 0 (6351 assertions) |
| `ArchitectureTest` | там же: `... --entrypoint php php bin/phpunit tests/Application/ArchitectureTest.php` | OK (18 tests, 19 assertions) |
| `openspec validate read-relations-map --strict` | host | valid (`skip_specs: true`) |
| `git diff --check` | host | OK |

Последний прогон: **`18173303f33143c33f1938e810d80b0ef4e18003` (BASE) + staged tree `c536564dd75c21844a48b5dcd19efca12eb79927`** (до записи этого `verification.md`) — все вердикты ниже относятся к нему. Правок кода/артефактов change после прогона нет (добавлен только `verification.md`).

Падения: нет

Не запускалось: нет (Docker-окружение: PHP 8.3.38, PostgreSQL/Redis/RabbitMQ подняты; phpunit через `docker compose run --rm --no-deps --entrypoint php php ...`).

## Reviewer

Вердикт: ЕСТЬ ЗАМЕЧАНИЯ (в ходе раундов: 2 major + 2 minor, все исправлены; незакрытых нет)

- [major] `api/src/Infrastructure/Persistence/Doctrine/Repository/DoctrineTaskRepository.php:113,154` — `listUsersByTaskIds`/`lockUsersForKeyShareByTaskIds` через `ListRelationMap::pick()` теряли ключ для активной задачи без участников, ломая контракт `TaskLockInterface` («an open task maps to an empty list»). Правило: `api/src/Application/Port/Task/TaskLockInterface.php:24`, `api/AGENTS.md` (Port), `proposal.md` (`skip_specs: true`). Исправлено: да (активные задачи возвращаются с `[]`; `ListRelationMap::all()` вместо `pick()`; тесты и `design.md`/`tasks.md` обновлены).
- [minor] `api/src/Infrastructure/Persistence/Doctrine/Relations/ListRelationMap.php` — `isKnown()` не проверял `map`. Правило: `api/src/Infrastructure/AGENTS.md` («дедуп по `map`/`pending`/`requested`»). Исправлено: да.
- [major] `api/src/Infrastructure/Persistence/Doctrine/Query/Task/TaskUserEntityFetcher.php` — исправление контракта через `select(t, tu)` + `leftJoin(t.taskUsers)` вернуло fetch-join owned-коллекции в read-путь. Правило: `api/src/Infrastructure/AGENTS.md:122,137-139` (Гидратация: только батчи по id, write-путь — единственное исключение). Исправлено: да (плоский raw DBAL `tasks LEFT JOIN task_users` → `TaskUserRow(userId, status)`, коллекция `taskUsers` не гидратируется).
- [minor] `api/src/Infrastructure/Persistence/Doctrine/Query/Task/TaskUserEntityFetcher.php` — для `tu.id` в `ORDER BY` использовался плейсхолдер `{id}` от `TaskEntity::COLUMN_ID`. Правило: `api/src/Infrastructure/AGENTS.md:85-96` (SQL-колонки — из констант соответствующей Entity). Исправлено: да (`{task_user_id}` → `TaskUserEntity::COLUMN_ID`).

Незакрытых major/minor нет.

## Хвосты

- Нет.

## Итог

Batch-загрузка read-связей переведена на слой `Persistence/Doctrine/Relations`: общий сборщик `DoctrineRelations` с типизированными корзинами-очередями `EntityRelationMap`/`ListRelationMap`, `DoctrineRelationsFactory` и `*RelationsLoader` (`AssetRelationsLoader::prepareView/prepareDetail`, `TaskRelationsLoader::prepareView/prepareUsers`); репозитории вызывают `prepare* → load() → mapper`, мапперы читают `DoctrineRelations`. `DoctrineBatchLoader`, `DoctrineBatchLoaderContext`, `AssetReadRelations` и `DoctrineBatchLoaderTest` удалены; `AssetEntityFetcher::listTasksByAssetIds()` заменил ручной flatten; `TaskUserEntityFetcher::listByTaskIds()` отдаёт плоскую проекцию `TaskUserRow` (`tasks LEFT JOIN task_users`) без fetch-join коллекции и сохраняет контракт пустого списка участников; `uniquePreservingOrder` остался только на SQL-границе. `openspec/specs/` при archive не меняются (`skip_specs: true`, наблюдаемый контракт не менялся); обновлены `api/AGENTS.md`, `api/src/Infrastructure/AGENTS.md`, `api/tests/AGENTS.md`. Прогон на текущем дереве зелёный, незакрытых замечаний reviewer нет — change готов к финальному ревью и архивации.
