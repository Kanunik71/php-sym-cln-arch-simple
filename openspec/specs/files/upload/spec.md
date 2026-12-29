# Files Upload Specification

## Purpose

Двухшаговая загрузка файла через upload-сессию: инициализация с короткоживущим URL, загрузка в staging (`tmp/`), подтверждение с проверкой и переносом в постоянный ключ `files/{id}`.

## Requirements

### Requirement: Инициирование загрузки
The API SHALL по `POST /api/files/uploads` (JWT) с JSON `originalName`, `sizeBytes`, `mimeType` проверять MIME и размер (`UploadFilePolicy`: MIME из `image/jpeg`, `image/png`, `image/webp`, `image/gif`; `0 < sizeBytes ≤ 33 554 432`), создавать сессию загрузки `file_uploads` в статусе `Pending` с ключом `tmp/{uploadId}` и TTL 900 секунд и возвращать `201` `FileUploadTicketModel`: `{uploadId, key, url, method, headers, fields?, fileField?, expiresAt}`. Для `method = POST` (presigned POST) `fields` — поля формы `multipart/form-data`, `fileField` — имя последнего поля с файлом; для `method = PUT` оба поля отсутствуют. `url` — короткоживущий подписанный URL; локально ведёт на `PUT /api/files/uploads/{uploadId}?exp=&sig=`. Ошибки: `400` malformed payload, `422 VALIDATION_ERROR` (размер/MIME), `401` без JWT.

#### Scenario: Инициализация
- **GIVEN** аутентифицированный пользователь и допустимые `mimeType` и `sizeBytes`
- **WHEN** `POST /api/files/uploads`
- **THEN** `201`, тикет с `uploadId`, `key = tmp/{uploadId}`, `method = PUT`, `headers.Content-Type = mimeType`, `expiresAt`; создана сессия `Pending`
- **Covers:** `FileUploadInitUseCaseTest::testInitCreatesPendingSessionAndReturnsTicket`

#### Scenario: Нарушения лимитов
- **GIVEN** недопустимый MIME, размер ≤ 0 или > 32 MiB
- **WHEN** `POST /api/files/uploads`
- **THEN** `422 VALIDATION_ERROR`

### Requirement: Приём байтов по подписанному URL
The API SHALL принимать `PUT /api/files/uploads/{id}?exp=&sig=` без JWT: проверять HMAC-подпись и срок, статус `Pending` и неистёкшую сессию, писать тело запроса в staging-объект `tmp/{id}`. Успех — `204`; неверная или просроченная подпись — `403 UNAUTHORIZED_FILE_ACCESS`; неизвестная сессия — `404 FILE_NOT_FOUND`; не-Pending или истёкшая сессия — `422 VALIDATION_ERROR`.

#### Scenario: Загрузка в staging
- **GIVEN** выданный `url` из тикета и тело файла
- **WHEN** `PUT` по `url` без JWT
- **THEN** `204`, объект записан в `tmp/{id}`
- **Covers:** `FileControllerTest::testPresignedUploadFlow`, `FileUploadLocalReceiveUseCaseTest::testReceivesBytesIntoSignedStagingKey`

#### Scenario: Плохая подпись
- **GIVEN** запрос без `exp`/`sig` или с чужой подписью
- **WHEN** `PUT /api/files/uploads/{id}`
- **THEN** `403 UNAUTHORIZED_FILE_ACCESS`
- **Covers:** `FileControllerTest::testLocalUploadRejectsInvalidSignature`, `FileUploadLocalReceiveUseCaseTest::testRejectsInvalidSignature`

### Requirement: Подтверждение загрузки
The API SHALL по `POST /api/files/uploads/{id}/complete` (JWT владельца) проверять staging-объект `tmp/{id}` (`stat`: существует, размер равен `sizeBytes`, определённый MIME совпадает с заявленным и разрешён), переносить объект в `files/{id}`, создавать строку `files` с владельцем `ownerId` и тем же `id` и помечать сессию `Completed`. Успех — `201 FileViewModel`. Повторный `complete` для `Completed` идемпотентно возвращает тот же файл. Ошибка проверки — `422 VALIDATION_ERROR`, сессия помечается `Failed`; истёкшая сессия — `422 VALIDATION_ERROR`; чужая сессия — `403 UNAUTHORIZED_FILE_ACCESS`; неизвестная — `404 FILE_NOT_FOUND`.

#### Scenario: Успешное подтверждение
- **GIVEN** объект загружен в `tmp/{id}` и соответствует заявленным параметрам
- **WHEN** `POST /api/files/uploads/{id}/complete` владельцем
- **THEN** `201`, `FileViewModel` (`id = uploadId`), объект перенесён в `files/{id}`, `tmp/{id}` удалён
- **Covers:** `FileControllerTest::testPresignedUploadFlow`, `FileUploadConfirmUseCaseTest::testConfirmMovesObjectAndCreatesFile`

#### Scenario: MIME не совпал
- **GIVEN** заявлен один MIME, а загружены байты другого типа
- **WHEN** `POST /api/files/uploads/{id}/complete`
- **THEN** `422 VALIDATION_ERROR`, сессия `Failed`, строка `files` не создана
- **Covers:** `FileControllerTest::testCompleteRejectsMimeMismatch`, `FileUploadConfirmUseCaseTest::testConfirmFailsOnMimeMismatch`

### Requirement: Загрузка в контексте аккаунта
The API SHALL привязывать upload-сессию к текущему аккаунту: `POST /api/files/uploads` и `POST /api/files/uploads/{id}/complete` требуют JWT с активным аккаунтом; сессия создаётся с `account_id` текущего аккаунта; завершение сессии другого аккаунта — `404 FILE_NOT_FOUND`; публичный `PUT` по подписанному URL остаётся без JWT, но работает только для существующей сессии. Созданный файл хранит владельца `ownerId` и не хранит `account_id`; область аккаунта появляется только при привязке файла к сущности.

#### Scenario: Загрузка в аккаунте
- **GIVEN** пользователь под аккаунтом A
- **WHEN** `POST /api/files/uploads`, `PUT` по подписанному URL и `complete`
- **THEN** `201`; сессия привязана к аккаунту A; созданный файл принадлежит пользователю и может быть привязан в любом его аккаунте
- **Covers:** `tests/Integration/File/FileControllerTest::testPresignedUploadFlow`

#### Scenario: Завершение сессии другого аккаунта
- **GIVEN** upload-сессия создана в аккаунте A
- **WHEN** `POST /api/files/uploads/{id}/complete` под аккаунтом B
- **THEN** `404 FILE_NOT_FOUND`; файл не создан

## Notes

- Ключ `tmp/{uploadId}` — staging; после подтверждения ключ `files/{id}` иммутабелен.
- Реализация: `FileStorageInterface` расширен `stat()` и `move()`; локальный адаптер `LocalFileStorageAdapter` возвращает тикет через `LocalFileUploadTicketProvider` (HMAC `FileUploadSignature`), S3-адаптер позже реализует те же порты (`FileStorageInterface`, `FileUploadTicketProviderInterface`) без изменений Application.
- Контракты файлов backend-agnostic: `FileUploadTicketProviderInterface` только выдаёт тикет (без проверки подписи), `FileUploadSignatureVerifierInterface` проверяет локальный upload-URL; `FileDownloadUrlProviderInterface` только строит URL, `FileDownloadSignatureVerifierInterface` проверяет локальный download-URL. Локальные реализации — в Infrastructure; S3-адаптеры реализуют только builder/ticket/storage-порты, подпись и скачивание идут напрямую через S3. Контракт тикета поддерживает presigned POST (`fields`, `fileField`).
- Реализация: локальный `PUT` пишет тело без ограничения размера на этапе записи; проверка размера/MIME — в `complete` через `stat()`; для S3 эти проверки будут через HeadObject/условия presigned PUT.
- Сессии `Pending`/`Failed`/зависшие `Confirming`/старые `Completed` удаляет `app:files:cleanup-uploads` (см. [cleanup](../cleanup/spec.md)); на S3 дополнительно lifecycle-правило на `tmp/`.
- Реализация: upload-сессия хранит `account_id NOT NULL` текущего аккаунта; `init`/`complete` работают в контексте аккаунта, `complete` создаёт owner-scoped файл без `account_id`; повторный `complete` после удаления сессии возвращает файл по id, если он принадлежит пользователю.
- Источники: `api/src/Presentation/Controller/File/FileUploadController.php`, `api/src/Presentation/Controller/File/LocalFileController.php`, `api/src/Application/UseCase/File/Action/FileUploadInitUseCase.php`, `FileUploadLocalReceiveUseCase.php`, `FileUploadConfirmUseCase.php`, `api/src/Application/Model/File/FileUploadModel.php`, `api/src/Infrastructure/Routing/LocalFileUploadTicketProvider.php`, `api/tests/Integration/File/FileControllerTest.php`.
