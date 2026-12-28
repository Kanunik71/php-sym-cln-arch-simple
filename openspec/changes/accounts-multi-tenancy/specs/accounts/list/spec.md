# Accounts List Specification

## Purpose

Список аккаунтов текущего пользователя: `GET /api/accounts` отдаёт все активные аккаунты, в которых пользователь состоит, с его ролью.

## ADDED Requirements

### Requirement: Список моих аккаунтов
The API SHALL по `GET /api/accounts` с JWT пользователя (в том числе без выбранного аккаунта) возвращать `200` список активных аккаунтов, где пользователь — участник, с полями `id`, `name`, `ownerId`, `role` (`owner`/`admin`/`member`), `createdAt`, `updatedAt`; порядок — `createdAt ASC, id ASC`; удалённые и чужие аккаунты не возвращаются; без JWT — `401 INVALID_CREDENTIALS`.

#### Scenario: Список аккаунтов пользователя
- **GIVEN** пользователь состоит в двух активных аккаунтах и не состоит в третьем
- **WHEN** `GET /api/accounts`
- **THEN** `200`; в списке два аккаунта с ролями пользователя в порядке `createdAt ASC, id ASC`; третий отсутствует
- **Covers:** `tests/Integration/Account/AccountControllerTest::testListAccountsReturnsOwnAccounts`

#### Scenario: Accountless-токен
- **GIVEN** JWT пользователя без выбранного аккаунта (`accountId = null`)
- **WHEN** `GET /api/accounts`
- **THEN** `200`; возвращаются активные аккаунты пользователя (или пустой список)
- **Covers:** `tests/Integration/Account/AccountControllerTest::testListAccountsFromAccountlessToken`

#### Scenario: Удалённый аккаунт скрыт
- **GIVEN** аккаунт пользователя soft-deleted
- **WHEN** `GET /api/accounts`
- **THEN** аккаунт отсутствует в списке
