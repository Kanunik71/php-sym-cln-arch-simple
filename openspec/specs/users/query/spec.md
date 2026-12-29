# Users Query Specification

## Purpose

Поиск пользователей с фильтрами, сортировкой и пагинацией: `GET /api/users/query` отдаёт страницу с конвертом `{items, total, page, perPage}` (конверт — в [query](../../query/spec.md)), `GET /api/users/query/meta` — описание поддерживаемых полей, операторов и сортировки.

## Requirements

### Requirement: Поиск с фильтрами и сортировкой
The API SHALL для аутентифицированного пользователя с контекстом текущего аккаунта поддерживать `GET /api/users/query` с пагинацией (`page` ≥ 1, `perPage` 1..100) и сортировкой (`field` asc / `-field` desc, дефолт `createdAt desc`) только среди участников текущего аккаунта; ответ — страница `{items, total, page, perPage}`, `total` — число совпадений среди участников аккаунта.

#### Scenario: Фильтр и сортировка
- **GIVEN** есть участники текущего аккаунта и пользователи других аккаунтов
- **WHEN** `GET /api/users/query?filter[email][eq]=...&sort=-createdAt&page=1&perPage=20`
- **THEN** `200`, страница с отфильтрованными и отсортированными `items` только среди участников текущего аккаунта
- **Covers:** `tests/Application/UseCase/User/Query/UserSearchQueryUseCaseTest::testReturnsMappedPage`, `testFilterByEmail`, `testSortByEmail`, `testPagination`, `tests/Integration/User/UserControllerTest::testQueryUsersReturnsOk`

### Requirement: Фильтруемые поля поиска пользователей
The API SHALL поддерживать в `GET /api/users/query` фильтры только по собственным полям пользователя: `email`, `fname`, `lname`, `city` (eq/ne/like/in/isNull/isNotNull), `createdAt` (eq/ne/gt/gte/lt/lte/isNull/isNotNull). Поле `taskId` в фильтрах SHALL отклоняться с `400` и `codeId = VALIDATION_ERROR`.

#### Scenario: Один оператор на поле
- **GIVEN** в фильтре указано поле
- **WHEN** поле содержит не ровно один оператор
- **THEN** `400` с `codeId = VALIDATION_ERROR`
- **Covers:** `tests/Application/Model/User/UserSearchModelTest::testFromArrayRejectsMultipleOperatorsForOneField`

#### Scenario: Подсчёт total
- **GIVEN** применены фильтры
- **WHEN** считается `total` страницы
- **THEN** `total` — отдельный count-запрос по тем же фильтрам (число совпадений)

#### Scenario: Фильтр по задаче отклонён
- **GIVEN** в фильтре указано поле `taskId`
- **WHEN** `GET /api/users/query?filter[taskId][eq]=<uuid>`
- **THEN** `400` с `codeId = VALIDATION_ERROR`
- **Covers:** `tests/Application/Model/User/UserSearchModelTest::testFromArrayRejectsTaskIdFilter`, `tests/Integration/User/UserControllerTest::testQueryRejectsTaskIdFilterReturnsBadRequest`

## Notes

- `like` без `%`/`_` оборачивается в `%value%`; `in` требует непустой массив; неизвестное поле фильтра (включая поле связи) или поле сортировки — `400 VALIDATION_ERROR`.
- Фильтруемые и сортируемые поля — только собственные поля пользователя (колонки `users`); поля связей в фильтр и сортировку не входят.
- Мета-описание поиска (`GET /api/users/query/meta`) — в разделе [query-meta](../query-meta/spec.md).
- Сортируемые поля: `email`, `fname`, `lname`, `city`, `createdAt`; фильтруемые — в требовании «Фильтруемые поля поиска пользователей».
- Поиск ограничен участниками текущего аккаунта (EXISTS по `account_users`), `total` считается по тому же scope.
