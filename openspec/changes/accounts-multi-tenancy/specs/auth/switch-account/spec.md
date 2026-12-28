# Auth Switch Account Specification

## Purpose

Смена текущего аккаунта по `POST /api/auth/switch-account`: проверка участия, обновление `lastAccountId` и выдача новой пары токенов под выбранный аккаунт.

## ADDED Requirements

### Requirement: Смена текущего аккаунта
The API SHALL по `POST /api/auth/switch-account` (`accountId` обязателен, uuid) с JWT пользователя (в том числе без выбранного аккаунта) проверять активное участие в целевом аккаунте, обновлять `lastAccountId` и возвращать `200` с `token`, `refreshToken`, `tokenType = Bearer`, `expiresIn = 900`, `accountId`.

#### Scenario: Успешная смена аккаунта
- **GIVEN** пользователь состоит в аккаунтах A и B и имеет токен аккаунта B
- **WHEN** `POST /api/auth/switch-account` с `{"accountId":"<A>"}`
- **THEN** `200`; новые `token`/`refreshToken`; `accountId = A`; `lastAccountId = A`; access JWT содержит `accountId = A` и `ROLE_ACCOUNT`
- **Covers:** `tests/Integration/Auth/AuthControllerTest::testSwitchAccountReturnsNewTokens`, `tests/Application/UseCase/User/Action/UserSwitchAccountUseCaseTest::testSwitchesAccount`

#### Scenario: Выбор аккаунта с accountless-токена
- **GIVEN** пользователь имеет JWT без аккаунта (`accountId = null`) и состоит в аккаунте A
- **WHEN** `POST /api/auth/switch-account` с `{"accountId":"<A>"}`
- **THEN** `200`; новая пара с `accountId = A`; `lastAccountId = A`; доступ к account-scoped маршрутам открыт
- **Covers:** `tests/Integration/Auth/AuthControllerTest::testSwitchAccountFromAccountlessToken`

#### Scenario: Прежний аккаунт становится неактивным
- **GIVEN** у пользователя был токен аккаунта B, он переключился на A
- **WHEN** он обращается с прежним access JWT аккаунта B или пытается обновить его refresh-токен
- **THEN** access — `401 INVALID_CREDENTIALS`; refresh — `401 INVALID_REFRESH_TOKEN`

#### Scenario: Чужой аккаунт
- **GIVEN** пользователь не состоит в аккаунте (или аккаунт удалён)
- **WHEN** `POST /api/auth/switch-account` с его id
- **THEN** `404 ACCOUNT_NOT_FOUND`; `lastAccountId` и токены не меняются

#### Scenario: Ошибки запроса
- **GIVEN** без/невалидный JWT или невалидный `accountId`/payload
- **WHEN** `POST /api/auth/switch-account`
- **THEN** `401 INVALID_CREDENTIALS` или `400 VALIDATION_ERROR` соответственно
