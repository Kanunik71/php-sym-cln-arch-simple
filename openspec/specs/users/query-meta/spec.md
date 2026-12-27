# Users Query Meta Specification

## Purpose

Мета-описание поиска пользователей: `GET /api/users/query/meta` отдаёт whitelist поддерживаемых полей, операторов, сортировки и пагинации — без самих данных.

## Requirements

### Requirement: Мета-описание поиска
The API SHALL для аутентифицированного пользователя (см. [auth](../../auth/spec.md)) возвращать на `GET /api/users/query/meta` код `200` с whitelist поддерживаемых фильтров только по собственным полям пользователя и операторов: `filters` (`{field, type, operators}[]`), `sortFields`, `sortDirections`, `defaultSort`, `pagination`; поле связи (включая `taskId`) в `filters` отсутствует.

#### Scenario: Получение мета-описания
- **GIVEN** пользователь аутентифицирован
- **WHEN** `GET /api/users/query/meta`
- **THEN** `200` с `filters`, `sortFields`, `sortDirections`, `defaultSort`, `pagination`
- **Covers:** `tests/Integration/User/UserControllerTest::testQueryMetaReturnsOk`, `tests/Application/UseCase/User/Query/UserSearchMetaQueryUseCaseTest::testReturnsSearchUsersQueryMeta`

#### Scenario: Фильтры без полей связей
- **GIVEN** пользователь аутентифицирован
- **WHEN** `GET /api/users/query/meta`
- **THEN** `200`, `filters[].field` содержит только `email`, `fname`, `lname`, `city`, `createdAt`; `taskId` отсутствует
- **Covers:** `tests/Application/UseCase/User/Query/UserSearchMetaQueryUseCaseTest::testReturnsSearchUsersQueryMeta`, `tests/Integration/User/UserControllerTest::testQueryMetaReturnsOk`

### Requirement: Структура мета-описания поиска
The API SHALL отдавать мета-описание поиска как JSON-объект, где `filters` — массив объектов `{field, type, operators}` (поле, тип `string`|`dateTime`, список допустимых операторов), `sortFields` — массив имён сортируемых полей, `sortDirections` — массив `asc`/`desc`, `defaultSort` — объект `{field, direction}`, `pagination` — объект `{defaultPage, defaultPerPage, maxPerPage}`.

#### Scenario: Вложенная структура мета-описания
- **GIVEN** пользователь аутентифицирован
- **WHEN** `GET /api/users/query/meta`
- **THEN** `filters[]` содержит `field`, `type` и непустой `operators`; `defaultSort` содержит `field` и `direction`; `pagination` содержит `defaultPage`, `defaultPerPage`, `maxPerPage`
- **Covers:** `tests/Application/UseCase/User/Query/UserSearchMetaQueryUseCaseTest::testReturnsSearchUsersQueryMeta`

## Notes

- Фильтруемые поля: `email`, `fname`, `lname`, `city`, `createdAt`; сортируемые — `email`, `fname`, `lname`, `city`, `createdAt`.
- Типы полей: `string` (кроме `createdAt` — `dateTime`); поля связей в `filters` отсутствуют.
- Мета-дефолты: `defaultPage` 1, `defaultPerPage` 20, `maxPerPage` 100; `sortDirections` — `asc`, `desc`; `defaultSort` — `createdAt desc`.
- Поиск и применение фильтров — в разделе [query](../query/spec.md).
