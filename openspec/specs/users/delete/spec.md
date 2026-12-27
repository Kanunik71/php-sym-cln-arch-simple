# Users Delete Specification

## Purpose

Удаление собственного аккаунта: `DELETE /api/users/{id}` мягко удаляет пользователя и удаляет его refresh-токены; связанные сущности вычищаются отдельным фоновым процессом.

## Requirements

### Requirement: Удаление своего аккаунта
The API SHALL удалять только self (`DELETE /api/users/{id}`): в одной транзакции пользователь помечается soft-deleted (`deleted_at`), его refresh-токены удаляются; успех — `204`, событие не публикуется. Soft-deleted пользователь не виден в API, не может логиниться/обновлять токены/обновлять профиль. Связанные данные (owned-задачи, участия в чужих задачах, assets, preferences, files, task groups) удаляются отдельным фоновым job'ом батчами, после чего строка `users` удаляется физически.

#### Scenario: Удаление self
- **GIVEN** пользователь удаляет свой аккаунт
- **WHEN** `DELETE /api/users/{id}`
- **THEN** `204`; пользователь soft-deleted и скрыт из API; refresh-токены удалены; связанные сущности остаются до фоновой очистки
- **Covers:** `tests/Integration/User/UserControllerTest::testDeleteUserReturnsNoContent`, `tests/Application/UseCase/User/Action/UserDeleteUseCaseTest::testSoftDeletesOwnAccount`

#### Scenario: Фоновая очистка удалённого пользователя
- **GIVEN** soft-deleted пользователь со связанными сущностями
- **WHEN** выполняется job `app:users:cleanup-deleted`
- **THEN** owned-задачи, участия в чужих задачах, assets, preferences, files и task groups удалены; чужие данные сохранены; строка `users` удалена физически
- **Covers:** `tests/Application/UseCase/User/Action/UserDeletionCleanupUseCaseTest::testPurgesSoftDeletedUserAndKeepsForeignData`, `tests/Application/UseCase/User/Action/UserDeletionCleanupUseCaseTest::testProcessesOwnedTasksInConfiguredBatches`

#### Scenario: Откат при сбое удаления
- **GIVEN** удаление прерывается ошибкой
- **WHEN** выполняется `DELETE /api/users/{id}`
- **THEN** транзакция откатывается, пользователь остаётся активным, refresh-токены восстановлены
- **Covers:** `tests/Application/UseCase/User/Action/UserDeleteUseCaseTest::testRollsBackWhenDeleteFails`

### Requirement: Чужой аккаунт не удаляется
The API SHALL отвечать `403` с `codeId = UNAUTHORIZED_USER_ACCESS` на `DELETE /api/users/{id}` для аккаунта, отличного от текущего пользователя.

#### Scenario: Удаление чужого аккаунта
- **GIVEN** пользователь пытается удалить другого
- **WHEN** `DELETE /api/users/{id}`
- **THEN** `403` с `codeId = UNAUTHORIZED_USER_ACCESS`
- **Covers:** `tests/Integration/User/UserControllerTest::testCannotDeleteAnotherUser`, `tests/Application/UseCase/User/Action/UserDeleteUseCaseTest::testThrowsWhenDeletingAnotherUser`, `tests/Application/UseCase/User/Action/UserDeleteUseCaseTest::testDeniesForeignUserBeforeCheckingExistence`

## Notes

- Событие `UserUpdatedEvent` при удалении не публикуется — см. [notifications](../../notifications/spec.md).
- Ограничение self — см. [update](../update/spec.md); правила валидации профиля — там же.
- Self-доступ проверяется до загрузки пользователя: чужой id даёт `403` независимо от существования аккаунта (оракул существования закрыт).
- Email soft-deleted пользователя остаётся зарезервированным: `existsByEmail` проверяет таблицу целиком, поэтому повторная регистрация с тем же email до физической очистки строки — `409 USER_ALREADY_EXISTS` (см. [auth/register](../../auth/register/spec.md)).
- Реализация: `AssetDeleteOwnedByUserUseCase` удаляет ассеты владельца keyset-батчами без пессимистичных локов: `listOwnedIdsBatch` берёт только id по индексу `IDX_ASSETS_OWNER_ID_ID` (`assets (owner_id, id)`), затем `AssetLifecycleService::deleteBatch` за батч вызывает `AssetImageLinkInterface::deleteByAssetIdsReturningFileIds` (удаляет `asset_file`, `RETURNING file_id`), `AssetTaskLinkInterface::detachByAssetIds` (явное удаление `asset_task`, без FK-каскада), `AssetRepositoryInterface::deleteByIds` (удаляет `assets`) и `FileAssignmentService::detach` (bulk-запись `FileDetachedEvent` в outbox через `addMessages`). Повторный запуск идемпотентен: уже удалённые строки дают 0 строк, дубли `FileDetachedEvent` безопасны.
- Реализация: мягкое удаление — `SoftDeletableInterface` + `SoftDeletableTrait` (`users.deleted_at`), запросы скрывают удалённых (`SoftDeleteQueryTrait`); refresh-токены удаляются в HTTP-транзакции. Очистка сущностей — use case `UserDeletionCleanupUseCase` по расписанию (`app:users:cleanup-deleted`), keyset-батчами с отдельной короткой транзакцией на батч и jitter через `JitterUtils`; доменные операции делегируются use case'ам зон (`TaskDeleteOwnedByUserUseCase`, `TaskUnassignUserUseCase`, `AssetDeleteOwnedByUserUseCase`, `FileDeleteOwnedByUserUseCase`, `FileUploadDeleteOwnedByUserUseCase`, `TaskGroupDeleteOwnedByUserUseCase`, `NotificationPreferenceDeleteOwnedByUserUseCase`), которые вызывают lifecycle-шаги; удаление файлов из storage — интенты `storage.purge` в outbox, доставляет воркер `app:outbox:relay`. Внешних ключей нет; временных сирот при гонках чинит `app:orphans:cleanup`.
- При soft delete `users.avatar_file_id` явно обнуляется через `UserAvatarLinkInterface::clearByFileIds()` (внешних ключей нет), чтобы фоновая очистка файлов не оставила ссылок-сирот; сам файл аватара удаляется фоновой очисткой.
- Реализация: `UserDeleteUseCase` не берёт пессимистичную блокировку строки пользователя: soft delete (`deleted_at`) и удаление refresh-токенов идемпотентны, поэтому параллельные `DELETE` одного и того же аккаунта безопасны (оба могут получить `204`), а последовательный повторный `DELETE` по уже удалённому пользователю отвечает `404` с `codeId = USER_NOT_FOUND` (soft-deleted скрыт запросами). Блокировка здесь не нужна — отсутствие лока не ломает бизнес-результат.
