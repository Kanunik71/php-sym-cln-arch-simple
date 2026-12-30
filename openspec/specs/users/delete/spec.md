# Users Delete Specification

## Purpose

Удаление собственного профиля: `DELETE /api/users/{id}` мягко удаляет пользователя, сразу чистит технические строки, отвязывает аватар и мягко удаляет owned-аккаунты; бизнес-данные в общих аккаунтах сохраняются, физическая чистка — `app:data:cleanup-deleted` по retention.

## Requirements

### Requirement: Удаление своего аккаунта
The API SHALL удалять только self (`DELETE /api/users/{id}`) одной транзакцией: пользователь soft-deleted, удаляются токены, участия, prefs, upload-сессии (+`storage.purge`), `task_users` снимаются, аватар отвязывается; owned-аккаунты soft-deleted с очисткой доступа участников (они остаются активными пользователями и могут логиниться accountless); `204`, событие не публикуется.

#### Scenario: Удаление self
- **GIVEN** пользователь с выбранным аккаунтом удаляет свой профиль
- **WHEN** `DELETE /api/users/{id}`
- **THEN** `204`; пользователь soft-deleted и скрыт из API; refresh-токены, участия, настройки и upload-сессии удалены; аватар отвязан (файл soft-deleted после обработки `FileDetachedEvent`); аккаунты-владельца soft-deleted; данные остаются до фоновой чистки
- **Covers:** `tests/Integration/User/UserControllerTest::testDeleteUserReturnsNoContent`, `tests/Application/UseCase/User/Action/UserDeleteUseCaseTest::testSoftDeletesOwnAccount`

#### Scenario: Владелец единственного аккаунта удаляет профиль
- **GIVEN** пользователь — owner единственного аккаунта
- **WHEN** `DELETE /api/users/{id}`
- **THEN** `204`; аккаунт soft-deleted; профиль и данные будут очищены по retention
- **Covers:** `tests/Application/UseCase/User/Action/UserDeleteUseCaseTest::testDeletesOwnerOfSingleAccount`

#### Scenario: Участник owned-аккаунта остаётся без аккаунта
- **GIVEN** owned-аккаунт удаляемого пользователя — единственный аккаунт другого участника
- **WHEN** `DELETE /api/users/{id}`
- **THEN** `204`; аккаунт soft-deleted; другой участник остаётся активным пользователем и может логиниться accountless
- **Covers:** `tests/Application/UseCase/User/Action/UserDeleteUseCaseTest::testMemberBecomesAccountlessAfterOwnerDeletion`

#### Scenario: Фоновая очистка удалённого пользователя
- **GIVEN** soft-deleted пользователь старше окна хранения
- **WHEN** выполняется `app:data:cleanup-deleted`
- **THEN** строка `users`, деревья его аккаунтов и soft-deleted файл аватара удалены физически; для файла аватара записан `storage.purge`; данные в общих аккаунтах сохранены; email освобождён
- **Covers:** `tests/Application/UseCase/Retention/Action/DeletedCleanupUseCaseTest::testPurgesExpiredUser`

#### Scenario: Откат при сбое удаления
- **GIVEN** удаление прерывается ошибкой
- **WHEN** выполняется `DELETE /api/users/{id}`
- **THEN** транзакция откатывается, пользователь остаётся активным, refresh-токены, участия и upload-сессии восстановлены
- **Covers:** `tests/Application/UseCase/User/Action/UserDeleteUseCaseTest::testRollsBackWhenDeleteFails`

### Requirement: Чужой аккаунт не удаляется
The API SHALL отвечать `403` с `codeId = UNAUTHORIZED_USER_ACCESS` на `DELETE /api/users/{id}` для аккаунта, отличного от текущего пользователя.

#### Scenario: Удаление чужого аккаунта
- **GIVEN** пользователь пытается удалить другого
- **WHEN** `DELETE /api/users/{id}`
- **THEN** `403` с `codeId = UNAUTHORIZED_USER_ACCESS`
- **Covers:** `tests/Integration/User/UserControllerTest::testCannotDeleteAnotherUser`, `tests/Application/UseCase/User/Action/UserDeleteUseCaseTest::testThrowsWhenDeletingAnotherUser`, `tests/Application/UseCase/User/Action/UserDeleteUseCaseTest::testDeniesForeignUserBeforeCheckingExistence`

### Requirement: Данные удалённого пользователя в общих аккаунтах
The API SHALL сохранять бизнес-сущности (задачи, группы, ассеты, файлы) пользователя в аккаунтах, где он не владелец, с его `ownerId`; участие в `task_users` снимается; `app:orphans:cleanup` их не удаляет; после retention строка `users` чистится, сущности в общих аккаунтах остаются.

#### Scenario: Удаление пользователя сохраняет данные в общем аккаунте
- **GIVEN** пользователь — member общего аккаунта, у него есть задача и ассет в этом аккаунте
- **WHEN** пользователь удаляет профиль и проходит `app:data:cleanup-deleted`
- **THEN** задача и ассет остаются в аккаунте с прежним `ownerId`; участие в `task_users` снято; строка `users` удалена физически
- **Covers:** `tests/Application/UseCase/User/Action/UserDeleteUseCaseTest::testKeepsSharedAccountDataWithDeletedOwner`

## Notes

- Событие `UserUpdatedEvent` при удалении не публикуется — см. [notifications](../../notifications/spec.md).
- Ограничение self — см. [update](../update/spec.md); правила валидации профиля — там же.
- Self-доступ проверяется до загрузки пользователя: чужой id даёт `403` независимо от существования пользователя (оракул существования закрыт).
- Email soft-deleted пользователя остаётся зарезервированным: `existsByEmail` проверяет таблицу целиком, поэтому повторная регистрация с тем же email до физической очистки строки — `409 USER_ALREADY_EXISTS` (см. [auth/register](../../auth/register/spec.md)).
- Реализация: `UserDeleteUseCase` в одной транзакции под `FOR UPDATE` на пользователе (owned-аккаунты читаются после лока) стадиями по порядку типов строк (`openspec/specs/transactions/spec.md`): `users` (сброс `lastAccountId` owned-аккаунтов, аватар через `UserAvatarLinkInterface::clearByFileIds` + `FileDetachedEvent` только `fileId`), `refresh_tokens`, `user_notification_preferences`, `file_uploads` (+ `storage.purge` для не-`Completed`) — для пользователя и owned-аккаунтов; затем `accounts` (owned soft-deleted), `account_users`, `task_users`, и мягко удаляет строку `users` на flush. `AccountLifecycleService` для owned-аккаунтов не вызывается: стадии типов не чередуются между аккаунтами. Бизнес-данные и `task_users`/join-строки owned-аккаунтов не трогаются до retention; данные в общих аккаунтах сохраняются.
- Реализация: `SoftDeletableInterface` + `SoftDeletableTrait` (`users.deleted_at`), запросы скрывают удалённых (`SoftDeleteQueryTrait`). Лок `FOR UPDATE` на пользователе в `UserDeleteUseCase` берётся на изменяемую строку корня раньше её подсущностей (порядок — `transactions` spec). `AccountCreateUseCase` и `AccountMemberAddUseCase` не лочат пользователя: активность проверяется в PREPARE без лока, гонка с удалением профиля (креды отозваны в момент транзакции) допустима — owned-аккаунт или участие могут остаться с soft-deleted пользователем.
- Физическая чистка — `DeletedCleanupUseCase` (`app:data:cleanup-deleted`) через `DoctrineRetentionRepository`: keyset-батчи с отдельной короткой транзакцией на батч и jitter; удаляет деревья owned-аккаунтов (задачи, группы, ассеты, связи, upload-сессии, prefs, участия, токены), строки пользователей и файлы, оставшиеся без ссылок после удаления связей/upload-кандидатов; для удалённых файлов и не-`Completed` upload-сессий пишет `storage.purge`. Аватар — обычная ссылка `users.avatar_file_id`; после отвязки и удаления пользователя файл удаляется только если на него не осталось других ссылок. Внешних ключей нет; технических сирот чинит `app:orphans:cleanup`.
- Реализация: `FileDetachedEvent` (только `fileId`) обрабатывает `FileDeleteUnreferencedUseCase` после доставки outbox: глобально лочит файл по id и мягко удаляет строку при отсутствии ссылок (`asset_file`, `users.avatar_file_id`); физическое удаление объекта и `storage.purge` — только retention.
