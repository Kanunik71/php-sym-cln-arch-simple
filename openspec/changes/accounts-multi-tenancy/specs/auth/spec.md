# Auth Spec Delta

## MODIFIED Requirements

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

## ADDED Requirements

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
