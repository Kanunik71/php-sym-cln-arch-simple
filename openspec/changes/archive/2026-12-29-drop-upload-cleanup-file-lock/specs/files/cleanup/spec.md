# Spec Delta

## MODIFIED Requirements

### Requirement: Очистка upload-сессий
The API SHALL удалять батчами по `app:file.cleanup_batch_size` сессии `file_uploads`: `Pending`/`Failed` с `expires_at <= now`, зависшие `Confirming` (updated_at старше `app.file.upload_confirming_stale_seconds`, по умолчанию 300 с) и `Completed` старше `app.file.upload_completed_retention_hours` (24 ч) по команде `app:files:cleanup-uploads` (cron `*/10 * * * *`, `SCHEDULER_FILE_UPLOAD_CLEANUP_CRON`) с выводом счётчика удалённых. Для не-`Completed` сессий в outbox пишется `storage.purge` для `tmp/{id}` и `files/{id}`. Для `Completed` сессии, чей файл не привязан ни к одной сущности, строка `files` удаляется физически и в outbox пишется `storage.purge` на `files/{id}`; если файл привязан — удаляется только строка сессии; если строка `files` уже отсутствует или soft-deleted — удаляется только строка сессии. Строки удаляются атомарно (`FOR UPDATE SKIP LOCKED`), конкурентная сессия не блокирует батч.

#### Scenario: Просроченная сессия
- **GIVEN** `Pending`-сессия с истёкшим `expires_at` (или зависшая `Confirming`)
- **WHEN** `app:files:cleanup-uploads`
- **THEN** строка сессии удалена; в outbox поставлен `storage.purge` на staging и финальный ключ; вывод вида `Deleted N upload session(s).`

#### Scenario: Просроченный upload-кандидат
- **GIVEN** `Completed`-сессия старше 24 часов, файл не привязан к сущности
- **WHEN** `app:files:cleanup-uploads`
- **THEN** сессия и строка `files` удалены; в outbox поставлен `storage.purge` на `files/{id}`

#### Scenario: Привязанный файл сохраняется
- **GIVEN** `Completed`-сессия старше 24 часов, файл привязан к ассету или аватару
- **WHEN** `app:files:cleanup-uploads`
- **THEN** строка сессии удалена; строка `files` и объект storage сохранены

#### Scenario: Активная сессия не удаляется
- **GIVEN** `Pending`-сессия до истечения TTL
- **WHEN** `app:files:cleanup-uploads`
- **THEN** сессия сохранена

#### Scenario: Кандидат с отсутствующей строкой файла
- **GIVEN** `Completed`-сессия старше 24 часов, а строка `files` с её id отсутствует или soft-deleted
- **WHEN** `app:files:cleanup-uploads`
- **THEN** строка сессии удалена без ошибки; `storage.purge` на `files/{id}` не записан
