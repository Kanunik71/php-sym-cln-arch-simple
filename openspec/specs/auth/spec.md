# Auth Specification

## Purpose

Домен аутентификации: регистрация по email/паролю, логин с выдачей пары токенов, ротация refresh-токенов, logout с отзывом семейства сессии, смена текущего аккаунта и ежедневная очистка просроченных токенов. Публичные маршруты (firewall `api_auth`, JWT не проверяется) — `register`, `login`, `refresh`, `logout`; `switch-account` и остальные `/api/*` проходят JWT-аутентификацию с проверкой контекста аккаунта. Поведение разложено по use-case'ам на подразделы: [register](register/spec.md), [login](login/spec.md), [refresh](refresh/spec.md), [logout](logout/spec.md), [switch-account](switch-account/spec.md), [cleanup](cleanup/spec.md). Отзыв сессий при смене пароля — в [users/update](../users/update/spec.md).

## Requirements

### Requirement: Модель доступа

The API SHALL требовать JWT для всех `/api/*`, кроме публичных `register`/`login`/`refresh`/`logout`, подписанного download URL и PUT upload. JWT содержит `username` = userId, `email`, `accountId` (uuid|null) и `roles`: `["ROLE_USER"]` без аккаунта, `["ROLE_USER","ROLE_ACCOUNT"]` с выбранным аккаунтом. Account-scoped маршруты требуют `ROLE_ACCOUNT` (без аккаунта — `403 ACCOUNT_REQUIRED`); без аккаунта доступны auth-маршруты, `GET/POST /api/accounts` и `POST /api/auth/switch-account`.

#### Scenario: Доступ анонима

- **GIVEN** нет JWT
- **WHEN** любой `/api/*` вне публичных контрактов
- **THEN** `401` с `codeId = INVALID_CREDENTIALS`

#### Scenario: Успешный JWT

- **GIVEN** валидный JWT (HS256; claims `username` = userId, `email`, `accountId` = uuid, `roles = ["ROLE_USER","ROLE_ACCOUNT"]`)
- **WHEN** любой account-scoped `/api/*`
- **THEN** пользователь загружается по `id`; `getCurrentUserId()` возвращает userId, `getCurrentAccountId()` — accountId; доступ разрешён

#### Scenario: Токен без аккаунта
- **GIVEN** валидный JWT с `accountId = null` и `roles = ["ROLE_USER"]`
- **WHEN** запрос на account-scoped `/api/*` (например, `GET /api/tasks` или `GET /api/users/{id}`)
- **THEN** `403` с `codeId = ACCOUNT_REQUIRED`; запрос не выполняется

#### Scenario: Без аккаунта доступны аккаунты и смена аккаунта
- **GIVEN** валидный JWT с `accountId = null`
- **WHEN** `GET /api/accounts`, `POST /api/accounts` или `POST /api/auth/switch-account`
- **THEN** запрос обрабатывается (не `403 ACCOUNT_REQUIRED`)

#### Scenario: Управление аккаунтом без выбранного аккаунта
- **GIVEN** валидный JWT с `accountId = null`
- **WHEN** `PUT`/`DELETE /api/accounts/{id}` или `POST/DELETE /api/accounts/{id}/members...`
- **THEN** `403` с `codeId = ACCOUNT_REQUIRED`

### Requirement: Политика пароля
The API SHALL требовать пароль длиной 6–72 байта (непустой; пробелы по краям сохраняются) при регистрации и при смене пароля, иначе `422`, `codeId = VALIDATION_ERROR`.

#### Scenario: Слишком короткий пароль
- **GIVEN** пароль короче 6 байт
- **WHEN** регистрация или смена пароля
- **THEN** `422`, `codeId = VALIDATION_ERROR`
- **Covers:** `testRegisterRejectsShortPassword`, `testUpdateRejectsShortPassword`

#### Scenario: Слишком длинный пароль
- **GIVEN** пароль длиннее 72 байт
- **WHEN** регистрация или смена пароля
- **THEN** `422`, `codeId = VALIDATION_ERROR`
- **Covers:** `tests/Application/Policy/User/PasswordPolicyTest::testRejectsTooLongPassword`

### Requirement: Формат refresh-токена и семейства сессии
The API SHALL выдавать refresh-токен в формате `rt_` + 32 случайных байта (base64url); одна сессия логина образует семейство (`familyId`), ротация сохраняет семейство; в БД хранится только `sha256`-хеш токена — само значение не пишется; `expiresAt` нового токена = now + 30 дней, без абсолютного потолка сессии.

#### Scenario: Хранение токена
- **GIVEN** пользователь получил refresh-токен
- **WHEN** токен сохраняется
- **THEN** в БД хранится только `sha256`-хеш токена; plaintext не записывается

### Requirement: Проверка контекста аккаунта на каждом запросе
The API SHALL при непустом `accountId` в JWT на каждом запросе проверять по БД, что аккаунт активен, пользователь — его участник, а `accountId` равен `lastAccountId` пользователя; нарушение SHALL давать `401 INVALID_CREDENTIALS` немедленно (без кэша). Токен с `accountId = null` (accountless) SHALL аутентифицироваться без проверки `lastAccountId` и иметь доступ только к разрешённым accountless-маршрутам; несколько сессий под одним аккаунтом допустимы.

#### Scenario: Участник удалён из аккаунта
- **GIVEN** пользователь удалён из аккаунта, но имеет действующий access JWT с этим `accountId`
- **WHEN** он обращается к любому защищённому `/api/*`
- **THEN** `401 INVALID_CREDENTIALS`

#### Scenario: Аккаунт удалён
- **GIVEN** аккаунт soft-deleted, у пользователя остался access JWT с этим `accountId`
- **WHEN** он обращается к любому защищённому `/api/*`
- **THEN** `401 INVALID_CREDENTIALS`

#### Scenario: Сменился активный аккаунт
- **GIVEN** пользователь переключился на другой аккаунт (или вошёл в другой аккаунт)
- **WHEN** он обращается со старым access JWT прежнего аккаунта
- **THEN** `401 INVALID_CREDENTIALS`

#### Scenario: Пользователь удалён
- **GIVEN** пользователь soft-deleted, у него остался access JWT
- **WHEN** он обращается к любому защищённому `/api/*`
- **THEN** `401 INVALID_CREDENTIALS`

#### Scenario: Accountless-токен действителен
- **GIVEN** пользователь без выбранного аккаунта имеет JWT с `accountId = null`
- **WHEN** он запрашивает `GET /api/accounts`
- **THEN** `200`; проверка `lastAccountId` не требуется

## Notes

- Реализация: уникальность `email` обеспечивается проверкой `existsByEmail` в use case (результат передаётся в Policy) и `UNIQUE`-constraint на колонке; при гонке между проверкой и записью возможен `500` вместо `409 USER_ALREADY_EXISTS`.
- Firewall: публичный `api_auth` (`security: false`) — только `/api/auth/(register|login|refresh|logout)`; `/api/auth/switch-account` и остальные `/api/*` идут через firewall `api` с JWT. `DoctrineUserProvider` на каждом запросе проверяет непустой `accountId` JWT (активный аккаунт, участие, `accountId === lastAccountId`), иначе `401 INVALID_CREDENTIALS`; `accountId = null` даёт accountless `SecurityUser` с ролью `ROLE_USER`, с аккаунтом — `ROLE_USER` + `ROLE_ACCOUNT`. `AccessDenied` на account-scoped маршруте с accountless-токеном `ApiExceptionSubscriber` переводит в `403 ACCOUNT_REQUIRED`. Тело ошибки и fallback `401 → INVALID_CREDENTIALS` — в [errors](../errors/spec.md).
- Валидация полей: `email` — trim/lowercase/`FILTER_VALIDATE_EMAIL`/≤255; `fname`/`lname` — trim, пусто → `null`, ≤100; `phone` — E.164, ≤20; `accountName` — trim, непустое, ≤255 (`422`); `accountId` — UUID (канонизируется). `codeId`: `VALIDATION_ERROR` (400 — разбор, 422 — нарушение правила), `USER_ALREADY_EXISTS` (409), `INVALID_CREDENTIALS` (401), `INVALID_REFRESH_TOKEN` (401), `ACCOUNT_NOT_FOUND` (404), `ACCOUNT_REQUIRED` (403).
- Ротация токена — атомарный `UPDATE ... WHERE revoked_at IS NULL`.
- Access-токен после logout остаётся валиден до истечения TTL (≤900 с).
- Отзыв refresh-сессий при смене пароля — в [users/update](../users/update/spec.md).
- Регистрация с `accountName` в той же транзакции создаёт owned-аккаунт, участие `owner`, дефолтные настройки уведомлений пары и `lastAccountId`; без `accountName` аккаунт не создаётся, пользователь может логиниться accountless. `UserRegisteredEvent` несёт `accountId` (uuid|null).
- Источники: `api/src/Presentation/Controller/Auth/AuthController.php`, `api/src/Application/Service/Auth/**`, `api/src/Application/UseCase/User/Action/UserRegisterUseCase.php`, `api/src/Application/UseCase/Account/Action/AccountCreateUseCase.php`, `api/src/Infrastructure/Security/DoctrineUserProvider.php`, `api/tests/Integration/Auth/AuthControllerTest.php`.
