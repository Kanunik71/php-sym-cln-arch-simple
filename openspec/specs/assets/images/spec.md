# Assets Images Specification

## Purpose

Изображения ассета: прикрепление собственных файлов, порядок и главное изображение, замена набора при обновлении.

## Requirements

### Requirement: Изображения — только свои файлы
The API SHALL при указании `imageFileIds` требовать, чтобы каждый файл принадлежал текущему пользователю (`422 UNAUTHORIZED_FILE_ACCESS` — ссылка из тела) и существовал (`422 FILE_NOT_FOUND` — несуществующая ссылка в теле); статус файла не проверяется (`Temporary` повышается до `Permanent` при привязке, `Permanent` допустим). Порядок файлов определяет позиции; первый файл — `mainImage`. `PUT` заменяет `imageFileIds` целиком (включая пустой список — все изображения удаляются); новые файлы прикрепляются, удалённые — удаляются из БД и storage.

#### Scenario: Чужой файл
- **GIVEN** `imageFileIds` содержит файл другого пользователя
- **WHEN** создание или обновление ассета
- **THEN** `422 UNAUTHORIZED_FILE_ACCESS`
- **Covers:** `tests/Integration/Asset/AssetControllerTest::testCreateAssetWithForeignImageFileReturnsUnprocessableEntity`, `testUpdateAssetWithForeignImageFileReturnsUnprocessableEntity`, `tests/Application/UseCase/Asset/Action/AssetCreateUseCaseTest::testRollsBackAssetWhenFileAttachFails`

#### Scenario: Смена набора изображений
- **GIVEN** владелец обновляет ассет
- **WHEN** `PUT /api/assets/{id}` с новым списком `imageFileIds`
- **THEN** добавленные прикреплены (повышены при необходимости), отсутствующие удалены из БД и storage; порядок задаёт `mainImage`

#### Scenario: Пустой набор изображений
- **GIVEN** владелец обновляет ассет
- **WHEN** `PUT /api/assets/{id}` с пустым `imageFileIds`
- **THEN** все изображения ассета удалены; `mainImage` — `null`

## Notes

- Состав ассета и `mainImage` — в [assets](../spec.md); обновление — в [update](../update/spec.md); статусы файлов — в [files](../../files/spec.md).
- Повторы `uuid[]` (`imageFileIds`, `taskIds`) тихо нормализуются конструктором модели (уникальные, порядок первого вхождения) — см. [wire](../../wire/spec.md).
- Существование и владение файлами проверяются без локов в PREPARE; при гонке с удалением файла возможна временная сирота `asset_file`, её удаляет `app:orphans:cleanup`. `Temporary` повышается до `Permanent`, `Permanent` допустим (файл можно переиспользовать).
- При удалении ассета или замене набора изображений UseCase пишет `FileDetachedEvent` в outbox; `FileDeleteUnreferencedUseCase` после commit'а удаляет строку `files` и (через `storage.purge`) объект storage, только если на файл не осталось ссылок других агрегатов (`asset_file`, `users.avatar_file_id`); иначе удаляется только связь.
- Источники: `api/src/Application/UseCase/Asset/Action/AssetCreateUseCase.php`, `api/src/Application/UseCase/Asset/Action/AssetUpdateUseCase.php`, `api/src/Application/Policy/File/AttachFilePolicy.php`, `api/src/Application/Port/File/FileRepositoryInterface.php`, `api/tests/Integration/Asset/AssetControllerTest.php`.
