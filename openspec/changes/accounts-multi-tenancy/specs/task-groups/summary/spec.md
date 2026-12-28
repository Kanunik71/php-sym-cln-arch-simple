# Task Groups Summary Spec Delta

## MODIFIED Requirements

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
The API SHALL отдавать сводку групп аккаунта из кеша с TTL 60 секунд; ключ — `task_group.summaries.{accountId}`; при промахе сводка вычисляется обходом групп аккаунта и сохраняется под этим ключом; после пересчёта состава групп аккаунта сбрасывается кеш этого аккаунта, кеши других аккаунтов не затрагиваются.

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
- **Covers:** `tests/Application/Cache/TaskGroup/TaskGroupSummaryCacheTest::testInvalidateDropsCachedValue`

#### Scenario: Изоляция кеша аккаунтов
- **GIVEN** в кеше сохранены сводки двух аккаунтов
- **WHEN** пользователь запрашивает сводку своего аккаунта
- **THEN** возвращается только сводка его аккаунта
