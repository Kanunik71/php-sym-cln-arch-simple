# Files Cleanup Specification

## Purpose

Периодическая очистка просроченных временных файлов и stale upload-сессий.

## Requirements

### Requirement: Очистка временных файлов
The API SHALL по `app:files:cleanup-tmp` (cron `*/10 * * * *`, `SCHEDULER_FILE_CLEANUP_CRON`) удалять из storage и БД только активные (`deleted_at IS NULL`) `Temporary`-файлы старше 24 часов с выводом счётчика; `Permanent` и soft-deleted файлы не трогаются (soft-deleted чистит `app:data:cleanup-deleted` по retention).

#### Scenario: Очистка
- **GIVEN** активные временные файлы старше TTL
- **WHEN** `app:files:cleanup-tmp`
- **THEN** файлы удалены из storage и БД; вывод вида `Deleted N temporary file(s).`

#### Scenario: Постоянные файлы не удаляются
- **GIVEN** постоянные файлы любой давности
- **WHEN** `app:files:cleanup-tmp`
- **THEN** постоянные файлы сохранены

#### Scenario: Soft-deleted временный файл не трогается
- **GIVEN** soft-deleted `Temporary`-файл старше 24 часов
- **WHEN** `app:files:cleanup-tmp`
- **THEN** файл не удалён; счётчик его не учитывает; его удалит `app:data:cleanup-deleted` по retention

### Requirement: Очистка upload-сессий
The API SHALL удалять батчами по `app:file.cleanup_batch_size` сессии `file_uploads`: `Pending`/`Failed` с `expires_at <= now`, зависшие `Confirming` (updated_at старше `app.file.upload_confirming_stale_seconds`, по умолчанию 300 с) и `Completed` старше `app.file.upload_completed_retention_hours` (24 ч) по команде `app:files:cleanup-uploads` (cron `*/10 * * * *`, `SCHEDULER_FILE_UPLOAD_CLEANUP_CRON`) с выводом счётчика удалённых. Для не-`Completed` сессий в outbox пишется `storage.purge` для `tmp/{id}` и `files/{id}`; для `Completed` удаляется только строка сессии. Строки удаляются атомарно (`FOR UPDATE SKIP LOCKED`), конкурентная сессия не блокирует батч.

#### Scenario: Просроченная сессия
- **GIVEN** `Pending`-сессия с истёкшим `expires_at` (или зависшая `Confirming`/старая `Completed`)
- **WHEN** `app:files:cleanup-uploads`
- **THEN** строка сессии удалена; для не-`Completed` в outbox поставлен `storage.purge` на staging и финальный ключ; вывод вида `Deleted N upload session(s).`

#### Scenario: Активная сессия не удаляется
- **GIVEN** `Pending`-сессия до истечения TTL
- **WHEN** `app:files:cleanup-uploads`
- **THEN** сессия сохранена

## Notes

- Состав файла — в [files](../spec.md); загрузка — в [upload](../upload/spec.md); планировщик — в [async](../../async/spec.md).
- Реализация: `FileCleanupTmpUseCase` → `FileLifecycleService::deleteExpiredTemporaryBatch` → `DoctrineFileRepository::deleteExpiredTemporaryBatch`: CTE `FOR UPDATE SKIP LOCKED` выбирает только активные `Temporary` (`deleted_at IS NULL`) старше TTL, `DELETE ... RETURNING storage_key`, затем `StoragePurgeService::queueStoragePurge` пишет `storage.purge` в outbox (доставляет `app:outbox:relay`). Soft-deleted файлы чистит `app:data:cleanup-deleted`.
- Реализация: `FileCleanupUploadsUseCase` → `StoragePurgeService::deleteExpiredUploads` → `DoctrineFileUploadRepository::deleteExpiredBatch`: CTE с `FOR UPDATE SKIP LOCKED`, `DELETE ... RETURNING id, status, staging_key`; для не-`Completed` `StoragePurgeService` пишет `storage.purge` на staging и финальный ключ, `Completed` удаляется только строкой. При удалении пользователя/участника/аккаунта upload-сессии сразу удаляются через `StoragePurgeService::deleteUploadsByOwnerId`/`deleteUploadsByOwnerIdAndAccountId`/`deleteUploadsByAccountId` с той же семантикой purge; осиротевшие без владельца/аккаунта чистятся в `app:orphans:cleanup`; для S3 lifecycle на `tmp/` служит страховкой.
- Индексы под батчи: `IDX_FILES_TMP_CLEANUP` (`files (updated_at, id) WHERE status = 'Temporary'`) для очистки временных, `IDX_FILES_DELETED_AT` для retention, `IDX_FILES_OWNER_ID_ID`/`IDX_FILES_ACCOUNT_ID_ID` для очистки и дерева аккаунта, `IDX_FILE_UPLOADS_EXPIRES` (`file_uploads (expires_at, id) WHERE status IN ('Pending','Failed')`) и `IDX_FILE_UPLOADS_UPDATED` (`file_uploads (updated_at, id) WHERE status IN ('Confirming','Completed')`).
- Реализация: `Temporary` очищаются атомарным `WITH batch ... FOR UPDATE SKIP LOCKED DELETE ... RETURNING storage_key`; удаление в storage — `storage.purge` в outbox. Soft-deleted временные файлы не входят в выборку.
- Источники: `api/src/Presentation/Console/File/CleanupTmpFilesConsole.php`, `api/src/Presentation/Console/File/CleanupUploadsConsole.php`, `api/src/Application/UseCase/File/Action/FileCleanupTmpUseCase.php`, `api/src/Application/UseCase/File/Action/FileCleanupUploadsUseCase.php`.
