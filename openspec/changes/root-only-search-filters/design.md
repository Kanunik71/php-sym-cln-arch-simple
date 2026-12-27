# Design

## Context

См. `proposal.md` → Why. Текущее состояние поиска пользователей:

- `UserFilterFieldEnum` (`api/src/Application/Enum/User/UserFilterFieldEnum.php`) — whitelist фильтруемых полей: `email`, `fname`, `lname`, `city`, `createdAt`, `taskId`; у `taskId` свои операторы `eq`/`in`.
- `UserFilterCriterionModel` (`api/src/Application/Model/User/UserFilterCriterionModel.php`) — criteria-модель с веткой `match ($field) { default => … }` под «entity-specific» фильтры.
- `UserFilterFieldDoctrineMap` (`api/src/Infrastructure/Persistence/Doctrine/Query/User/UserFilterFieldDoctrineMap.php`) — путь поле → DQL; для `TaskId` бросает `LogicException`.
- `UserListCriteriaApplier` (`.../Query/User/UserListCriteriaApplier.php`) — особой веткой вызывает `UserTaskIdFilterApplier` (`.../Query/User/UserTaskIdFilterApplier.php`), который делает `innerJoin u.taskUsers` + `DISTINCT` и принимает только `StringFilterModel`.
- `DoctrineUserRepository::search()` (`.../Repository/DoctrineUserRepository.php`) применяет criteria к основному и count-запросу; count — `COUNT(DISTINCT u.id)`.
- `UserSearchMetaQueryUseCase` строит мету из `UserFilterFieldEnum::cases()`, поэтому `taskId` попадает в `GET /api/users/query/meta`.

Правила слоёв: `api/AGENTS.md` (слои и суффиксы), `api/src/Application/AGENTS.md` → «Model» и «Port» (criteria-модели, whitelist, поиск принимает Application Model), `api/src/Infrastructure/AGENTS.md` → «Persistence» (`*FilterFieldEnum` / `*SortFieldEnum` / `*DoctrineMap`, DQL-константы `FIELD_*`), `api/tests/AGENTS.md` → «Application UseCase и Service» / «Integration».

## Goals / Non-Goals

**Goals:**
- Зафиксировать и применить границу: generic-фильтры и сортировка — только собственные поля корня агрегата (колонки корневой таблицы); criteria applier не джойнит и не добавляет `DISTINCT`.
- Убрать `taskId` из `/api/users/query` и меты; `filter[taskId][…]` → `400 VALIDATION_ERROR`.
- Сделать `UserFilterFieldEnum` / `UserFilterFieldDoctrineMap` тотальными (каждый case → колонка корня), удалить особый апплаер и пустую ветку расширения criteria-модели.
- Зафиксировать правило в AGENTS и спеках; обновить/добавить тесты.

**Non-Goals:**
- Новый эндпоинт/use case/метод порта для выборки пользователей задачи (замена не делается — осознанно урезаем возможности).
- Денормализация, read-проекция `user_search`, GIN/`pg_trgm`, Elasticsearch.
- Оптимизация пагинации/сортировки (tie-breaker по `id`), другие домены и связи.
- Изменения схемы БД, async/outbox, кэша, security.

## Decisions

### Правило поиска (Application → Port → Infrastructure)

- **Whitelist = root columns.** `*FilterFieldEnum` / `*SortFieldEnum` (Application, `Model`-роль) перечисляют только собственные поля агрегата; один case — одна колонка корневой таблицы. Поля связей в whitelist не входят и в мете не появляются.
- **Criteria applier не джойнит.** `*CriteriaApplier` в Infrastructure применяет только `*FilterFieldDoctrineMap` путь к корневому алиасу; никаких `JOIN`, `DISTINCT`, подзапросов за связями. Count-запрос — `COUNT(<root.id>)` с тем же WHERE (без `DISTINCT`).
- **Связь — отдельная форма запроса.** Если понадобится выборка по связи, это отдельный Query use case + метод `*RepositoryInterface` (например, `searchByTaskId(...)`), внутри которого явный запрос с `EXISTS` semi-join по `task_users`; связь задаётся scope'ом (path/параметр метода), а не полем `filter`. В этот change не входит — только правило.
- **Денормализация/ES — отдельная read-модель.** При требовании комбинированного поиска по связи и root-полям сначала проекция в PostgreSQL (отдельная таблица, обновление в транзакции или через outbox + backfill/reconcile), Elasticsearch — только при полнотексте/фасетах/масштабе. В этот change не входит.

Альтернативы:
- Оставить `taskId` в generic-фильтре, заменив `JOIN + DISTINCT` на `EXISTS` — отклонено: связь остаётся в whitelist/мете/criteria-модели, поле не является колонкой корня, UUID-валидация утекает в Infrastructure, и следующий relation-фильтр снова потребует особого случая. `EXISTS` уместен только в явном отдельном запросе.
- Денормализовать `task_ids` в `users` или завести проекцию `user_search` — отклонено сейчас: без `taskId` комбинированный сценарий не заявлен, а проекция тянет синхронизацию, backfill и сверку дрейфа.
- Elasticsearch — отклонено: нет драйвера возможностей (полнотекст/релевантность/фасеты), а операционная цена (вторая система, sync-lag, reindex) несоразмерна.

### Application

Роли по `api/src/Application/AGENTS.md` → «Model» / «Port»; новых UseCase/Service/Port/Policy не появляется.

- `api/src/Application/Enum/User/UserFilterFieldEnum.php` (Enum): удалить case `TaskId`; `type()` остаётся (`CreatedAt` → `DateTime`, остальные → `String`); `operators()` сводится к `$this->type()->operators()`. Мета автоматически теряет `taskId`, т.к. строится из `cases()`.
- `api/src/Application/Model/User/UserFilterCriterionModel.php` (Model, criteria): убрать `match ($field)` с комментарием «Entity-specific filters»; фильтр строится как `$field->type()->fromOperatorMap($operatorMap, $fieldName)`.
- `UserSearchModel::fromArray()` валидирует `sort` по `UserSortFieldEnum::values()` через `SortFieldUtils::assertAllowed()` внутри разбора запроса: неизвестное поле сортировки (включая поле связи `taskId`) даёт `InvalidArgumentException` в `parse()` → `400 VALIDATION_ERROR`. `UserSearchQueryUseCase` сохраняет проверку как защиту прямых вызовов use case.
- `UserSearchQueryUseCase`, `UserSearchMetaQueryUseCase` не меняются. Неизвестное поле `taskId` отсекается в `FilterFieldUtils::isAllowed()` (`InvalidArgumentException`), `BaseController::parse()` нормализует в `400 VALIDATION_ERROR` — как для любого неизвестного поля фильтра.
- `api/src/Application/AGENTS.md`: зафиксировать правило поиска (раздел «Model» / абзац про criteria и «Port»): generic-критерии и сортировка — только собственные поля корня; связь — отдельный query shape, не поле фильтра; денормализация/ES — отдельная read-модель.

### Infrastructure

Роли по `api/src/Infrastructure/AGENTS.md` → «Persistence»; DQL-пути — через `*Entity::FIELD_*`.

- Удалить `api/src/Infrastructure/Persistence/Doctrine/Query/User/UserTaskIdFilterApplier.php`.
- `UserListCriteriaApplier`: убрать зависимость `UserTaskIdFilterApplier` и `match`; для каждого критерия — `$this->filters->apply($qb, UserFilterFieldDoctrineMap::path($item->field, $alias), $item->field->value, $item->filter)`.
- `UserFilterFieldDoctrineMap`: удалить ветку `TaskId` и `LogicException`; `match` покрывает все case enum.
- `DoctrineUserRepository::search()`: count-запрос — `COUNT(u.id)` (без `DISTINCT`), criteria applier тот же; основной запрос без join/distinct, сортировка и пагинация без изменений.
- `api/src/Infrastructure/AGENTS.md`: в «Persistence» рядом с правилом `*FilterFieldEnum` / `*DoctrineMap` зафиксировать: поле фильтра/сортировки — только колонка корня; criteria applier не джойнит и не делает `DISTINCT`; связь — явный запрос/метод порта (`EXISTS`), не поле generic-фильтра.
- Миграций БД нет: `task_users` и его индексы не затрагиваются. Async-сообщений и ключей кэша нет.

### Presentation

Код не меняется: `UserController::query()`/`queryMeta()` уже отдают `400`/мету через use case. Добавляются только интеграционные проверки в `api/tests/Integration/User/UserControllerTest.php`.

### Тесты и документация

- `api/tests/Application/Model/User/UserSearchModelTest.php`: заменить `testFromArrayParsesTaskIdFilter` на `testFromArrayRejectsTaskIdFilter` (`InvalidArgumentException`, сообщение `Unknown filter field "taskId"`); добавить `testFromArrayRejectsMultipleOperatorsForOneField` и `testFromArrayRejectsUnknownSortField`. В `UserSearchQueryUseCaseTest::testRejectsInvalidSortField` сохраняется проверка защиты прямого вызова use case.
- `api/tests/Application/UseCase/User/Query/UserSearchQueryUseCaseTest.php`: удалить `testFilterByTaskId`; остальные тесты (root-фильтры, сортировка, пагинация, `total`) остаются. Правило «criteria applier без join/`DISTINCT`» — документарное (AGENTS + review): отдельной механической проверки формы запроса в change нет.
- `api/tests/Application/UseCase/User/Query/UserSearchMetaQueryUseCaseTest.php`: вместо поиска `taskId` в мете проверить точный список `filters[].field` = `email`, `fname`, `lname`, `city`, `createdAt` (и отсутствие `taskId`).
- `api/tests/Integration/User/UserControllerTest.php`: добавить `testQueryRejectsTaskIdFilterReturnsBadRequest` (`GET /api/users/query?filter[taskId][eq]=<uuid>` → `400`, `codeId = VALIDATION_ERROR`) и `testQueryRejectsUnknownSortFieldReturnsBadRequest` (`?sort=taskId` → `400`); в `testQueryMetaReturnsOk` проверить отсутствие `taskId` в `filters`.
- Основные спеки: дельты переносят только требования, поэтому точечно обновить `## Notes`: в `openspec/specs/users/query-meta/spec.md` убрать `taskId`, обновить список полей и типов; в `openspec/specs/users/query/spec.md` добавить, что фильтруемые и сортируемые поля — только собственные поля пользователя (упоминаний `taskId`/`DISTINCT` в её Notes нет).

## Risks / Trade-offs

- **BREAKING для клиентов:** `filter[taskId]` и `taskId` в мете исчезают — клиенты получают `400 VALIDATION_ERROR`, возможность выбрать профили пользователей задачи через поиск пропадает. → Зафиксировано в дельтах `query`, `users/query`, `users/query-meta`; при необходимости замены — отдельный change с явным query-scoped use case (`EXISTS`).
- **Потеря функциональности без замены:** состав задачи по-прежнему виден в `users` у `GET /api/tasks/{id}` (только `userId`/`status`), но страницы профилей по задаче нет. → Осознанное решение пользователя «просто урезаем текущие возможности».
- **Правило может замедлить будущие фичи:** relation-фильтр теперь требует отдельного query shape или проекции. → Это и есть цель границы; правило записано в AGENTS, чтобы решение принималось явно.
- **Устаревшие Notes в основных спеках:** архив переносит только требования, а в `query-meta` Notes перечисляют `taskId`. → Отдельная задача на обновление Notes в apply.

## Migration Plan

Миграций БД и переноса данных нет. Раскатка — обычный релиз кода и спек; откат — revert правок. Для клиентов изменение ломающее: убрать `taskId` из запросов и меты (см. дельты спек).
