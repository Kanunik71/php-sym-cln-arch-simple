# Spec Delta

## MODIFIED Requirements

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
