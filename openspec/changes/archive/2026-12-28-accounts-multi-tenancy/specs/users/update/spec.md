# Users Update Spec Delta

## MODIFIED Requirements

### Requirement: Аватар только из своих файлов
The API SHALL при установке `avatarFileId` требовать файл пользователя в текущем аккаунте или глобальный: отсутствует/другой аккаунт — `422 FILE_NOT_FOUND`, чужой пользователь — `422 UNAUTHORIZED_FILE_ACCESS`, файл привязан к ассету — `422 FILE_ALREADY_ATTACHED`. Файл повышается до `Permanent` и становится глобальным (`account_id = NULL`), доступен из любого аккаунта; прежний аватар отвязывается и при отсутствии ссылок soft-deleted.

#### Scenario: Чужой файл
- **GIVEN** `avatarFileId` — файл другого пользователя
- **WHEN** `PUT /api/users/{id}`
- **THEN** `422` с `codeId = UNAUTHORIZED_FILE_ACCESS`
- **Covers:** `tests/Integration/User/UserControllerTest::testUpdateWithForeignAvatarFileReturnsUnprocessableEntity`

#### Scenario: Несуществующий файл
- **GIVEN** `avatarFileId` не существует
- **WHEN** `PUT /api/users/{id}`
- **THEN** `422` с `codeId = FILE_NOT_FOUND`
- **Covers:** `tests/Integration/User/UserControllerTest::testUpdateWithUnknownAvatarFileReturnsUnprocessableEntity`

#### Scenario: Файл из другого аккаунта
- **GIVEN** `avatarFileId` принадлежит текущему пользователю, но загружен в другом аккаунте и не является глобальным
- **WHEN** `PUT /api/users/{id}` с этим `avatarFileId`
- **THEN** `422 FILE_NOT_FOUND`; профиль не изменён
- **Covers:** `tests/Integration/User/UserControllerTest::testUpdateWithAvatarFromAnotherAccountReturnsUnprocessableEntity`

#### Scenario: Файл уже привязан к ассету
- **GIVEN** `avatarFileId` — файл текущего пользователя в текущем аккаунте, привязанный к ассету (`asset_file`)
- **WHEN** `PUT /api/users/{id}` с этим `avatarFileId`
- **THEN** `422 FILE_ALREADY_ATTACHED`; профиль и ассет не изменены
- **Covers:** `tests/Application/UseCase/User/Action/UserUpdateUseCaseTest::testRejectsAvatarFromFileAttachedToAsset`

#### Scenario: Аватар доступен из другого аккаунта
- **GIVEN** пользователь установил аватар под аккаунтом A
- **WHEN** его профиль читается под аккаунтом B
- **THEN** `avatar` содержит тот же файл и подписанный URL; файл остаётся после удаления аккаунта A

## ADDED Requirements

### Requirement: Событие обновления привязано к аккаунту
The API SHALL включать `accountId` текущего запроса в `UserUpdatedEvent`; доставка уведомления `user_updated` использует настройки пары пользователь+этот аккаунт.

#### Scenario: Событие обновления содержит аккаунт
- **GIVEN** пользователь обновляет профиль под аккаунтом A
- **WHEN** транзакция `PUT /api/users/{id}` закоммичена
- **THEN** в outbox записан `user.updated` с `accountId = A`; уведомление использует настройки пары пользователь+A
- **Covers:** `tests/Application/UseCase/User/Action/UserUpdateUseCaseTest::testEmitsAccountScopedUpdatedEvent`
