# Files Promote Spec Delta

## ADDED Requirements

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
