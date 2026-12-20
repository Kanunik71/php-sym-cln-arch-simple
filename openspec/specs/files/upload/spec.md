# Files Upload Specification

## Purpose

Двухшаговая загрузка файла через upload-сессию: инициализация с короткоживущим URL, загрузка в staging (`tmp/`), подтверждение с проверкой и переносом в постоянный ключ `files/{id}`.

## Requirements

### Requirement: Инициирование загрузки
The API SHALL по `POST /api/files/uploads` (JWT) с JSON `originalName`, `sizeBytes`, `mimeType`, `checksumSha256?` проверять MIME и размер (`UploadFilePolicy`: MIME из `image/jpeg`, `image/png`, `image/webp`, `image/gif`; `0 < sizeBytes ≤ 10 485 760`; `checksumSha256` — 64 hex-символа), создавать сессию загрузки `file_uploads` в статусе `Pending` с ключом `tmp/{uploadId}` и TTL 900 секунд и возвращать `201` `FileUploadTicketModel`: `{uploadId, key, url, method, headers, expiresAt}`. `url` — короткоживущий подписанный URL; локально ведёт на `PUT /api/files/uploads/{uploadId}?exp=&sig=`. Ошибки: `400` malformed payload, `422 VALIDATION_ERROR` (размер/MIME/чексумма), `401` без JWT.

#### Scenario: Инициализация
- **GIVEN** аутентифицированный пользователь и допустимые `mimeType` и `sizeBytes`
- **WHEN** `POST /api/files/uploads`
- **THEN** `201`, тикет с `uploadId`, `key = tmp/{uploadId}`, `method = PUT`, `headers.Content-Type = mimeType`, `expiresAt`; создана сессия `Pending`
- **Covers:** `FileUploadInitUseCaseTest::testInitCreatesPendingSessionAndReturnsTicket`

#### Scenario: Нарушения лимитов
- **GIVEN** недопустимый MIME, размер ≤ 0 или > 10 MiB, либо неверный формат `checksumSha256`
- **WHEN** `POST /api/files/uploads`
- **THEN** `422 VALIDATION_ERROR` (для формата — `400`)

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
The API SHALL по `POST /api/files/uploads/{id}/complete` (JWT владельца) проверять staging-объект `tmp/{id}` (`stat`: существует, размер равен `sizeBytes`, определённый MIME совпадает с заявленным и разрешён, SHA-256 совпадает с `checksumSha256` если он задан), переносить объект в `files/{id}`, создавать строку `files` со статусом `Temporary` с тем же `id` и помечать сессию `Completed`. Успех — `201 FileViewModel`. Повторный `complete` для `Completed` идемпотентно возвращает тот же файл. Ошибка проверки — `422 VALIDATION_ERROR`, сессия помечается `Failed`; истёкшая сессия — `422 VALIDATION_ERROR`; чужая сессия — `403 UNAUTHORIZED_FILE_ACCESS`; неизвестная — `404 FILE_NOT_FOUND`. После подтверждения файл используется существующими attach-сценариями (promote `Temporary → Permanent`).

#### Scenario: Успешное подтверждение
- **GIVEN** объект загружен в `tmp/{id}` и соответствует заявленным параметрам
- **WHEN** `POST /api/files/uploads/{id}/complete` владельцем
- **THEN** `201`, `FileViewModel` (`id = uploadId`, `status = Temporary`), объект перенесён в `files/{id}`, `tmp/{id}` удалён
- **Covers:** `FileControllerTest::testPresignedUploadFlow`, `FileUploadConfirmUseCaseTest::testConfirmMovesObjectAndCreatesTemporaryFile`

#### Scenario: MIME/чексумма не совпали
- **GIVEN** заявлен один MIME или checksum, а загружены другие байты
- **WHEN** `POST /api/files/uploads/{id}/complete`
- **THEN** `422 VALIDATION_ERROR`, сессия `Failed`, строка `files` не создана
- **Covers:** `FileControllerTest::testCompleteRejectsMimeMismatch`, `FileUploadConfirmUseCaseTest::testConfirmFailsOnChecksumMismatch`

## Notes

- Ключ `tmp/{uploadId}` — staging; после подтверждения ключ `files/{id}` иммутабелен.
- Реализация: `FileStorageInterface` расширен `stat()` и `move()`; локальный адаптер `LocalFileStorageAdapter` возвращает тикет через `LocalFileUploadTicketProvider` (HMAC `FileUploadSignature`), S3-адаптер позже реализует те же порты (`FileStorageInterface`, `FileUploadTicketProviderInterface`) без изменений Application.
- Реализация: локальный `PUT` пишет тело без ограничения размера на этапе записи; проверка размера/MIME/чексуммы — в `complete` через `stat()`; для S3 эти проверки будут через HeadObject/checksum-условия presigned PUT.
- Сессии `Pending`/`Failed`/зависшие `Confirming`/старые `Completed` удаляет `app:files:cleanup-uploads` (см. [cleanup](../cleanup/spec.md)); на S3 дополнительно lifecycle-правило на `tmp/`.
- Источники: `api/src/Presentation/Controller/File/FileUploadController.php`, `api/src/Application/UseCase/File/Action/FileUploadInitUseCase.php`, `FileUploadLocalReceiveUseCase.php`, `FileUploadConfirmUseCase.php`, `api/src/Application/Model/File/FileUploadModel.php`, `api/src/Infrastructure/Routing/LocalFileUploadTicketProvider.php`, `api/tests/Integration/File/FileControllerTest.php`.
