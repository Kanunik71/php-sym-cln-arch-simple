# Assets Images Specification

## Purpose

Изображения ассета: прикрепление собственных файлов, порядок и главное изображение, замена набора при обновлении.

## Requirements

### Requirement: Изображения — только свои файлы
The API SHALL при указании `imageFileIds` требовать активные файлы, принадлежащие текущему пользователю (`ownerId`): отсутствует/удалён — `422 FILE_NOT_FOUND`, чужой файл — `422 UNAUTHORIZED_FILE_ACCESS`; область аккаунта у файла отсутствует, поэтому один и тот же свой файл MAY использоваться в нескольких ассетах и как аватар; порядок задаёт `mainImage`; `PUT` заменяет набор, удалённые отвязываются и soft-deleted при отсутствии других ссылок.

#### Scenario: Чужой файл
- **GIVEN** `imageFileIds` содержит файл другого пользователя
- **WHEN** создание или обновление ассета
- **THEN** `422 UNAUTHORIZED_FILE_ACCESS`
- **Covers:** `tests/Integration/Asset/AssetControllerTest::testCreateAssetWithForeignImageFileReturnsUnprocessableEntity`, `testUpdateAssetWithForeignImageFileReturnsUnprocessableEntity`, `tests/Application/UseCase/Asset/Action/AssetCreateUseCaseTest::testRejectsForeignFileBeforeCreate`

#### Scenario: Файл из другого аккаунта
- **GIVEN** `imageFileIds` содержит файл текущего пользователя, загруженный в другом его аккаунте
- **WHEN** создание или обновление ассета в текущем аккаунте
- **THEN** файл прикреплён: аккаунт берётся из целевого ассета, а не из файла
- **Covers:** `tests/Integration/Asset/AssetControllerTest::testCreateAssetWithOwnFileFromAnotherAccountReturnsCreated`, `testUpdateAssetWithOwnFileFromAnotherAccountReturnsOk`

#### Scenario: Смена набора изображений
- **GIVEN** владелец обновляет ассет
- **WHEN** `PUT /api/assets/{id}` с новым списком `imageFileIds`
- **THEN** добавленные прикреплены, отсутствующие отвязаны, порядок задаёт `mainImage`

#### Scenario: Пустой набор изображений
- **GIVEN** владелец обновляет ассет
- **WHEN** `PUT /api/assets/{id}` с пустым `imageFileIds`
- **THEN** все изображения ассета отвязаны и soft-deleted при отсутствии ссылок; `mainImage` — `null`

## Notes

- Состав ассета и `mainImage` — в [assets](../spec.md); обновление — в [update](../update/spec.md); файлы — в [files](../../files/spec.md).
- Повторы `uuid[]` (`imageFileIds`, `taskIds`) тихо нормализуются конструктором модели (уникальные, порядок первого вхождения) — см. [wire](../../wire/spec.md).
- Существование/владение файлов проверяются в PREPARE без локов в `AssetCreateUseCase`/`AssetUpdateUseCase` через `FileRepositoryInterface::listByIds` и `FileAssignmentService::assertAttachable`. При гонке с удалением файла/очисткой upload-кандидата возможна временная сирота `asset_file`, её удаляет `app:orphans:cleanup`. Статус/promote файла отсутствуют; файл можно переиспользовать.
- При удалении ассета или замене набора изображений UseCase пишет `FileDetachedEvent` в outbox; `FileDeleteUnreferencedUseCase` после commit'а и доставки события глобально лочит файл по id, проверяет ссылки других агрегатов (`asset_file`, `users.avatar_file_id`) и при их отсутствии мягко удаляет строку `files`; физическое удаление и `storage.purge` — `app:data:cleanup-deleted` по retention; иначе удаляется только связь.
- Источники: `api/src/Application/UseCase/Asset/Action/AssetCreateUseCase.php`, `api/src/Application/UseCase/Asset/Action/AssetUpdateUseCase.php`, `api/src/Application/Policy/File/AttachFilePolicy.php`, `api/src/Application/Port/File/FileRepositoryInterface.php`, `api/tests/Integration/Asset/AssetControllerTest.php`.
