# Spec Delta

## MODIFIED Requirements

### Requirement: Параметры выборки

The API SHALL поддерживать на листинговых эндпоинтах query-параметры `page` (≥ 1, по умолчанию 1), `perPage` (1..100, по умолчанию 20) и `sort` в форме `field` (по возрастанию) или `-field` (по убыванию); сортируемые поля — только собственные поля ресурса (колонки корневой таблицы агрегата), дефолтное поле и направление сортировки задаются use-case'ом, неизвестное поле сортировки SHALL давать `400` с `codeId = VALIDATION_ERROR`.

#### Scenario: Пагинация и сортировка

- **GIVEN** есть данные
- **WHEN** `GET /api/users/query?page=2&perPage=50&sort=-createdAt`
- **THEN** `200` и страница со смещением `(page-1)*perPage`, отсортированная по `createdAt` по убыванию

#### Scenario: Неизвестное поле сортировки

- **GIVEN** в `sort` передано поле вне списка use-case'а (например, поле связи)
- **WHEN** листинговый запрос
- **THEN** `400` с `codeId = VALIDATION_ERROR`
- **Covers:** `tests/Application/Model/User/UserSearchModelTest::testFromArrayRejectsUnknownSortField`, `tests/Application/UseCase/User/Query/UserSearchQueryUseCaseTest::testRejectsInvalidSortField`, `tests/Integration/User/UserControllerTest::testQueryRejectsUnknownSortFieldReturnsBadRequest`

### Requirement: Фильтры

The API SHALL принимать фильтры в форме `filter[field][op]=value` (ровно один оператор на поле) только по собственным полям ресурса — колонкам корневой таблицы его агрегата; поля связей в фильтр не входят. `like` SHALL оборачиваться в `%value%`, `in` SHALL требовать непустого списка; пустой `in`, неизвестное поле фильтра, поле связи и недопустимый оператор SHALL давать `400` с `codeId = VALIDATION_ERROR`.

#### Scenario: Фильтр применён

- **GIVEN** `filter[email][eq]=a@b.c`
- **WHEN** поисковый запрос
- **THEN** `200` и `items` только с совпадающими элементами, `total` — число совпадений

#### Scenario: Фильтр отклонён

- **GIVEN** пустой `in` или недопустимый оператор/поле
- **WHEN** поисковый запрос
- **THEN** `400` с `codeId = VALIDATION_ERROR`
- **Covers:** `tests/Integration/User/UserControllerTest::testQueryInvalidFilterReturnsBadRequest`

#### Scenario: Поле связи не фильтруется

- **GIVEN** в `filter` передано поле связи (например, `taskId` в поиске пользователей)
- **WHEN** поисковый запрос
- **THEN** `400` с `codeId = VALIDATION_ERROR`
- **Covers:** `tests/Application/Model/User/UserSearchModelTest::testFromArrayRejectsTaskIdFilter`, `tests/Integration/User/UserControllerTest::testQueryRejectsTaskIdFilterReturnsBadRequest`
