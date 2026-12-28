# Users Query Spec Delta

## MODIFIED Requirements

### Requirement: Поиск с фильтрами и сортировкой
The API SHALL для аутентифицированного пользователя с контекстом текущего аккаунта поддерживать `GET /api/users/query` с пагинацией (`page` ≥ 1, `perPage` 1..100) и сортировкой (`field` asc / `-field` desc, дефолт `createdAt desc`) только среди участников текущего аккаунта; ответ — страница `{items, total, page, perPage}`, `total` — число совпадений среди участников аккаунта.

#### Scenario: Фильтр и сортировка
- **GIVEN** есть участники текущего аккаунта и пользователи других аккаунтов
- **WHEN** `GET /api/users/query?filter[email][eq]=...&sort=-createdAt&page=1&perPage=20`
- **THEN** `200`, страница с отфильтрованными и отсортированными `items` только среди участников текущего аккаунта
- **Covers:** `tests/Application/UseCase/User/Query/UserSearchQueryUseCaseTest::testReturnsMappedPage`, `testFilterByEmail`, `testSortByEmail`, `testPagination`, `tests/Integration/User/UserControllerTest::testQueryUsersReturnsOk`
