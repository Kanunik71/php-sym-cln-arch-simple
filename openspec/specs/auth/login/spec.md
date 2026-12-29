# Auth Login Specification

## Purpose

Вход в систему по `POST /api/auth/login`: проверка credentials, выдача пары токенов, состав access JWT.

## Requirements

### Requirement: Логин с парой токенов
The API SHALL при верных credentials на `POST /api/auth/login` возвращать `200` с `token`, `refreshToken`, `tokenType = Bearer`, `expiresIn = 900`, `accountId` (uuid|null). Опциональный `accountId` выбирает аккаунт (нет участия/удалён — `404 ACCOUNT_NOT_FOUND`); без него берётся валидный `lastAccountId`, иначе токен без аккаунта (`accountId = null`); `lastAccountId` обновляется.

#### Scenario: Успешный логин
- **GIVEN** зарегистрированный пользователь состоит в аккаунте
- **WHEN** `POST /api/auth/login` с корректными `email`, `password` и `accountId`
- **THEN** `200`, непустые `token` и `refreshToken`, `expiresIn = 900`, `accountId = <id>`; `lastAccountId` обновлён
- **Covers:** `testRegisterAndLoginFlow`, `tests/Integration/Auth/AuthControllerTest::testLoginWithAccountIdReturnsTokens`

#### Scenario: Логин с последним аккаунтом
- **GIVEN** у пользователя есть валидный `lastAccountId`
- **WHEN** `POST /api/auth/login` без `accountId`
- **THEN** `200`; выбран `lastAccountId`; `accountId` в ответе и JWT равен ему
- **Covers:** `tests/Application/UseCase/User/Action/UserLoginUseCaseTest::testUsesLastAccountIdWhenValid`

#### Scenario: Последний аккаунт невалиден
- **GIVEN** `lastAccountId` указывает на удалённый аккаунт или аккаунт, где пользователь больше не участник
- **WHEN** `POST /api/auth/login` без `accountId`
- **THEN** `200`; токен выдан без аккаунта (`accountId = null`); `lastAccountId` сброшен

#### Scenario: Логин пользователя без аккаунта
- **GIVEN** пользователь без единого активного аккаунта
- **WHEN** `POST /api/auth/login` с корректными `email` и `password`
- **THEN** `200`; `accountId = null`; JWT без `ROLE_ACCOUNT`; доступны только accountless-маршруты
- **Covers:** `tests/Integration/Auth/AuthControllerTest::testLoginWithoutAccountsReturnsAccountlessToken`

#### Scenario: Логин в чужой аккаунт
- **GIVEN** пользователь не состоит в переданном `accountId` (или аккаунт удалён)
- **WHEN** `POST /api/auth/login` с этим `accountId`
- **THEN** `404 ACCOUNT_NOT_FOUND`; токены не выданы

#### Scenario: Неверный пароль
- **GIVEN** пользователь существует
- **WHEN** `POST /api/auth/login` с неверным паролем (или email не найден)
- **THEN** `401`, `codeId = INVALID_CREDENTIALS` без раскрытия причины
- **Covers:** `tests/Application/UseCase/User/Action/UserLoginUseCaseTest::testThrowsWhenPasswordIsWrong`, `testThrowsWhenEmailIsUnknown`, `tests/Integration/Auth/AuthControllerTest::testLoginRejectsWrongPassword`, `testLoginRejectsUnknownEmail`

### Requirement: JWT-claims
The API SHALL выдавать access JWT (HS256, TTL 900) с claims `roles` (`["ROLE_USER"]` или `["ROLE_USER","ROLE_ACCOUNT"]` при аккаунте), `username = userId`, `email`, `accountId` (uuid|null); при bearer-аутентификации пользователь и контекст аккаунта загружаются и проверяются по БД.

#### Scenario: Защищённые маршруты
- **GIVEN** пользователь аутентифицирован, токен содержит активный аккаунт
- **WHEN** запрос на любой account-scoped `/api/*`
- **THEN** доступ разрешён; без или с битым JWT — `401 INVALID_CREDENTIALS`

## Notes

- Формат refresh-токена и семейства сессии — в [auth](../spec.md); правила ролей и доступа — в требовании «Модель доступа» в [auth](../spec.md).
- Источники: `api/src/Presentation/Controller/Auth/AuthController.php`, `api/src/Application/UseCase/User/Action/UserLoginUseCase.php`, `api/src/Application/Service/Auth/UserTokenPairService.php`, `api/src/Infrastructure/Security/LexikTokenProvider.php`, `api/src/Infrastructure/Security/DoctrineUserProvider.php`, `api/tests/Integration/Auth/AuthControllerTest.php`.
