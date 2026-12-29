# Auth Register Spec Delta

## MODIFIED Requirements

### Requirement: Регистрация без аутентификации
The API SHALL создавать пользователя по `POST /api/auth/register` (`email`, `password` обязательны; `fname`/`lname`/`location.city`/`phone`/`accountName` опциональны) и возвращать `201` с данными пользователя без токенов. Email нормализуется и уникален. При переданном `accountName` в той же транзакции создаётся аккаунт (пользователь — `owner`), дефолтные настройки уведомлений и `lastAccountId`; без `accountName` пользователь создаётся без аккаунта.

#### Scenario: Успешная регистрация
- **GIVEN** email свободен
- **WHEN** `POST /api/auth/register` с валидными `email`, `password` без `accountName`
- **THEN** `201` с данными пользователя, без `token` и `refreshToken`; аккаунт не создан, пользователь может логиниться accountless
- **Covers:** `tests/Integration/Auth/AuthControllerTest::testRegisterAndLoginFlow`, `testRegisterWithoutAccountAllowsAccountlessLogin`

#### Scenario: Регистрация с аккаунтом
- **GIVEN** email свободен
- **WHEN** `POST /api/auth/register` с `accountName`
- **THEN** `201`; создан аккаунт, пользователь — его owner и участник, созданы дефолтные настройки, `lastAccountId` установлен
- **Covers:** `tests/Integration/Auth/AuthControllerTest::testRegisterWithAccountCreatesOwnerAccount`, `tests/Application/UseCase/User/Action/UserRegisterUseCaseTest::testRegistersWithAccount`

#### Scenario: Невалидное имя аккаунта при регистрации
- **GIVEN** `accountName` передан, но пустой после trim или длиннее 255
- **WHEN** `POST /api/auth/register`
- **THEN** `422 VALIDATION_ERROR`; пользователь и аккаунт не созданы

#### Scenario: Дубликат email
- **GIVEN** пользователь с таким email существует
- **WHEN** `POST /api/auth/register`
- **THEN** `409`, `codeId = USER_ALREADY_EXISTS`
- **Covers:** `testRegisterDuplicateEmailReturnsConflict`

#### Scenario: Необязательные поля
- **GIVEN** запрос без `fname`/`lname` или без `location`/`accountName`
- **WHEN** регистрация
- **THEN** `201`, соответствующие поля `null`
- **Covers:** `testRegisterWithoutNames`, `testRegisterWithCity`

### Requirement: Состав ответа регистрации
The API SHALL возвращать на `POST /api/auth/register` JSON-объект с полями: `id`, `fname`, `lname`, `email`, `location`, `phone`; данные аккаунтов, `createdAt`, `avatar` и токены в ответе SHALL отсутствовать.

#### Scenario: Поля ответа регистрации
- **GIVEN** email свободен
- **WHEN** `POST /api/auth/register` с валидными `email` и `password`
- **THEN** ответ содержит поля `id`, `fname`, `lname`, `email`, `location`, `phone`; полей `createdAt`, `avatar`, `token`, `refreshToken`, `accountIds` нет
- **Covers:** `tests/Integration/Auth/AuthControllerTest::testRegisterAndLoginFlow`
