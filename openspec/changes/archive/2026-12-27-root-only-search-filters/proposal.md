# Proposal

**Задача**: Зафиксировать границу универсального поиска: `filter[field][op]` и сортировка фильтруют только по полям корневой таблицы агрегата и никогда не джойнят связи; `taskId` убрать из `GET /api/users/query` и меты без нового эндпоинта — просто урезать текущие возможности; денормализация/проекция и Elasticsearch — вне scope.
**Риск**: высокий

## Why

Единственный межтабличный фильтр `taskId` уже сломал единообразие поиска: поле прикидывается строковым фильтром, путь в карте бросает `LogicException`, апплаер делает `innerJoin` + `DISTINCT`, count считается как `COUNT(DISTINCT id)`, UUID-формат проверяется в Infrastructure. Каждый следующий фильтр связи добавит ещё один особый апплаер, join и `COUNT(DISTINCT)`, а на масштабе ~10⁶ строк это дорого и лишает whitelist/metа-контракт свойства «поле — колонка корня».

Сейчас поиск с фильтрами реализован только у пользователей, поэтому границу дешевле всего зафиксировать до появления новых доменов.

## What Changes

- **BREAKING** `GET /api/users/query`: из whitelist фильтров и `GET /api/users/query/meta` удаляется `taskId`; `filter[taskId][...]` даёт `400 VALIDATION_ERROR`. Замена (отдельный эндпоинт/выборка пользователей задачи) не делается.
- Правило поиска: generic-фильтры и сортировка — только по собственным полям корня агрегата (поле = колонка корневой таблицы); criteria applier не делает join и не добавляет `DISTINCT`; связи выражаются отдельной формой запроса, а не полем фильтра.
- `total` считается по тем же root-фильтрам без `DISTINCT` (для пользователей — `COUNT(u.id)`).
- Упрощение кода: из enum поля уходит `TaskId`, из карты — исключение, из criteria applier — особый апплаер и ветка `match`, `UserTaskIdFilterApplier` удаляется.
- Правило фиксируется в `api/src/Application/AGENTS.md` и `api/src/Infrastructure/AGENTS.md`; поведение — в спеках `query`, `users/query`, `users/query-meta`.
- Тесты: `taskId` отклоняется как неизвестное поле фильтра (model + HTTP), его нет в мете; удаляется тест фильтра по задаче.

**Вне scope:** новый эндпоинт или use case выборки пользователей задачи; денормализация/проекция `user_search`; Elasticsearch; оптимизация `like`/сортировки/пагинации (`pg_trgm`, tie-breaker по `id`); другие связи и домены.

## Capabilities

### New Capabilities

Нет.

### Modified Capabilities

- `query`: фильтры и сортировка листинга применяются только к собственным полям ресурса; поле связи/неизвестное поле отклоняется `400 VALIDATION_ERROR`.
- `users/query`: `taskId` исключён из фильтруемых полей поиска пользователей, сценарий `400 VALIDATION_ERROR`; `total` — отдельный count по тем же фильтрам без `DISTINCT`.
- `users/query-meta`: `filters` содержит только root-поля пользователя, без `taskId`.

## Impact

Application: `UserFilterFieldEnum`, `UserFilterCriterionModel`, тесты поиска и меты. Infrastructure: `UserListCriteriaApplier`, `UserFilterFieldDoctrineMap`, `DoctrineUserRepository::search`, удаление `UserTaskIdFilterApplier`. Presentation: код не меняется, добавляются интеграционные проверки. Миграций БД, изменений async-сообщений и security нет.
