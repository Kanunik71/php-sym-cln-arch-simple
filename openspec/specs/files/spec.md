# Files Specification

## Purpose

Домен файлов: загрузка изображения, хранение S3-объекта и метаданных, скачивание по подписанному URL, привязка к сущностям через таблицы связей, очистка временных upload-кандидатов. Поведение разложено по use-case'ам на подразделы: [upload](upload/spec.md), [download](download/spec.md), [cleanup](cleanup/spec.md).

## Requirements

### Requirement: Поля файла
The API SHALL хранить файл со следующими наблюдаемыми полями:

- `id` — uuid, 36 симв., уникальный
- `ownerId` — uuid владельца
- `originalName` — string ≤255
- `mimeType` — string ≤127
- `sizeBytes` — int > 0
- `createdAt`/`updatedAt` — date-time ATOM

Поля `accountId` и `status` у файла отсутствуют.

#### Scenario: Формат идентификационных полей
- **GIVEN** существует файл
- **WHEN** проверяются его идентификационные поля
- **THEN** `id` — 36-символьный UUID v7, `ownerId` — идентификатор загрузившего

### Requirement: Состав файла в ответе
The API SHALL возвращать файл в JSON-объекте с полями: `id` (uuid-строка), `ownerId` (uuid-строка), `originalName` (string), `mimeType` (string), `sizeBytes` (int), `createdAt` (date-time ATOM), `updatedAt` (date-time ATOM); ключ хранения и `status` в ответе не возвращаются.

#### Scenario: Форма файла в ответе
- **GIVEN** существует файл
- **WHEN** клиент читает метаданные файла
- **THEN** JSON содержит поля `id`, `ownerId`, `originalName`, `mimeType`, `sizeBytes`, `createdAt`, `updatedAt`; полей `storageKey`, `status`, `accountId` нет

### Requirement: Хранение файлов вне `public/`

The API SHALL хранить файлы в локальном каталоге вне `public/`; доступ к содержимому SHALL быть возможен только через контроллер (подписанный download URL, см. [download](download/spec.md)), прямой запрос к storage-пути через nginx SHALL давать отказ.

#### Scenario: Прямой доступ к storage

- **GIVEN** известен путь файла в каталоге storage
- **WHEN** запрос идёт через nginx без контроллера
- **THEN** файл недоступен

### Requirement: Владение файлом и множественные привязки
The API SHALL хранить у файла неизменяемого владельца `ownerId`; область аккаунта и глобальность у файла отсутствуют. Связи файла с сущностями хранятся в отдельных типизированных таблицах/колонках (`asset_file`, `users.avatar_file_id` и аналогичные для новых агрегатов). Один файл MAY быть привязан к нескольким сущностям; при привязке файл должен быть активен и принадлежать текущему пользователю (`422 UNAUTHORIZED_FILE_ACCESS` для чужого, `422 FILE_NOT_FOUND` для отсутствующего/удалённого). Аккаунт определяется сущностью-целью привязки, а не файлом.

#### Scenario: Чужой файл
- **GIVEN** пользователь пытается привязать файл другого пользователя
- **WHEN** создание/обновление ассета или установка аватара
- **THEN** `422 UNAUTHORIZED_FILE_ACCESS`; привязка не создаётся

#### Scenario: Один файл у нескольких сущностей
- **GIVEN** файл пользователя уже привязан к ассету
- **WHEN** этот же файл используется как аватар или в другом ассете
- **THEN** привязка разрешена; файл остаётся доступен через обе связи

#### Scenario: Аватар в профиле
- **GIVEN** у пользователя задан `avatar_file_id`
- **WHEN** клиент читает профиль
- **THEN** `avatar` содержит подписанный URL файла; дополнительные проверки прав на файл не выполняются

## Notes

- storage: `LocalFileStorageAdapter` (`FileStorageInterface`: `write`, `readStream`, `delete`, `exists`, `stat`, `move`); ключ `tmp/{uploadId}` — staging, после подтверждения объект переносится в иммутабельный `files/{id}`; каталог `app.file_storage.path`, вне `public/`, UUID без подписи не скачивается.
- Модель файла: `files` хранит `id`, `owner_id`, `original_name`, `mime_type`, `size_bytes`, `storage_key`, `created_at`, `updated_at`, `deleted_at`; `account_id` и `status` удалены. «Постоянный» файл — файл, на который есть ссылка в таблице привязок; «временный» кандидат — завершённая upload-сессия (`file_uploads.status = Completed`), ещё не привязанная и не пережившая TTL.
- Привязки: `asset_file` и `users.avatar_file_id` остаются отдельными типизированными связями; `FileRepositoryInterface::isReferenced()` — композиция `AssetFileReferenceProvider` и `UserAvatarReferenceProvider`. Привязка файла к ассету или установка аватара больше не меняет строку `files` (promote/global scope отсутствуют).
- Права при привязке: `AttachFilePolicy` проверяет только `ownerId === userId`; цель привязки проверяется политикой сущности (ассет — текущий аккаунт/владелец, аватар — self). Ограничение «файл ассета нельзя сделать аватаром» и ошибка `FILE_ALREADY_ATTACHED` удалены.
- Удаление: при отвязке UseCase пишет `FileDetachedEvent` (только `fileId`) в outbox; `FileDeleteUnreferencedUseCase` после commit'а/доставки в отдельной транзакции лочит строку `files` глобально по id (`FOR UPDATE`), проверяет `isReferenced(fileId)` по всем провайдерам и при отсутствии ссылок мягко удаляет строку (`FileLifecycleService::deleteUnreferenced`). Физическое удаление и `storage.purge` — `app:data:cleanup-deleted` по retention. Новый агрегат со ссылкой на `files` добавляет провайдер и индекс на колонку.
- Блокировки: `FileLockInterface` (`FOR UPDATE`) используется только `FileDeleteUnreferencedUseCase`; очистка upload-кандидатов (`FileCleanupUploadsUseCase`) файлы не лочит — читает активные через `FileRepositoryInterface::listByIds()` и удаляет без ссылок (только активные строки, soft-deleted остаются retention). Привязка к ассету/аватару проверяет владельца и активность файла без локов в PREPARE (`FileRepositoryInterface::listByIds` + `FileAssignmentService::assertAttachable`); гонка attach ↔ удаление/TTL cleanup допустима и может оставить временную сироту (`asset_file` или `users.avatar_file_id`), её чинит `app:orphans:cleanup`; чтение с сиротой отдаёт `200`, скачивание отсутствующего файла — `404 FILE_NOT_FOUND`.
- Ошибка чтения storage — `500` (отсутствующий объект — `404 FILE_NOT_FOUND`); ошибка доставки `storage.purge` запрос не роняет — интент помечается ошибкой в outbox и повторяется воркером.
- Реализация: `MIME` при подтверждении загрузки определяется сервером по содержимому (`LocalFileStorageAdapter::stat()` через `mime_content_type`) и сравнивается с заявленным; для S3-адаптера проверка будет через HeadObject/условия presigned PUT.
- Реализация: физическая чистка `DeletedCleanupUseCase` (`app:data:cleanup-deleted`) удаляет soft-deleted файлы и файлы, оставшиеся без ссылок после чистки аккаунта/пользователя, и пишет `storage.purge` в outbox; доставляет воркер `app:outbox:relay` (at-least-once). `FileDetachedEvent` объект storage не удаляет немедленно.
- Реализация: `Content-Disposition` строится через `HeaderUtils::makeDisposition` с санитизацией имени и `X-Content-Type-Options: nosniff`.
- Загрузка идёт через upload-сессию `file_uploads` (`account_id` текущего аккаунта): `init` создаёт `Pending`-сессию и подписанный URL на `tmp/{id}`, `PUT` пишет staging, `complete` проверяет `stat()` (размер/MIME), переносит объект `tmp/{id} → files/{id}` и создаёт owner-scoped строку `files`; `Completed`-сессия старше TTL удаляется `app:files:cleanup-uploads` вместе с файлом, только если файл не привязан. При удалении пользователя/участника/аккаунта не-`Completed` upload-сессии удаляются сразу с `storage.purge`; `Completed`-сессии остаются кандидатами до TTL или retention-чистки.
- Источники: `api/src/Presentation/Controller/File/LocalFileController.php`, `api/src/Application/UseCase/File/**`, `api/src/Application/Service/File/**`, `api/src/Application/Port/File/**`, `api/src/Application/Policy/File/**`, `api/src/Infrastructure/Persistence/Doctrine/Reference/**`, `api/src/Infrastructure/Storage/LocalFileStorageAdapter.php`, `api/tests/Integration/File/FileControllerTest.php`.
