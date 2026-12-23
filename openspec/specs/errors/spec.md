# Errors Specification

## Purpose

Сквозной формат ошибок API: JSON-конверт с `codeId`, маппинг ошибок без собственного кода и реакция на некорректный ввод (невалидный JSON, невалидный идентификатор в пути). Перечень кодов, которые отдаёт каждый домен, — в `## Notes` спеки этого домена.

## Requirements

### Requirement: Формат ошибки приложения

The API SHALL возвращать ошибки приложения как JSON-объект `{"error": "<human readable>", "codeId": "<CODE>"}`: оба поля обязательны, `codeId` — строковый код из перечня, зафиксированного в спеке домена, к которому относится ошибка. HTTP-статус задаёт приложение независимо от `codeId`.

#### Scenario: Форма тела ошибки

- **GIVEN** запрос завершается ошибкой приложения
- **WHEN** клиент читает ответ
- **THEN** тело — JSON с полями `error` (непустая строка) и `codeId` (строка из перечня домена)

### Requirement: Ошибки без собственного кода

The API SHALL подставлять `codeId` для ошибок, которые приложение не оформило как `{"error", "codeId"}`: ответ `401` без кода SHALL переписываться в `codeId = INVALID_CREDENTIALS`; ошибка разбора запроса SHALL давать `400` с `codeId = VALIDATION_ERROR`; необработанное исключение, не связанное с входом клиента, SHALL давать `500` с `codeId = VALIDATION_ERROR`, причём в prod текст исключения в ответ не попадает.

#### Scenario: Запрос не разбирается

- **GIVEN** тело или query-параметры не разбираются (битый JSON, неверный тип поля, отсутствует обязательное поле, невалидный UUID в теле, неизвестное значение enum, неверная форма `page`/`perPage`/`sort`/`filter`)
- **WHEN** клиент читает ответ
- **THEN** `400` с `codeId = VALIDATION_ERROR`

#### Scenario: Необработанное исключение

- **GIVEN** обработка запроса падает с исключением без собственного кода
- **WHEN** клиент читает ответ
- **THEN** в prod — `500` с `codeId = VALIDATION_ERROR` без текста исключения

#### Scenario: Сбой на сервере не выдаётся за ошибку клиента

- **GIVEN** запрос корректен, но обработка падает на внутренней операции, не связанной с входом клиента (например, данные из хранилища не соответствуют формату)
- **WHEN** клиент читает ответ
- **THEN** в prod — `500` с `codeId = VALIDATION_ERROR` без текста исключения

#### Scenario: Отказ аутентификации без кода

- **GIVEN** JWT отсутствует или невалиден
- **WHEN** запрос на защищённый `/api/*`
- **THEN** `401` с `codeId = INVALID_CREDENTIALS`

### Requirement: Роль отказа определяет статус

The API SHALL отдавать статус по характеру отказа: запрос, который не разбирается, — `400`; разобранный запрос, нарушающий правило, — `422`; отсутствие ресурса из маршрута — `404`; отсутствие доступа к запрошенному ресурсу (цели операции) — `403`; отсутствие или недоступность вложенной ссылки из тела — `422`; конфликт состояния — `409`; отказ аутентификации — `401`. `codeId` SHALL браться из ошибки и не меняться вместе со статусом: одинаковый код у разных статусов допустим. Контроллер SHALL NOT переводить исключения в статусы; всё прочее SHALL давать `500` (в prod текст маскируется).

#### Scenario: Ресурс маршрута не существует

- **GIVEN** `{id}` маршрута не соответствует существующей сущности
- **WHEN** клиент запрашивает ресурс
- **THEN** `404` с `codeId` отсутствующей сущности (`ASSET_NOT_FOUND`, `TASK_NOT_FOUND`, …)
- **Covers:** `tests/Integration/Asset/AssetControllerTest::testGetUnknownAssetReturnsNotFound`, `tests/Integration/Task/TaskControllerTest::testGetUnknownTaskReturnsNotFound`

#### Scenario: Ссылка из тела на несуществующую сущность

- **GIVEN** тело запроса ссылается на несуществующий идентификатор (`taskIds`, `imageFileIds`, `parentId`, `avatarFileId`)
- **WHEN** запрос обрабатывается
- **THEN** `422` с `codeId` отсутствующей сущности (`TASK_NOT_FOUND`, `FILE_NOT_FOUND`)
- **Covers:** `tests/Integration/Task/TaskControllerTest::testCreateChildTaskWithUnknownParentReturnsUnprocessableEntity`, `tests/Integration/Asset/AssetControllerTest::testCreateAssetWithUnknownTaskReturnsUnprocessableEntity`

#### Scenario: Значение поля не проходит валидацию

- **GIVEN** запрос разобран, но значение поля нарушает правило (длина, формат, диапазон, cross-field требование)
- **WHEN** запрос обрабатывается
- **THEN** `422` с `codeId = VALIDATION_ERROR`

#### Scenario: Запрошенный ресурс существует, но недоступен

- **GIVEN** ресурс, к которому адресуется операция (id из маршрута или параметр `execute`), существует, но не принадлежит пользователю или операция над ним запрещена
- **WHEN** клиент выполняет операцию над этим ресурсом
- **THEN** `403` с `codeId = UNAUTHORIZED_*`

#### Scenario: Вложенная ссылка из тела недоступна или непригодна

- **GIVEN** тело запроса ссылается на существующий ресурс, который пользователю недоступен или не может быть привязан (чужой файл в `imageFileIds`/`avatarFileId`, недоступная задача в `taskIds`)
- **WHEN** запрос обрабатывается
- **THEN** `422` с доменным `codeId` (`UNAUTHORIZED_FILE_ACCESS`, `UNAUTHORIZED_TASK_ACCESS`), не `403`

### Requirement: Невалидный JSON

The API SHALL возвращать `400` с `codeId = VALIDATION_ERROR`, если тело `POST`/`PUT`/`PATCH` не разбирается как JSON.

#### Scenario: Битый JSON в теле

- **GIVEN** тело запроса не является валидным JSON
- **WHEN** `POST`/`PUT`/`PATCH`
- **THEN** `400` с `codeId = VALIDATION_ERROR`

### Requirement: Идентификатор в пути

The API SHALL принимать в path-параметре `{id}` 36-символьную строку из hex-символов и дефисов; строка, не удовлетворяющая этому виду, SHALL давать `404` (маршрут не совпадает); строка вида 36 hex-символов, не разбираемая как UUID, SHALL давать `422` с `codeId = VALIDATION_ERROR` и текстом `Invalid UUID.`.

#### Scenario: Идентификатор не по формату маршрута

- **GIVEN** в `{id}` передана строка, не совпадающая с 36 hex-символами и дефисами
- **WHEN** клиент запрашивает ресурс по этому идентификатору
- **THEN** `404` (маршрут не совпал)
- **Covers:** `tests/Integration/Platform/PathIdentifierTest::testRejectsIdentifierNotMatchingRouteFormat`

#### Scenario: Идентификатор не разбирается как UUID

- **GIVEN** в `{id}` передана 36-символьная hex-строка без корректного расположения дефисов
- **WHEN** клиент запрашивает ресурс по этому идентификатору
- **THEN** `422` с `codeId = VALIDATION_ERROR` и текстом `Invalid UUID.`
- **Covers:** `tests/Integration/Platform/PathIdentifierTest::testRejectsIdentifierNotParsableAsUuid`

## Notes

- Источники: `api/src/Presentation/Controller/BaseController.php`, `api/src/Presentation/Http/ApiExceptionSubscriber.php`, `api/src/Infrastructure/Security/JwtAuthenticationFailureSubscriber.php`, `api/src/Application/Model/Http/ErrorResponseModel.php`, `api/src/Application/Exception/**`, `api/tests/Presentation/Http/ApiExceptionSubscriberTest.php`, `api/tests/Infrastructure/Security/JwtAuthenticationFailureSubscriberTest.php`.
- Перечень `codeId` намеренно не дублируется здесь: каждый домен перечисляет свои коды в `## Notes` своей спеки (например, [tasks](../tasks/spec.md), [files](../files/spec.md), [assets](../assets/spec.md)).
- Статус различает разбор и валидацию: `400` — запрос не разбирается (JSON, тип/обязательность поля, формат UUID в теле, query-параметры), `422` — разобранный запрос нарушает правило (включая path-id, не разбираемый как UUID). `InvalidArgumentException` из wire нормализуется в `MalformedRequestException` на границе `BaseController::parse`; серверные `InvalidArgumentException`/`LogicException` дают `500`.
- Доменная ошибка конкретного use case (например, недопустимый переход статуса задачи) описана в спеке этого use case, а не здесь.
