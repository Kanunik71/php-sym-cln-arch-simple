# Files Specification

## Purpose

Домен файлов: загрузка изображения как временного, повышение до постоянного при привязке, скачивание по подписанному URL, очистка просроченных временных файлов. Поведение разложено по use-case'ам на подразделы: [upload](upload/spec.md), [promote](promote/spec.md), [download](download/spec.md), [cleanup](cleanup/spec.md).

## Requirements

### Requirement: Поля файла
The API SHALL хранить файл со следующими наблюдаемыми полями:

- `id` — uuid, 36 симв., уникальный
- `ownerId` — uuid владельца
- `originalName` — string ≤255
- `mimeType` — string ≤127
- `sizeBytes` — int > 0
- `status` — `Temporary` | `Permanent`
- `createdAt`/`updatedAt` — date-time ATOM

#### Scenario: Формат идентификационных полей
- **GIVEN** существует файл
- **WHEN** проверяются его идентификационные поля
- **THEN** `id` — 36-символьный UUID v7, `ownerId` — идентификатор загрузившего, `status` — одно из двух значений

### Requirement: Состав файла в ответе
The API SHALL возвращать файл в JSON-объекте с полями: `id` (uuid-строка), `ownerId` (uuid-строка), `originalName` (string), `mimeType` (string), `sizeBytes` (int), `status` (`Temporary`|`Permanent`), `createdAt` (date-time ATOM), `updatedAt` (date-time ATOM); ключ хранения в ответе не возвращается.

#### Scenario: Форма файла в ответе
- **GIVEN** существует файл
- **WHEN** клиент читает метаданные файла
- **THEN** JSON содержит поля `id`, `ownerId`, `originalName`, `mimeType`, `sizeBytes`, `status`, `createdAt`, `updatedAt`; поля `storageKey` нет

### Requirement: Хранение файлов вне `public/`

The API SHALL хранить файлы в локальном каталоге вне `public/`; доступ к содержимому SHALL быть возможен только через контроллер (подписанный download URL, см. [download](download/spec.md)), прямой запрос к storage-пути через nginx SHALL давать отказ.

#### Scenario: Прямой доступ к storage

- **GIVEN** известен путь файла в каталоге storage
- **WHEN** запрос идёт через nginx без контроллера
- **THEN** файл недоступен

## Notes

- storage: `LocalFileStorageAdapter` (`FileStorageInterface`: `write`, `readStream`, `delete`, `exists`, `stat`, `move`); ключ `tmp/{uploadId}` — staging, после подтверждения объект переносится в иммутабельный `files/{id}`; строки, созданные до этой схемы, могут иметь `tmp/{id}`/`permanent/{id}`; каталог `app.file_storage.path`, вне `public/`, UUID без подписи не скачивается.
- Отвязка/удаление: при отвязке UseCase пишет `FileDetachedEvent` в outbox; обработчик (`FileDeleteUnreferencedUseCase`) в отдельной транзакции лочит строку `files` `FOR UPDATE`, проверяет `isReferenced(fileId)` (провайдеры `FileReferenceProviderInterface`: `AssetFileReferenceProvider`, `UserAvatarReferenceProvider`, без исключений) и при отсутствии ссылок удаляет строку БД + пишет `storage.purge` в outbox. Новый агрегат со ссылкой на `files` добавляет провайдер и тест «keeps file referenced by X».
- Ошибка чтения storage — `500` (отсутствующий объект — `404 FILE_NOT_FOUND`); ошибка доставки `storage.purge` запрос не роняет — интент помечается ошибкой в outbox и повторяется воркером.
- Реализация: `MIME` при подтверждении загрузки определяется сервером по содержимому (`LocalFileStorageAdapter::stat()` через `mime_content_type`) и сравнивается с заявленным; для S3-адаптера проверка будет через HeadObject/условия presigned PUT.
- Реализация: при очистке временных файлов строка БД удаляется в транзакции, удаление из storage — интент `storage.purge` в outbox (доставляет воркер `app:outbox:relay`).
- Реализация: `purge` при удалении — интент `storage.purge` в outbox внутри транзакции; доставляет воркер `app:outbox:relay` (at-least-once).
- Реализация: `Content-Disposition` строится через `HeaderUtils::makeDisposition` с санитизацией имени и `X-Content-Type-Options: nosniff`.
- Ссылки на файл проверяются в `FileDeleteUnreferencedUseCase` после commit'а отвязки под локом `files` (`isReferenced`, провайдеры `FileReferenceProviderInterface`: `AssetFileReferenceProvider`, `UserAvatarReferenceProvider`): при наличии ссылки из другого агрегата строка и объект storage не удаляются. Загрузка идёт через upload-сессию `file_uploads`: `init` создаёт `Pending`-сессию и подписанный URL на `tmp/{id}`, `PUT` пишет staging, `complete` проверяет `stat()` (размер/MIME), переносит объект `tmp/{id} → files/{id}` и создаёт строку `files` (`Temporary`); stale-сессии удаляет `app:files:cleanup-uploads`. Привязка файлов не лочит `files`: существование и владение проверяются до транзакции; при гонке с удалением файла возможна временная сирота, её удаляет `app:orphans:cleanup`. При удалении аккаунта (`UserDeleteUseCase`) `users.avatar_file_id` явно обнуляется через `UserAvatarLinkInterface::clearByFileIds()` (внешних ключей нет), поэтому фоновая пакетная очистка файлов (`FileLifecycleService::deleteBatch()`) удаляет файлы уже без ссылок-аватаров.
- Источники: `api/src/Presentation/Controller/File/LocalFileController.php`, `api/src/Application/UseCase/File/**`, `api/src/Application/Service/File/**`, `api/src/Policy/File/**`, `api/src/Infrastructure/Persistence/Doctrine/Reference/**`, `api/src/Infrastructure/Storage/LocalFileStorageAdapter.php`, `api/tests/Integration/File/FileControllerTest.php`.
