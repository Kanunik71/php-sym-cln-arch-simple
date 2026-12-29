# Assets Images Specification

## Purpose

Изображения ассета: прикрепление собственных файлов, порядок и главное изображение, замена набора при обновлении.

## Requirements

### Requirement: Изображения — только свои файлы
The API SHALL при указании `imageFileIds` требовать account-scoped файлы текущего аккаунта, принадлежащие текущему пользователю: нет в аккаунте/удалён/глобальный — `422 FILE_NOT_FOUND`, чужой пользователь того же аккаунта — `422 UNAUTHORIZED_FILE_ACCESS`; статус повышается до `Permanent`; порядок задаёт `mainImage`; `PUT` заменяет набор, удалённые отвязываются и soft-deleted.

#### Scenario: Чужой файл
- **GIVEN** `imageFileIds` содержит файл другого пользователя текущего аккаунта
- **WHEN** создание или обновление ассета
- **THEN** `422 UNAUTHORIZED_FILE_ACCESS`
- **Covers:** `tests/Integration/Asset/AssetControllerTest::testCreateAssetWithForeignImageFileReturnsUnprocessableEntity`, `testUpdateAssetWithForeignImageFileReturnsUnprocessableEntity`, `tests/Application/UseCase/Asset/Action/AssetCreateUseCaseTest::testRollsBackAssetWhenFileAttachFails`

#### Scenario: Файл из другого аккаунта
- **GIVEN** `imageFileIds` содержит файл текущего пользователя, загруженный в другом аккаунте, или глобальный файл
- **WHEN** создание или обновление ассета в текущем аккаунте
- **THEN** `422 FILE_NOT_FOUND`; ассет не изменён

#### Scenario: Смена набора изображений
- **GIVEN** владелец обновляет ассет
- **WHEN** `PUT /api/assets/{id}` с новым списком `imageFileIds`
- **THEN** добавленные прикреплены (повышены при необходимости), отсутствующие отвязаны и soft-deleted, порядок задаёт `mainImage`

#### Scenario: Пустой набор изображений
- **GIVEN** владелец обновляет ассет
- **WHEN** `PUT /api/assets/{id}` с пустым `imageFileIds`
- **THEN** все изображения ассета отвязаны и soft-deleted; `mainImage` — `null`

## Notes

- Состав ассета и `mainImage` — в [assets](../spec.md); обновление — в [update](../update/spec.md); статусы файлов — в [files](../../files/spec.md).
- Повторы `uuid[]` (`imageFileIds`, `taskIds`) тихо нормализуются конструктором модели (уникальные, порядок первого вхождения) — см. [wire](../../wire/spec.md).
- Существование/владение/account-scope файлов проверяются под `FOR UPDATE` на `files` (последними в порядке локов) в `AssetCreateUseCase`/`AssetUpdateUseCase` через `FileAssignmentService::assertLockedAttachable`; при гонке с удалением файла возможна временная сирота `asset_file`, её удаляет `app:orphans:cleanup`. `Temporary` повышается до `Permanent`, `Permanent` допустим (файл можно переиспользовать).
- При удалении ассета или замене набора изображений UseCase пишет `FileDetachedEvent` в outbox; `FileDeleteUnreferencedUseCase` после commit'а и доставки события глобально лочит файл по id, проверяет ссылки других агрегатов (`asset_file`, `users.avatar_file_id`) и при их отсутствии мягко удаляет строку `files`; физическое удаление и `storage.purge` — `app:data:cleanup-deleted` по retention; иначе удаляется только связь.
- Источники: `api/src/Application/UseCase/Asset/Action/AssetCreateUseCase.php`, `api/src/Application/UseCase/Asset/Action/AssetUpdateUseCase.php`, `api/src/Application/Policy/File/AttachFilePolicy.php`, `api/src/Application/Port/File/FileRepositoryInterface.php`, `api/tests/Integration/Asset/AssetControllerTest.php`.
