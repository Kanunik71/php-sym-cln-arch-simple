# Files Upload Spec Delta

## ADDED Requirements

### Requirement: Загрузка в контексте аккаунта
The API SHALL привязывать upload-сессию к текущему аккаунту: `POST /api/files/uploads` и `POST /api/files/uploads/{id}/complete` требуют JWT с активным аккаунтом; сессия создаётся с `account_id` текущего аккаунта, `complete` создаёт account-scoped файл (`files.account_id` = аккаунт сессии); завершение сессии другого аккаунта — `404 FILE_NOT_FOUND`; публичный `PUT` по подписанному URL остаётся без JWT, но работает только для существующей сессии.

#### Scenario: Загрузка в аккаунте
- **GIVEN** пользователь под аккаунтом A
- **WHEN** `POST /api/files/uploads`, `PUT` по подписанному URL и `complete`
- **THEN** `201`; сессия и созданный файл привязаны к аккаунту A; файл виден только в A
- **Covers:** `tests/Integration/File/FileControllerTest::testPresignedUploadFlow`

#### Scenario: Завершение сессии другого аккаунта
- **GIVEN** upload-сессия создана в аккаунте A
- **WHEN** `POST /api/files/uploads/{id}/complete` под аккаунтом B
- **THEN** `404 FILE_NOT_FOUND`; файл не создан
