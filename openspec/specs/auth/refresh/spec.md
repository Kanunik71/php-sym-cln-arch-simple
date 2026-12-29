# Auth Refresh Specification

## Purpose

Ротация refresh-токена по `POST /api/auth/refresh`: выдача новой пары токенов с атомарным отзывом предъявленного, отзыв семейства при повторном использовании.

## Requirements

### Requirement: Ротация refresh-токена
The API SHALL на `POST /api/auth/refresh` (`refreshToken`) выдавать новую пару и атомарно отзывать предъявленный токен; refresh-токен привязан к аккаунту (`accountId` nullable), новая пара сохраняет его; `expiresAt` = now + 30 дней; в БД только `sha256`-хеш. В одной транзакции проверяются активность пользователя, `accountId == lastAccountId` (включая `null`), а при не-null `accountId` — активность аккаунта и участие; иначе `401 INVALID_REFRESH_TOKEN` с отзывом семейства.

#### Scenario: Успешная ротация
- **GIVEN** пользователь вошёл и получил пару токенов
- **WHEN** `POST /api/auth/refresh` с текущим `refreshToken`
- **THEN** `200`, новая пара с тем же `accountId`; старый refresh больше не работает (`401 INVALID_REFRESH_TOKEN`)
- **Covers:** `testRefreshRotatesToken`

#### Scenario: Ротация accountless-сессии
- **GIVEN** пользователь вошёл без аккаунта (`accountId = null`, `lastAccountId = null`)
- **WHEN** `POST /api/auth/refresh` с refresh-токеном этой сессии
- **THEN** `200`; новая пара без `accountId`; access JWT без `ROLE_ACCOUNT`
- **Covers:** `tests/Integration/Auth/AuthControllerTest::testRefreshAccountlessSessionKeepsAccountless`

#### Scenario: Повторное использование отозванного токена
- **GIVEN** refresh-токен уже был ротирован
- **WHEN** клиент повторно присылает старый токен
- **THEN** `401 INVALID_REFRESH_TOKEN`; все активные токены его family отозваны
- **Covers:** `testRefreshReuseRevokesFamily`

#### Scenario: Неизвестный или истёкший токен
- **GIVEN** refresh-токен неизвестен, истёк или отозван
- **WHEN** `POST /api/auth/refresh`
- **THEN** `401 INVALID_REFRESH_TOKEN` без раскрытия причины

#### Scenario: Аккаунт стал недоступен
- **GIVEN** участник удалён из аккаунта, аккаунт удалён или `lastAccountId` сменился (включая переход в/из `null`)
- **WHEN** `POST /api/auth/refresh` с refresh-токеном прежней сессии
- **THEN** `401 INVALID_REFRESH_TOKEN`; семейство отозвано; новая пара не выдана

## Notes

- Формат refresh-токена и семейства сессии — в [auth](../spec.md); выдача пары токенов — в [login](../login/spec.md).
- Источники: `api/src/Presentation/Controller/Auth/AuthController.php`, `api/src/Application/UseCase/User/Action/UserRefreshUseCase.php`, `api/src/Application/Service/Auth/RefreshTokenService.php`, `api/tests/Integration/Auth/AuthControllerTest.php`.
