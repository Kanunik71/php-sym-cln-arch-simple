# Accounts Update Specification

## Purpose

Переименование аккаунта владельцем: `PUT /api/accounts/{id}`.

## ADDED Requirements

### Requirement: Обновление аккаунта
The API SHALL по `PUT /api/accounts/{id}` (`name` обязателен) с JWT с выбранным аккаунтом (иначе `403 ACCOUNT_REQUIRED`) разрешать изменение имени аккаунта только его `owner` и возвращать `200` с `id`, `name`, `ownerId`, `role`, `createdAt`, `updatedAt`; ошибки: аккаунт не найден/удалён/не участник — `404 ACCOUNT_NOT_FOUND`, роль не owner — `403 UNAUTHORIZED_ACCOUNT_ACCESS`, имя пустое/длиннее 255 — `422 VALIDATION_ERROR`, отсутствует/не строка — `400 VALIDATION_ERROR`.

#### Scenario: Переименование владельцем
- **GIVEN** пользователь — owner аккаунта, в токене выбран любой активный аккаунт
- **WHEN** `PUT /api/accounts/{id}` с `{"name":"Renamed"}`
- **THEN** `200`; `name = Renamed`, `updatedAt` обновлён
- **Covers:** `tests/Integration/Account/AccountControllerTest::testUpdateAccountReturnsOk`, `tests/Application/UseCase/Account/Action/AccountUpdateUseCaseTest::testRenamesByOwner`

#### Scenario: Администратор или участник не может переименовать
- **GIVEN** пользователь — admin или member аккаунта
- **WHEN** `PUT /api/accounts/{id}` с валидным `name`
- **THEN** `403 UNAUTHORIZED_ACCOUNT_ACCESS`; имя не изменено

#### Scenario: Чужой аккаунт
- **GIVEN** аккаунт существует, но пользователь не его участник (или аккаунт удалён)
- **WHEN** `PUT /api/accounts/{id}`
- **THEN** `404 ACCOUNT_NOT_FOUND`

#### Scenario: Нет выбранного аккаунта
- **GIVEN** JWT с `accountId = null`
- **WHEN** `PUT /api/accounts/{id}`
- **THEN** `403 ACCOUNT_REQUIRED`; имя не изменено
