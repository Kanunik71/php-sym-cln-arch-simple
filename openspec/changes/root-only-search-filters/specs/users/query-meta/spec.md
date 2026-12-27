# Spec Delta

## MODIFIED Requirements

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
