# Users List Spec Delta

## MODIFIED Requirements

### Requirement: Страница списка пользователей
The API SHALL для аутентифицированного пользователя с контекстом текущего аккаунта (см. [auth](../../auth/spec.md)) возвращать на `GET /api/users` страницу только участников текущего аккаунта с конвертом `{items, total, page, perPage}`; `items` — профили в составе из [users](../spec.md); не-участники и soft-deleted пользователи не входят, `total` считает только участников аккаунта.

#### Scenario: Список пользователей
- **GIVEN** пользователь аутентифицирован; в текущем аккаунте есть участники, в другом аккаунте — другие пользователи
- **WHEN** `GET /api/users`
- **THEN** `200` со страницей; `items` — только профили участников текущего аккаунта, отсортированы по `createdAt DESC`; `total` — их число
- **Covers:** `tests/Integration/User/UserControllerTest::testListUsersReturnsOk`, `tests/Application/UseCase/User/Query/UserListQueryUseCaseTest::testReturnsMappedUsers`, `testPaginatesByCreatedAtDesc`
