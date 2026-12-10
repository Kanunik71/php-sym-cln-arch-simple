# Spec Delta

## MODIFIED Requirements

### Requirement: Загрузка изображения

The API SHALL принимать `POST /api/files` (`multipart/form-data`, поле `file`) с изображением разрешённого MIME, размером > 0 и ≤ 10 MiB (10 485 760 байт); содержимое не проверяется. Успех — `201` с `FileViewModel`, `status = Temporary`; файл записан в storage. Ошибки: нет поля или файл не читается — `400 VALIDATION_ERROR`; пустой файл, размер сверх лимита, запрещённый MIME — `422 VALIDATION_ERROR`; `401` без JWT.

#### Scenario: Успешная загрузка

- **GIVEN** аутентифицированный пользователь и изображение ≤10 MiB
- **WHEN** `POST /api/files` с полем `file`
- **THEN** `201`, `FileViewModel` со `status = Temporary`; файл записан в storage
- **Covers:** `tests/Application/Service/File/Action/FileUploadTmpServiceTest::testUploadCreatesTemporaryFileInStorage`

#### Scenario: Нет файла в запросе

- **GIVEN** в `multipart/form-data` отсутствует поле `file`
- **WHEN** `POST /api/files`
- **THEN** `400 VALIDATION_ERROR`

#### Scenario: Нарушения лимитов

- **GIVEN** файл > 10 MiB, пустой или с запрещённым MIME
- **WHEN** `POST /api/files`
- **THEN** `422 VALIDATION_ERROR`

#### Scenario: Без JWT

- **GIVEN** нет JWT
- **WHEN** `POST /api/files` или `GET /api/files/{id}`
- **THEN** `401`
- **Covers:** `FileControllerTest::testFilesRequireAuthentication`
