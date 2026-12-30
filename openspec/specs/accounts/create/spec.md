# Accounts Create Specification

## Purpose

Создание аккаунта: `POST /api/accounts` создаёт аккаунт, делает текущего пользователя его владельцем и участником.

## Requirements

### Requirement: Создание аккаунта
The API SHALL по `POST /api/accounts` (`name` обязателен) с JWT пользователя (в том числе без выбранного аккаунта) создавать аккаунт, назначать создателя владельцем и участником с ролью `owner`, создавать дефолтные настройки уведомлений пары и возвращать `201` с `id`, `name`, `ownerId`, `role = owner`, `createdAt`, `updatedAt`; активный аккаунт токена не меняется (выбор — через `switch-account`).

#### Scenario: Создание аккаунта
- **GIVEN** аутентифицированный пользователь
- **WHEN** `POST /api/accounts` с `{"name":"Demo"}`
- **THEN** `201`; `ownerId` — id пользователя, `role = owner`; пользователь состоит в аккаунте как owner; созданы дефолтные настройки уведомлений для пары пользователь+аккаунт
- **Covers:** `tests/Integration/Account/AccountControllerTest::testCreateAccountReturnsCreated`, `tests/Application/UseCase/Account/Action/AccountCreateUseCaseTest::testCreatesAccountWithOwnerMembership`

#### Scenario: Создание с accountless-токена
- **GIVEN** JWT пользователя без выбранного аккаунта
- **WHEN** `POST /api/accounts` с валидным `name`
- **THEN** `201`; аккаунт создан; токен остаётся без `accountId` до `switch-account`
- **Covers:** `tests/Application/UseCase/Account/Action/AccountCreateUseCaseTest::testAllowsAccountlessUser`

#### Scenario: Невалидное имя
- **GIVEN** аутентифицированный пользователь
- **WHEN** `POST /api/accounts` с пустым `name` или длиной больше 255
- **THEN** `422 VALIDATION_ERROR`; аккаунт не создан

#### Scenario: Ошибки запроса
- **GIVEN** невалидный JSON или отсутствует `name`
- **WHEN** `POST /api/accounts`
- **THEN** `400 VALIDATION_ERROR`; без JWT — `401 INVALID_CREDENTIALS`

## Notes

- Реализация: активность пользователя проверяется в PREPARE без лока (`UserRepositoryInterface::findById`; soft-deleted скрыт — `401 INVALID_CREDENTIALS`), транзакция только создаёт аккаунт, участие owner и дефолтные prefs. Гонка с `UserDeleteUseCase` (креды отозваны в момент транзакции) допустима: owned-аккаунт может остаться с soft-deleted владельцем.
