# Files Download Spec Delta

## ADDED Requirements

### Requirement: Скачивание удалённого файла и удалённого аккаунта
The API SHALL отвечать `404 FILE_NOT_FOUND` на скачивание soft-deleted файла (отвязан/удалён как сущность) и файла, физически удалённого после retention. Файлы soft-deleted аккаунта до физической чистки по retention остаются доступны по ранее выданным подписанным URL (осознанный лаг); глобальные файлы пользователя (аватар) удаление аккаунта не затрагивает.

#### Scenario: Удалённый файл недоступен
- **GIVEN** файл soft-deleted
- **WHEN** `GET /api/files/{id}/download` по подписанному URL
- **THEN** `404 FILE_NOT_FOUND`
- **Covers:** `tests/Integration/File/FileControllerTest::testDownloadOfDeletedFileReturnsNotFound`

#### Scenario: Лаг после удаления аккаунта
- **GIVEN** аккаунт soft-deleted, его файл ещё не прошёл retention
- **WHEN** клиент скачивает файл по ранее выданному подписанному URL
- **THEN** до физической чистки файл доступен; после `app:data:cleanup-deleted` — `404 FILE_NOT_FOUND`
