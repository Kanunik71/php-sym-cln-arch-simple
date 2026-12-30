# Users Update Specification

## Purpose

Обновление собственного профиля: полная замена данных профиля (`PUT /api/users/{id}`), смена пароля с отзывом refresh-сессий и установка аватара из собственных файлов.

## Requirements

### Requirement: Обновление своего профиля
The API SHALL разрешать `PUT /api/users/{id}` только самому пользователю и выполнять полную замену профиля по валидному payload'у профиля; успех — `200` с JSON-объектом обновлённого профиля (состав — в требовании «Состав профиля в ответе» в [users](../spec.md)) и публикация события обновления пользователя; попытка изменить чужой профиль — `403` с `codeId = UNAUTHORIZED_USER_ACCESS`.

#### Scenario: Обновление self
- **GIVEN** пользователь обновляет свой профиль
- **WHEN** `PUT /api/users/{id}` с валидным payload'ом профиля
- **THEN** `200`, обновлённый профиль, опубликовано событие обновления пользователя
- **Covers:** `tests/Integration/User/UserControllerTest::testUpdateUserReturnsOk`, `tests/Application/UseCase/User/Action/UserUpdateUseCaseTest::testUpdatesOwnProfile`

#### Scenario: Чужой профиль
- **GIVEN** пользователь пытается изменить другого
- **WHEN** `PUT /api/users/{id}`
- **THEN** `403` с `codeId = UNAUTHORIZED_USER_ACCESS`
- **Covers:** `tests/Integration/User/UserControllerTest::testCannotUpdateAnotherUser`, `tests/Application/UseCase/User/Action/UserUpdateUseCaseTest::testThrowsWhenUpdatingAnotherUser`

### Requirement: Поля запроса профиля
The API SHALL принимать на `PUT /api/users/{id}` payload профиля с полями: `fname`, `lname`, `password`, `location` (`{city}`), `avatarFileId`, `phone`; все поля опциональны. Поле `email` не принимается и игнорируется, если передано в теле.

#### Scenario: Email в теле игнорируется
- **GIVEN** `PUT /api/users/{id}` с полем `email` в payload
- **WHEN** API принимает payload
- **THEN** `200`, email пользователя остаётся прежним (и в ответе, и в БД)
- **Covers:** `tests/Integration/User/UserControllerTest::testUpdateIgnoresEmailField`, `tests/Application/Model/User/UserUpdateModelTest::testFromArrayIgnoresEmailField`

### Requirement: Нормализация и валидация полей профиля
The API SHALL при записи профиля нормализовать и проверять поля: `fname`, `lname`, `location.city` — trim, пусто → `null`, ≤100 символов; `phone` — E.164, ≤20 символов; `password` — 6..72 байта. Нарушение SHALL давать `422` с `codeId = VALIDATION_ERROR`. Невалидный формат `avatarFileId` (не UUID) — ошибка разбора и SHALL давать `400` с `codeId = VALIDATION_ERROR`. `email` не меняется.

#### Scenario: Некорректное значение поля
- **GIVEN** в запросе на запись профиля передано некорректное значение поля (`fname`, `lname`, `location.city`, `phone`, `password`)
- **WHEN** API принимает payload
- **THEN** `422` с `codeId = VALIDATION_ERROR`, профиль не изменён

#### Scenario: Невалидный формат avatarFileId
- **GIVEN** `avatarFileId` не является UUID
- **WHEN** `PUT /api/users/{id}`
- **THEN** `400` с `codeId = VALIDATION_ERROR`, профиль не изменён

### Requirement: Незаполненные необязательные поля
The API SHALL сохранять незаполненные необязательные поля профиля (`fname`, `lname`, `location.city`, `phone`) как `null`, а обязательные (`id`, `email`, `createdAt`) — заполненными.

#### Scenario: Пустые необязательные поля
- **GIVEN** пользователь создан без `fname`, `lname`, `city`, `phone`
- **WHEN** профиль сохранён
- **THEN** `fname`, `lname`, `city`, `phone` равны `null`, а `id`, `email`, `createdAt` заполнены

### Requirement: Полная замена профиля
The API SHALL обнулять отсутствующие или пустые `fname`, `lname`, `location`, `phone` при `PUT`; ограничения и нормализация полей — по правилам валидации профиля (см. требование «Нормализация и валидация полей профиля» в этом разделе). `email` неизменяем после регистрации.

#### Scenario: Очистка полей при полной замене
- **GIVEN** `PUT` без `fname`/`lname`/`location`/`phone` или с `null`/пустой строкой
- **WHEN** сохранение профиля
- **THEN** соответствующие поля обнуляются (полная замена)
- **Covers:** `tests/Application/UseCase/User/Action/UserUpdateUseCaseTest::testClearsOptionalFields`

### Requirement: Email неизменяем
The API SHALL сохранять email пользователя неизменным при `PUT /api/users/{id}`: переданное поле `email` игнорируется; `409 USER_ALREADY_EXISTS` на `PUT` не возвращается.

#### Scenario: Попытка сменить email
- **GIVEN** `PUT /api/users/{id}` с полем `email` в payload
- **WHEN** API принимает payload
- **THEN** `200`, email не изменён
- **Covers:** `tests/Integration/User/UserControllerTest::testUpdateIgnoresEmailField`, `tests/Application/UseCase/User/Action/UserUpdateUseCaseTest::testKeepsEmailUnchanged`

### Requirement: Смена пароля отзывает все refresh-сессии
The API SHALL при непустом `password` в `PUT /api/users/{id}` заменить хэш пароля и отозвать все refresh-токены пользователя в той же транзакции; `password = null` — «не менять», пустая строка — `422` с `codeId = VALIDATION_ERROR`; длина пароля проверяется по правилам валидации профиля (см. требование «Нормализация и валидация полей профиля» в этом разделе).

#### Scenario: Смена пароля
- **GIVEN** у пользователя есть refresh-токены
- **WHEN** `PUT /api/users/{id}` с валидным паролем
- **THEN** все прежние refresh-токены отозваны той же транзакцией, что и сохранение нового хэша
- **Covers:** `tests/Integration/User/UserControllerTest::testPasswordChangeRevokesRefreshTokens`, `testCanUpdatePasswordAndLogin`, `tests/Application/UseCase/User/Action/UserUpdateUseCaseTest::testUpdatesPassword`

#### Scenario: Слишком короткий пароль
- **GIVEN** пароль короче 6 байт
- **WHEN** `PUT /api/users/{id}` со сменой пароля
- **THEN** `422` с `codeId = VALIDATION_ERROR`
- **Covers:** `tests/Integration/User/UserControllerTest::testUpdateRejectsShortPassword`

### Requirement: Аватар только из своих файлов
The API SHALL при установке или смене `avatarFileId` (значение отличается от текущего `avatar_file_id`) требовать активный файл, принадлежащий текущему пользователю (`ownerId`): отсутствует/удалён — `422 FILE_NOT_FOUND`, чужой пользователь — `422 UNAUTHORIZED_FILE_ACCESS`. Если переданный `avatarFileId` совпадает с текущим аватаром, владелец и активность файла повторно не проверяются. Файл не имеет account-scope и может одновременно быть привязан к ассетам; отдельной проверки привязки к `asset_file` нет. Установка аватара сохраняет `avatar_file_id` без изменения строки файла; прежний аватар отвязывается и при отсутствии других ссылок soft-deleted.

#### Scenario: Чужой файл
- **GIVEN** `avatarFileId` — файл другого пользователя, отличающийся от текущего аватара
- **WHEN** `PUT /api/users/{id}`
- **THEN** `422` с `codeId = UNAUTHORIZED_FILE_ACCESS`
- **Covers:** `tests/Integration/User/UserControllerTest::testUpdateWithForeignAvatarFileReturnsUnprocessableEntity`

#### Scenario: Аватар не изменился
- **GIVEN** текущий аватар пользователя — файл другого пользователя
- **WHEN** `PUT /api/users/{id}` с тем же `avatarFileId`
- **THEN** `200`, профиль обновлён, аватар остаётся прежним; владелец и активность файла не перепроверяются
- **Covers:** `tests/Application/UseCase/User/Action/UserUpdateUseCaseTest::testSkipsForeignAvatarOwnerCheckWhenAvatarIsUnchanged`

#### Scenario: Несуществующий файл
- **GIVEN** `avatarFileId` не существует
- **WHEN** `PUT /api/users/{id}`
- **THEN** `422` с `codeId = FILE_NOT_FOUND`
- **Covers:** `tests/Integration/User/UserControllerTest::testUpdateWithUnknownAvatarFileReturnsUnprocessableEntity`

#### Scenario: Файл из другого аккаунта
- **GIVEN** `avatarFileId` принадлежит текущему пользователю и загружен в другом его аккаунте
- **WHEN** `PUT /api/users/{id}` с этим `avatarFileId` в текущем аккаунте
- **THEN** `200`; профиль содержит этот аватар (файл не привязан к аккаунту)
- **Covers:** `tests/Integration/User/UserControllerTest::testUpdateWithAvatarFromAnotherOwnAccountSucceeds`

#### Scenario: Файл уже привязан к ассету
- **GIVEN** `avatarFileId` — файл текущего пользователя, привязанный к ассету (`asset_file`)
- **WHEN** `PUT /api/users/{id}` с этим `avatarFileId`
- **THEN** `200`; файл одновременно остаётся в `asset_file` и становится аватаром
- **Covers:** `tests/Application/UseCase/User/Action/UserUpdateUseCaseTest::testAllowsAvatarFileAttachedToAsset`

#### Scenario: Аватар доступен из другого аккаунта
- **GIVEN** пользователь установил аватар под аккаунтом A
- **WHEN** его профиль читается под аккаунтом B
- **THEN** `avatar` содержит тот же файл и подписанный URL; файл не зависит от аккаунта и остаётся после удаления аккаунта A
- **Covers:** `tests/Integration/User/UserControllerTest::testAvatarVisibleAcrossAccounts`

### Requirement: Событие обновления привязано к аккаунту
The API SHALL включать `accountId` текущего запроса в `UserUpdatedEvent`; доставка уведомления `user_updated` использует настройки пары пользователь+этот аккаунт.

#### Scenario: Событие обновления содержит аккаунт
- **GIVEN** пользователь обновляет профиль под аккаунтом A
- **WHEN** транзакция `PUT /api/users/{id}` закоммичена
- **THEN** в outbox записан `user.updated` с `accountId = A`; уведомление использует настройки пары пользователь+A
- **Covers:** `tests/Application/UseCase/User/Action/UserUpdateUseCaseTest::testEmitsAccountScopedUpdatedEvent`

## Notes

- Политика пароля и её границы описаны в [auth](../../auth/spec.md); здесь — только поведение `PUT /api/users/{id}`.
- Реализация: `avatarFileId` проверяется на соответствие виду 36 hex-символов и дефисов; строка такого вида, не разбираемая как UUID, приводит к `400` при сохранении.
- Реализация: `UserUpdateUseCase` в PREPARE без локов вызывает `FileAssignmentService::prepare($user->getFileIds(), $model->getFileIds(), $userId)` — diff и проверка только `addedFileIds` (при смене аватара; неизменённый аватар повторно не проверяется): владелец `422 UNAUTHORIZED_FILE_ACCESS`, активность `422 FILE_NOT_FOUND`; `removedFileIds` того же diff отвязываются в транзакции. В одной транзакции лочит пользователя `FOR UPDATE`, сохраняет профиль, отзывает refresh-сессии при смене пароля, пишет `FileDetachedEvent` (только `fileId`) на прежний аватар и `UserUpdatedEvent` с `accountId` в outbox. Строка файла при установке аватара не меняется (account-scope/global/promote отсутствуют). Гонка с удалением файла/TTL cleanup допустима: временная сирота `users.avatar_file_id` очищается `app:orphans:cleanup`. `FileDeleteUnreferencedUseCase` после доставки outbox мягко удаляет отвязанный файл при отсутствии ссылок; `storage.purge` и физическая чистка — по retention (`app:data:cleanup-deleted`). Доставку выполняет воркер `app:outbox:relay`.
- Реализация: self-доступ проверяется до загрузки пользователя (чужой id — `403` без запроса в БД, независимо от существования). В транзакции `PUT` строка пользователя лочится `FOR UPDATE` и существование active-строки перепроверяется: конкурентное soft delete, успевшее закоммититься, даёт `404 USER_NOT_FOUND` вместо записи в удалённую строку.
- Soft-deleted пользователь не обновляется: `findById` скрывает его и отдаёт `404 USER_NOT_FOUND`; чужой `avatarFileId` отклоняется по владельцу (`422 UNAUTHORIZED_FILE_ACCESS`), отсутствующий/удалённый файл — `422 FILE_NOT_FOUND`.
