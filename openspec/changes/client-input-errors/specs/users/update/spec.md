# Spec Delta

## MODIFIED Requirements

### Requirement: Нормализация и валидация полей профиля

The API SHALL при записи профиля нормализовать и проверять поля: `email` — trim, lower-case, корректный адрес, ≤255 символов; `fname`, `lname`, `location.city` — trim, пусто → `null`, ≤100 символов; `phone` — E.164, ≤20 символов; `password` — 6..72 байта. Нарушение SHALL давать `422` с `codeId = VALIDATION_ERROR`. Невалидный формат `avatarFileId` (не UUID) — ошибка разбора и SHALL давать `400` с `codeId = VALIDATION_ERROR`.

#### Scenario: Некорректное значение поля

- **GIVEN** в запросе на запись профиля передано некорректное значение поля (`email`, `fname`, `lname`, `location.city`, `phone`, `password`)
- **WHEN** API принимает payload
- **THEN** `422` с `codeId = VALIDATION_ERROR`, профиль не изменён

#### Scenario: Невалидный формат avatarFileId

- **GIVEN** `avatarFileId` не является UUID
- **WHEN** `PUT /api/users/{id}`
- **THEN** `400` с `codeId = VALIDATION_ERROR`, профиль не изменён

### Requirement: Смена пароля отзывает все refresh-сессии

The API SHALL при непустом `password` в `PUT /api/users/{id}` заменить хэш пароля и отозвать все refresh-токены пользователя в той же транзакции; `password = null` — «не менять», пустая строка — `422` с `codeId = VALIDATION_ERROR`; длина пароля проверяется по правилам валидации профиля (см. требование «Нормализация и валидация полей профиля» в этом разделе).

#### Scenario: Смена пароля

- **GIVEN** у пользователя есть refresh-токены
- **WHEN** `PUT /api/users/{id}` с валидным паролем
- **THEN** все прежние refresh-токены отозваны той же транзакцией, что и сохранение нового хэша
- **Covers:** `tests/Integration/User/UserControllerTest::testPasswordChangeRevokesRefreshTokens`, `testCanUpdatePasswordAndLogin`, `tests/Application/Service/User/Action/UserUpdateServiceTest::testUpdatesPassword`

#### Scenario: Слишком короткий пароль

- **GIVEN** пароль короче 6 байт
- **WHEN** `PUT /api/users/{id}` со сменой пароля
- **THEN** `422` с `codeId = VALIDATION_ERROR`
- **Covers:** `tests/Integration/User/UserControllerTest::testUpdateRejectsShortPassword`

### Requirement: Аватар только из своих файлов

The API SHALL при установке `avatarFileId` требовать, чтобы файл существовал (`422` с `codeId = FILE_NOT_FOUND` — ссылка из тела) и принадлежал текущему пользователю (`403` с `codeId = UNAUTHORIZED_FILE_ACCESS` иначе); в ответе `avatarFileId` представлен полем `avatar` — объектом `{id, url}` (см. требование «Состав профиля в ответе» в [users](../spec.md)).

#### Scenario: Чужой файл

- **GIVEN** `avatarFileId` — файл другого пользователя
- **WHEN** `PUT /api/users/{id}`
- **THEN** `403` с `codeId = UNAUTHORIZED_FILE_ACCESS`

#### Scenario: Несуществующий файл

- **GIVEN** `avatarFileId` не существует
- **WHEN** `PUT /api/users/{id}`
- **THEN** `422` с `codeId = FILE_NOT_FOUND`
- **Covers:** `tests/Integration/User/UserControllerTest::testUpdateWithUnknownAvatarFileReturnsUnprocessableEntity`
