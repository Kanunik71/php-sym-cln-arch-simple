# Task Groups Summary Specification

## Purpose

Сводка по группам задач с счётчиками статусов: состав сводки, счётчики по четырём статусам, поведение пустой группы.

## Requirements

### Requirement: Сводка по группам
The API SHALL на `GET /api/task-groups/summary` возвращать `200` список всех групп текущего аккаунта (свежие сверху) с `taskStatusCounts` (`{initial, active, canceled, finished}`) для каждой; пустая группа — все нули. Сводка не ограничена владельцем внутри аккаунта, не включает группы других аккаунтов и не поддерживает пагинацию.

#### Scenario: Счётчики статусов
- **GIVEN** группы с задачами разных статусов в текущем аккаунте
- **WHEN** `GET /api/task-groups/summary`
- **THEN** `200`, для каждой группы корректные счётчики по четырём статусам
- **Covers:** `testSummaryReturnsOk`, `TaskGroupSummarizeQueryUseCaseTest::testReturnsStatusCountsPerGroup`

#### Scenario: Состав сводки
- **GIVEN** существуют группы разных владельцев в текущем аккаунте и группы других аккаунтов
- **WHEN** `GET /api/task-groups/summary`
- **THEN** `200`, список содержит все группы текущего аккаунта независимо от владельца и не содержит групп других аккаунтов; счётчики задач каждой группы соответствуют её составу

#### Scenario: Каждая группа встречается один раз
- **GIVEN** в таблице групп больше, чем помещается в один батч обхода
- **WHEN** `GET /api/task-groups/summary`
- **THEN** каждая группа текущего аккаунта присутствует в ответе ровно один раз, без пропусков и повторов
- **Covers:** `tests/Application/UseCase/TaskGroup/Query/TaskGroupSummarizeKeysetTest::testWalksEveryGroupWithoutDuplicates`

#### Scenario: Порядок сводки
- **GIVEN** создано несколько групп подряд
- **WHEN** `GET /api/task-groups/summary`
- **THEN** группы перечислены свежими сверху — по убыванию времени создания
- **Covers:** `tests/Application/UseCase/TaskGroup/Query/TaskGroupSummarizeKeysetTest::testReturnsGroupsNewestFirst`

### Requirement: Кеш сводки
The API SHALL отдавать сводку групп аккаунта из кеша с TTL 60 секунд; ключ — `task_group.summaries.{accountId}`; при промахе сводка вычисляется обходом групп аккаунта и сохраняется под этим ключом; после создания/удаления группы, привязки/отвязки задачи и пересчёта статусов групп аккаунта кеш этого аккаунта сбрасывается, кеши других аккаунтов не затрагиваются.

#### Scenario: Промах кеша
- **GIVEN** кеш сводки аккаунта пуст
- **WHEN** запрашивается сводка групп
- **THEN** сводка вычисляется обходом групп аккаунта, сохраняется в кеш и возвращается клиенту
- **Covers:** `tests/Application/Cache/TaskGroup/TaskGroupSummaryCacheTest::testLoadsThroughCacheOnMiss`

#### Scenario: Попадание в кеш
- **GIVEN** сводка уже сохранена в кеше
- **WHEN** запрашивается сводка групп
- **THEN** клиенту возвращается сохранённая сводка, обход БД не выполняется
- **Covers:** `tests/Application/Cache/TaskGroup/TaskGroupSummaryCacheTest::testServesCachedValueWithoutCallingLoader`

#### Scenario: Сброс кеша
- **GIVEN** сводка сохранена в кеше
- **WHEN** пересчитывается состав групп аккаунта
- **THEN** кеш сводки этого аккаунта сбрасывается, другой аккаунт не затронут, следующий запрос считает сводку заново
- **Covers:** `tests/Application/Cache/TaskGroup/TaskGroupSummaryCacheTest::testInvalidateDropsCachedValue`, `tests/Application/UseCase/TaskGroup/Query/TaskGroupSummarizeQueryUseCaseTest::testRecalculationInvalidatesCacheEvenWhenNoGroupsFound`

#### Scenario: Изоляция кеша аккаунтов
- **GIVEN** в кеше сохранены сводки двух аккаунтов
- **WHEN** пользователь запрашивает сводку своего аккаунта
- **THEN** возвращается только сводка его аккаунта

## Notes

- Состав группы — в [task-groups](../spec.md); права на изменение — в [access](../access/spec.md); общие правила выборки — в [query](../../query/spec.md).
- Реализация: сводка обходит все группы keyset-курсором по идентификатору (`id < cursor`, порядок по убыванию) и обрабатывает батчи по 1000 по мере чтения — стоимость обхода линейна по числу групп, а вся коллекция не загружается в память. Сортировка выполняется базой данных.
- Сводка отдаётся из кеша: `Application/Cache/TaskGroup/TaskGroupSummaryCache.php` владеет ключом `task_group.summaries.{accountId}` и TTL (60 с), загрузчик (обход БД) передаёт вызывающий. Кеш аккаунта инвалидируется после commit в `TaskGroupCreateUseCase`, `TaskGroupDeleteUseCase`, `TaskGroupAttachTaskUseCase`, `TaskGroupRemoveTaskUseCase` и после `TaskGroupRecalculationUseCase` (включая пустой список групп); кеши других аккаунтов не затрагиваются. До инвалидации или истечения TTL сводка может оставаться устаревшей.
- Сводка — единственный эндпоинт, чей контракт требует всех групп; остальные листинги пагинированы (см. [query](../../query/spec.md)).
- Источники: `api/src/Presentation/Controller/TaskGroup/TaskGroupController.php`, `api/src/Application/UseCase/TaskGroup/Query/TaskGroupSummarizeQueryUseCase.php`, `api/src/Application/Cache/TaskGroup/TaskGroupSummaryCache.php`, `api/src/Application/Port/TaskGroup/TaskGroupRepositoryInterface.php`, `api/src/Application/Utils/Collection/BatchUtils.php`, `api/tests/Application/UseCase/TaskGroup/Query/TaskGroupSummarizeQueryUseCaseTest.php`, `api/tests/Application/UseCase/TaskGroup/Query/TaskGroupSummarizeKeysetTest.php`, `api/tests/Application/Cache/TaskGroup/TaskGroupSummaryCacheTest.php`.
