# Files Specification

## Purpose

Домен файлов: загрузка изображения как временного, повышение до постоянного при привязке, скачивание по подписанному URL, очистка просроченных временных файлов; account-scoped файлы и глобальные файлы пользователя (аватары). Поведение разложено по use-case'ам на подразделы: [upload](upload/spec.md), [promote](promote/spec.md), [download](download/spec.md), [cleanup](cleanup/spec.md).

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

### Requirement: Scope файла: аккаунт или глобальный пользователь
The API SHALL хранить у файла владельца `ownerId` и область: account-scoped файл (`account_id` заполнен) либо глобальный файл пользователя (`account_id = NULL`, например аватар). Account-scoped файлы видны только в своём аккаунте; глобальные файлы принадлежат пользователю и доступны из любого аккаунта по подписанному URL, но не видны в account-scoped операциях (не прикрепляются к ассетам/задачам). Состав файла в ответе не меняется.

#### Scenario: Файл другого аккаунта не виден
- **GIVEN** файл загружен в аккаунте A
- **WHEN** account-scoped операция (привязка изображением, получение в ассете) выполняется в аккаунте B
- **THEN** файл считается отсутствующим: `422 FILE_NOT_FOUND`

#### Scenario: Глобальный аватар доступен из любого аккаунта
- **GIVEN** файл назначен аватаром пользователя
- **WHEN** профиль читается под любым аккаунтом пользователя
- **THEN** `avatar` содержит тот же файл и подписанный URL; удаление исходного аккаунта файл не удаляет
- **Covers:** `tests/Integration/User/UserControllerTest::testAvatarVisibleAcrossAccounts`

## Notes

- storage: `LocalFileStorageAdapter` (`FileStorageInterface`: `write`, `readStream`, `delete`, `exists`, `stat`, `move`); ключ `tmp/{uploadId}` — staging, после подтверждения объект переносится в иммутабельный `files/{id}`; каталог `app.file_storage.path`, вне `public/`, UUID без подписи не скачивается.
- Scope: `FileModel` хранит nullable `accountId`: account-scoped файлы имеют `account_id`, глобальные файлы пользователя (аватары) — `account_id = NULL`. Account-scoped lookup/мутации/локи идут по `(id, accountId)`; глобальные файлы доступны из любого аккаунта по подписанному URL/в профиле, но не прикрепляются к ассетам (`422 FILE_NOT_FOUND`). Удаление аккаунта глобальные аватары не затрагивает.
- Отвязка/удаление: при отвязке UseCase пишет `FileDetachedEvent` (только `fileId`) в outbox; `FileDeleteUnreferencedUseCase` после commit'а/доставки в отдельной транзакции лочит строку `files` глобально по id (`FOR UPDATE`), проверяет `isReferenced(fileId)` (провайдеры `FileReferenceProviderInterface`: `AssetFileReferenceProvider`, `UserAvatarReferenceProvider`, без исключений) и при отсутствии ссылок мягко удаляет строку (`FileLifecycleService::deleteUnreferenced`). Физическое удаление и `storage.purge` — `app:data:cleanup-deleted` по retention. Новый агрегат со ссылкой на `files` добавляет провайдер и тест «keeps file referenced by X».
- Блокировки: `FileLockInterface` лочит файлы глобально по id (account-scoped и глобальные аватары). `AssetCreateUseCase`/`AssetUpdateUseCase` и `UserUpdateUseCase` берут `FOR UPDATE` на `files` последними в порядке `users → tasks → task_groups → assets → files` и под локом проверяют `account_id`/владение/`isAttachedToAsset`, защищая гонку «привязка `imageFileIds` ↔ назначение аватаром». Установка аватара делает файл глобальным `Permanent` (`account_id = NULL`); файл, привязанный к `asset_file`, аватаром назначить нельзя (`422 FILE_ALREADY_ATTACHED`); глобальный файл к ассету не прикрепить (`422 FILE_NOT_FOUND`).
- Ошибка чтения storage — `500` (отсутствующий объект — `404 FILE_NOT_FOUND`); ошибка доставки `storage.purge` запрос не роняет — интент помечается ошибкой в outbox и повторяется воркером.
- Реализация: `MIME` при подтверждении загрузки определяется сервером по содержимому (`LocalFileStorageAdapter::stat()` через `mime_content_type`) и сравнивается с заявленным; для S3-адаптера проверка будет через HeadObject/условия presigned PUT.
- Реализация: при очистке временных файлов активные `Temporary`-строки удаляются атомарным батчем (`deleteExpiredTemporaryBatch`, `FOR UPDATE SKIP LOCKED`) в транзакции, удаление из storage — интент `storage.purge` в outbox (доставляет воркер `app:outbox:relay`); soft-deleted файлы не трогаются до retention.
- Реализация: физическая чистка `DeletedCleanupUseCase` (`app:data:cleanup-deleted`) удаляет soft-deleted файлы (и account-scoped деревья удалённых аккаунтов) и пишет `storage.purge` в outbox; доставляет воркер `app:outbox:relay` (at-least-once). `FileDetachedEvent` объект storage не удаляет немедленно.
- Реализация: `Content-Disposition` строится через `HeaderUtils::makeDisposition` с санитизацией имени и `X-Content-Type-Options: nosniff`.
- Загрузка идёт через upload-сессию `file_uploads` (`account_id` текущего аккаунта): `init` создаёт `Pending`-сессию и подписанный URL на `tmp/{id}`, `PUT` пишет staging, `complete` проверяет `stat()` (размер/MIME), переносит объект `tmp/{id} → files/{id}` и создаёт account-scoped строку `files` (`Temporary`); stale-сессии удаляет `app:files:cleanup-uploads`. При удалении пользователя/участника/аккаунта upload-сессии удаляются сразу с `storage.purge` для не-`Completed`; глобальные аватары от удаления аккаунта не зависят.
- Источники: `api/src/Presentation/Controller/File/LocalFileController.php`, `api/src/Application/UseCase/File/**`, `api/src/Application/Service/File/**`, `api/src/Application/Port/File/**`, `api/src/Application/Policy/File/**`, `api/src/Infrastructure/Persistence/Doctrine/Reference/**`, `api/src/Infrastructure/Storage/LocalFileStorageAdapter.php`, `api/tests/Integration/File/FileControllerTest.php`.
