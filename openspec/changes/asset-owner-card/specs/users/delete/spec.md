# Spec Delta

## MODIFIED Requirements

### Requirement: Данные удалённого пользователя в общих аккаунтах
The API SHALL сохранять бизнес-сущности (задачи, группы, ассеты, файлы) пользователя в аккаунтах, где он не владелец, с его идентификатором владельца; участие в `task_users` снимается; `app:orphans:cleanup` их не удаляет; после retention строка `users` чистится, сущности в общих аккаунтах остаются.

#### Scenario: Удаление пользователя сохраняет данные в общем аккаунте
- **GIVEN** пользователь — member общего аккаунта, у него есть задача и ассет в этом аккаунте
- **WHEN** пользователь удаляет профиль и проходит `app:data:cleanup-deleted`
- **THEN** задача и ассет остаются в аккаунте с прежним владельцем; участие в `task_users` снято; строка `users` удалена физически
- **Covers:** `tests/Application/UseCase/User/Action/UserDeleteUseCaseTest::testKeepsSharedAccountDataWithDeletedOwner`
