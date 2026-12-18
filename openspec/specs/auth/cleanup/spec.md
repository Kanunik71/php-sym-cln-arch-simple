# Auth Cleanup Specification

## Purpose

Периодическая очистка просроченных refresh-токенов по расписанию.

## Requirements

### Requirement: Очистка refresh-токенов
The API SHALL ежедневно (cron `30 3 * * *`, `SCHEDULER_REFRESH_TOKEN_CLEANUP_CRON`) удалять только строки refresh-токенов, у которых `expiresAt` или `revokedAt` старше 7 суток, командой `app:auth:cleanup-refresh-tokens`. Окно удержания обеспечивает отзыв family при повторном использовании отозванного токена.

#### Scenario: Окно удержания
- **GIVEN** отозванный refresh-токен младше 7 суток
- **WHEN** выполняется очистка
- **THEN** строка сохранена; повторное использование токена отзывает его family
- **Covers:** `tests/Application/UseCase/User/Action/UserRefreshTokenCleanupUseCaseTest::testDeletesOnlyExpiredAndRevokedBeyondRetention`

#### Scenario: Удаление просроченных и отозванных токенов
- **GIVEN** refresh-токены с `expiresAt` или `revokedAt` старше 7 суток
- **WHEN** выполняется очистка
- **THEN** такие строки удалены; активные токены и токены младше окна сохранены
- **Covers:** `tests/Application/UseCase/User/Action/UserRefreshTokenCleanupUseCaseTest::testDeletesOnlyExpiredAndRevokedBeyondRetention`

#### Scenario: Батчевая очистка
- **GIVEN** подходящих токенов больше размера батча
- **WHEN** выполняется очистка
- **THEN** удаляются все подходящие токены, по короткой транзакции на батч
- **Covers:** `tests/Application/UseCase/User/Action/UserRefreshTokenCleanupUseCaseTest::testDeletesInBatchesByConfiguredBatchSize`

## Notes

- Формат refresh-токена и семейства сессии — в [auth](../spec.md); ротация и отзыв family — в [refresh](../refresh/spec.md).
- Планировщик и правила запуска — в [async](../../async/spec.md).
- Реализация: очистка идёт батчами по `app.refresh_token.cleanup_batch_size` (по умолчанию 1000) через `UserRefreshTokenCleanupUseCase`: отдельная короткая транзакция на батч, jitter `app.batch_jitter_ms`; строки, залоченные конкурентной ротацией, пропускаются (`FOR UPDATE SKIP LOCKED`) и добираются следующим проходом. Для выборки отозванных добавлен индекс `IDX_REFRESH_TOKEN_REVOKED_AT` на `refresh_tokens (revoked_at)`.
- Источники: `api/src/Presentation/Console/Auth/CleanupRefreshTokensConsole.php`, `api/src/Application/UseCase/User/Action/UserRefreshTokenCleanupUseCase.php`, `api/src/Infrastructure/Persistence/Doctrine/Repository/DoctrineRefreshTokenRepository.php`, `api/tests/Application/UseCase/User/Action/UserRefreshTokenCleanupUseCaseTest.php`.
