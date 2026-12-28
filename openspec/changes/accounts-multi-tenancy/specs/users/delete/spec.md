# Users Delete Spec Delta

## MODIFIED Requirements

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

## ADDED Requirements

### Requirement: Данные удалённого пользователя в общих аккаунтах
The API SHALL сохранять бизнес-сущности (задачи, группы, ассеты, файлы) пользователя в аккаунтах, где он не владелец, с его `ownerId`; участие в `task_users` снимается; `app:orphans:cleanup` их не удаляет; после retention строка `users` чистится, сущности в общих аккаунтах остаются.

#### Scenario: Удаление пользователя сохраняет данные в общем аккаунте
- **GIVEN** пользователь — member общего аккаунта, у него есть задача и ассет в этом аккаунте
- **WHEN** пользователь удаляет профиль и проходит `app:data:cleanup-deleted`
- **THEN** задача и ассет остаются в аккаунте с прежним `ownerId`; участие в `task_users` снято; строка `users` удалена физически
- **Covers:** `tests/Application/UseCase/User/Action/UserDeleteUseCaseTest::testKeepsSharedAccountDataWithDeletedOwner`
