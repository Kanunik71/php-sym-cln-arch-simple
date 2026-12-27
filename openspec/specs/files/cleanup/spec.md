# Files Cleanup Specification

## Purpose

Периодическая очистка просроченных временных файлов и stale upload-сессий.

## Requirements

### Requirement: Очистка временных файлов
The API SHALL удалять только `Temporary` файлы старше 24 часов из storage и БД по команде `app:files:cleanup-tmp` (cron `*/10 * * * *`, `SCHEDULER_FILE_CLEANUP_CRON`) с выводом счётчика удалённых. `Permanent` не удаляются.

#### Scenario: Очистка
- **GIVEN** временные файлы старше TTL
- **WHEN** `app:files:cleanup-tmp`
- **THEN** файлы удалены из storage и БД; вывод вида `Deleted N temporary file(s).`

#### Scenario: Постоянные файлы не удаляются
- **GIVEN** постоянные файлы любой давности
- **WHEN** `app:files:cleanup-tmp`
- **THEN** постоянные файлы сохранены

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
- Реализация: `DoctrineFileUploadRepository::deleteExpiredBatch` — CTE с `FOR UPDATE SKIP LOCKED`, `DELETE ... RETURNING id, status, staging_key`; удаление в storage — интент `storage.purge` в outbox (доставляет воркер `app:outbox:relay`). Для S3 правило lifecycle на `tmp/` служит дополнительной страховкой. При очистке пользователя `FileUploadDeleteOwnedByUserUseCase` батчами удаляет сессии владельца (`deleteByOwnerIdBatch`, `FOR UPDATE SKIP LOCKED`), для не-`Completed` пишет `storage.purge`; `Completed` удаляется только строкой. Осиротевшие после отсутствующего владельца сессии чистит `app:orphans:cleanup`.
- Индексы под батчи: `IDX_FILES_TMP_CLEANUP` (`files (updated_at, id) WHERE status = 'Temporary'`) для очистки временных, `IDX_FILES_OWNER_ID_ID` (`files (owner_id, id)`) для keyset-удаления файлов владельца, `IDX_FILE_UPLOADS_EXPIRES` (`file_uploads (expires_at, id) WHERE status IN ('Pending','Failed')`) и `IDX_FILE_UPLOADS_UPDATED` (`file_uploads (updated_at, id) WHERE status IN ('Confirming','Completed')`).
- Реализация: `Temporary` очищаются атомарным `DELETE … WHERE status = 'Temporary' AND updated_at < :threshold … LIMIT :batch FOR UPDATE SKIP LOCKED RETURNING storage_key`; удаление в storage — `storage.purge` в outbox.
- Источники: `api/src/Presentation/Console/File/CleanupTmpFilesConsole.php`, `api/src/Presentation/Console/File/CleanupUploadsConsole.php`, `api/src/Application/UseCase/File/Action/FileCleanupTmpUseCase.php`, `api/src/Application/UseCase/File/Action/FileCleanupUploadsUseCase.php`.
