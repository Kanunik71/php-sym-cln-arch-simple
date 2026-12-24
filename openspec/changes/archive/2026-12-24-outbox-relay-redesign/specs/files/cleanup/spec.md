# Spec Delta

## MODIFIED Requirements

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
