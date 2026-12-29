# Files Promote Specification

## Purpose

Повышение временного файла до постоянного при привязке к ассету или аватару: условия повышения и неизменяемые поля файла.

## Requirements

### Requirement: Повышение при привязке
The API SHALL при прикреплении файла к ассету или аватару переводить его в `Permanent`; `Temporary` уже постоянные файлы остаются без изменений. Поведение применено при:
- прикреплении файлов (создание/обновление ассета) — каждый файл;
- аватаре в `PUT /api/users/{id}`.

#### Scenario: Повышение до постоянного
- **GIVEN** временный файл владельца
- **WHEN** привязка к ассету или аватару
- **THEN** `status = Permanent`; `id`, имя, MIME, размер, `createdAt` не меняются (обновляется `updatedAt`)
- **Covers:** `OutboxRelayUseCaseTest::testPromoteKeepsImmutableStorageKeyWithoutOutboxIntent`

### Requirement: Повышение файла в контексте аккаунта
The API SHALL повышать до `Permanent` только существующий файл текущего аккаунта; при установке аватаром (`PUT /api/users/{id}`) файл становится глобальным файлом пользователя (`account_id = NULL`) и доступен из всех его аккаунтов; файл, привязанный к ассету (`asset_file`), аватаром назначить нельзя — `422 FILE_ALREADY_ATTACHED`; прикрепление глобального файла к ассету запрещено (`422 FILE_NOT_FOUND`).

#### Scenario: Файл становится аватаром
- **GIVEN** временный файл пользователя в текущем аккаунте, не привязанный к ассету
- **WHEN** `PUT /api/users/{id}` с `avatarFileId` этого файла
- **THEN** файл `Permanent`, `account_id = NULL`, виден в профиле под любым аккаунтом пользователя
- **Covers:** `tests/Application/UseCase/User/Action/UserUpdateUseCaseTest::testAvatarBecomesGlobalFile`

#### Scenario: Файл ассета нельзя сделать аватаром
- **GIVEN** файл пользователя в текущем аккаунте привязан к ассету
- **WHEN** `PUT /api/users/{id}` с этим `avatarFileId`
- **THEN** `422 FILE_ALREADY_ATTACHED`; файл остаётся account-scoped и привязанным к ассету

#### Scenario: Глобальный файл нельзя прикрепить к ассету
- **GIVEN** файл-аватар пользователя с `account_id = NULL`
- **WHEN** `POST /api/assets` или `PUT /api/assets/{id}` с этим `imageFileIds`
- **THEN** `422 FILE_NOT_FOUND`

## Notes

- Состав файла — в [files](../spec.md); привязка к ассету — в [assets/images](../../assets/images/spec.md); обновление профиля — в [users/update](../../users/update/spec.md).
- Реализация: повышение — `UPDATE` статуса на `Permanent` в существующей транзакции (`FileLifecycleService::promote` для ассетов; `UserUpdateUseCase` дополнительно переводит аватар в глобальный файл `account_id = NULL`); `storageKey` иммутабелен (`files/{id}`), объект в storage не перемещается.
- Источники: `api/src/Application/UseCase/Asset/Action/AssetCreateUseCase.php`, `api/src/Application/UseCase/Asset/Action/AssetUpdateUseCase.php`, `api/src/Application/UseCase/User/Action/UserUpdateUseCase.php`, `api/src/Application/Policy/File/AttachFilePolicy.php`, `api/tests/Application/UseCase/Outbox/Action/OutboxRelayUseCaseTest.php`.
