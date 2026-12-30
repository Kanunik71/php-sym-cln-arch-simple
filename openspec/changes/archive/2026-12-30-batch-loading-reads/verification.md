# Verification

**Задача**: Отказаться от JOIN в read-сборке связей внутри Infrastructure в пользу batch loading: единый batch-загрузчик заводим сразу под будущие многоуровневые графы (ассеты → задачи → пользователи), читаем все связи однотипно (включая to-one), без чанков, без warning-лога и без инвариантов количества связей; наблюдаемое поведение API не меняется.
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
| AC1 | `**Задача**`: отказаться от JOIN в read-сборке связей Infrastructure в пользу batch loading | `api/src/Infrastructure/Persistence/Doctrine/Query/Asset/AssetEntityFetcher.php:25-32,160-224` (root-only; join только как scope в `listByTaskId`), `api/src/Infrastructure/Persistence/Doctrine/Query/Task/TaskEntityFetcher.php:22-30,57-75` (root-only; `findForWriteById` — write-исключение), `api/src/Infrastructure/Persistence/Doctrine/Repository/DoctrineAssetRepository.php:173-222` (`loadRelations`), `api/src/Infrastructure/Persistence/Doctrine/Repository/DoctrineTaskRepository.php:55-130` | `DoctrineAssetRepositoryTest::testFindViewAndDetailAssembleTasksFilesAndOwnerFromBatches`, `DoctrineTaskRepositoryTest::testListUsersByTaskIdsUsesSingleQueryAndReturnsStatuses`, `DoctrineBatchLoaderTest::testUsersByIdsDeduplicatesAcrossCallsAndCachesMisses` | ✅ |
| AC2 | `**Задача**`: единый batch-загрузчик сразу под будущие многоуровневые графы (дедуп id между вызовами/уровнями, кэш промахов) | `api/src/Infrastructure/Persistence/Doctrine/Query/Common/DoctrineBatchLoader.php:16-31`, `api/src/Infrastructure/Persistence/Doctrine/Query/Common/DoctrineBatchLoaderContext.php:16-52,55-145` | `DoctrineBatchLoaderTest::testUsersByIdsDeduplicatesAcrossCallsAndCachesMisses`, `DoctrineBatchLoaderTest::testTasksByIdsLoadsMissingOnlyInOneQueryPerAccount`, `DoctrineBatchLoaderTest::testAssetFilesByAssetIdsGroupsRowsOrderedByPosition`, `DoctrineBatchLoaderTest::testTaskUsersByTaskIdsGroupsRowsAndHidesSoftDeletedTasks` | ✅ |
| AC3 | `**Задача**`: однотипно для всех связей, включая to-one владельца | `DoctrineAssetRepository::loadRelations` (`usersByIds` для `ownerId`), `api/src/Infrastructure/Persistence/Doctrine/Query/Asset/AssetReadRelations.php:15-40`, `api/src/Infrastructure/Persistence/Doctrine/Mapper/AssetMapper.php:209-222` (`ownerCard` по карте) | `DoctrineAssetRepositoryTest::testFindViewAndDetailAssembleTasksFilesAndOwnerFromBatches`, `DoctrineAssetRepositoryTest::testViewUsesTombstoneForDeletedAndMissingOwner`; существующие `AssetListTaskQueryUseCaseTest::testReturnsDeletedOwnerTombstone`, `TaskAssetControllerTest::testTaskAssetsShowDeletedOwnerTombstone` | ✅ |
| AC4 | `**Задача**`: без чанков | нет `array_chunk` в изменённых Query/Repository; `AssetFileEntityFetcher::listByAssetIds` и `TaskUserEntityFetcher::listByTaskIds` — один DQL `IN` на батч | `DoctrineBatchLoaderTest::testUsersByIdsDeduplicatesAcrossCallsAndCachesMisses` (1 запрос на батч), `DoctrineTaskRepositoryTest::testListUsersByTaskIdsUsesSingleQueryAndReturnsStatuses` | ✅ |
| AC5 | `**Задача**`: без warning-лога | инспекция диффа: новые классы не инжектят `LoggerInterface` и не пишут логов | — (негативный критерий, проверен вычиткой диффа) | ✅ |
| AC6 | `**Задача**`: без инвариантов количества связей | дифф не меняет Application/Port/write-пути/локи; новых лимитов, count-проверок и локов нет | — (негативный критерий, проверен вычиткой диффа) | ✅ |
| AC7 | `**Задача**`: наблюдаемое поведение API не меняется | `skip_specs: true`; Application и Presentation не изменены; существующие тесты проходят без изменения ожиданий | полный `phpunit` 905/905; профильные `AssetControllerTest`, `TaskAssetControllerTest`, `Asset.*UseCaseTest`, `TaskControllerTest`, `Task*UseCaseTest` | ✅ |

### Критерии из `design.md` / `tasks.md`

| AC | Источник | Код | Тест | Статус |
|----|----------|-----|------|--------|
| AC8 | `design.md` → Goals: фиксированное (не зависящее от N) число запросов, без поштучных `SELECT ... WHERE id = ?` | `DoctrineAssetRepository::loadRelations`, `DoctrineTaskRepository::listViewPageByUserId` | `DoctrineAssetRepositoryTest::testAssetListQueryCountIsFixedRegardlessOfAssetCount`, `DoctrineTaskRepositoryTest::testListViewPageQueryCountIsFixedRegardlessOfTaskCount` | ✅ |
| AC9 | `design.md` → Non-Goals: write-путь задачи (`save`/`syncTaskUsers`) не сломан | `TaskEntityFetcher::findForWriteById`, `DoctrineTaskRepository::save`, `TaskMapper::syncTaskUsers` | `DoctrineTaskRepositoryTest::testSavingSameTaskUsersTwiceDoesNotDuplicateRows`, `DoctrineTaskRepositoryTest::testDeletedTaskReturnsNoParticipants` | ✅ |

## Проверки

| Что | Окружение | Результат |
|-----|-----------|-----------|
| `composer cs-check` | `docker exec cln-simple-php-run composer cs-check` | OK (0 of 586 files to fix) |
| `composer phpstan` | там же | OK (No errors) |
| `php bin/phpunit` | там же | 905/905, failed: 0 (6321 assertions) |
| `ArchitectureTest` | там же: `php bin/phpunit tests/Application/ArchitectureTest.php` | OK (18 tests, 19 assertions) |
| `openspec validate batch-loading-reads --strict` | host | valid (`skip_specs: true`) |
| `git diff --check` | host | OK |

Последний прогон: **`18173303f33143c33f1938e810d80b0ef4e18003` (BASE) + staged tree `35fa7b3abad715c2caf6c40d9540fe2adfa2738d`** (до записи этого `verification.md`) — все вердикты ниже относятся к нему. Правок кода/артефактов change после прогона нет (добавлен только `verification.md`).

Падения: нет

Не запускалось: нет (Docker-контейнер `cln-simple-php-run` с `AUTO_MIGRATE=0`; PostgreSQL, Redis, RabbitMQ подняты).

## Reviewer

Вердикт: ЕСТЬ ЗАМЕЧАНИЯ (5 minor, все исправлены; major нет)

- [minor] `api/src/Infrastructure/Persistence/Doctrine/Entity/TaskUserEntity.php:26`, `.../AssetFileEntity.php:21` — неиспользуемые константы `FIELD_STATUS` и `FIELD_FILE`. Правило: чеклист reviewer — «мёртвый код» (новые константы заводятся под конкретный запрос). Исправлено: да (удалены).
- [minor] `api/src/Infrastructure/Persistence/Doctrine/Utils/DoctrineAssociationAssertUtils.php:10` — класс не используется после удаления вызовов из `AssetMapper`. Правило: чеклист reviewer — «мёртвый код»; `api/AGENTS.md:20` — AGENTS описывает целевое состояние. Исправлено: да (класс удалён, упоминание в `api/src/Infrastructure/AGENTS.md` убрано).
- [minor] `DoctrineBatchLoader.php:19`, `DoctrineBatchLoaderContext.php:19`, `AssetReadRelations.php:15` — новые имена без суффикса не отражены в таблице «Без суффикса» `api/AGENTS.md:132-137`. Правило: `api/src/Infrastructure/AGENTS.md:292` — «Именование классов — `api/AGENTS.md`». Исправлено: да (добавлено семейство «Batch-загрузка связей и read-relations»).
- [minor] `api/tests/AGENTS.md:89` — перечень применений `SqlQueryCaptureTrait` устарел. Правило: `api/tests/AGENTS.md:89`. Исправлено: да (добавлены `DoctrineBatchLoaderTest`, `DoctrineAssetRepositoryTest`, `DoctrineTaskRepositoryTest` и назначение — проверка числа SQL-запросов).
- [minor] `openspec/changes/batch-loading-reads/tasks.md:23` — задача по документации в отдельной финальной группе. Правило: `openspec/config.yaml:90-91` — документация внутри фазы, отдельная группа только для кросс-фазных проверок. Исправлено: да (перенесена в фазу Infrastructure как 3.5, группа 4 — только интеграционный прогон).

Незакрытых major нет.

## Хвосты

- Нет.

## Итог

Read-гидратация связей в Infrastructure переведена на batch loading: stateless `DoctrineBatchLoader` + per-read `DoctrineBatchLoaderContext` (дедуп id, кэш промахов, переиспользование между уровнями), root-only фетчеры ассетов/задач, новые `AssetFileEntityFetcher`/`TaskUserEntityFetcher`, `AssetReadRelations` и мапперы по картам, `findForWriteById` как явное write-исключение. Fetch-join'ы ассоциаций в read-путях и `DoctrineAssociationAssertUtils` удалены; предикаты/scope/count остались в SQL. `openspec/specs/` при archive не меняются (`skip_specs: true`, наблюдаемый контракт не менялся); обновлены `api/AGENTS.md`, `api/src/Infrastructure/AGENTS.md`, `api/tests/AGENTS.md`. Прогон на текущем дереве зелёный, замечаний reviewer без исправления нет — change готов к архивации.
