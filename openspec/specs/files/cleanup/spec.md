# Files Cleanup Specification

## Purpose

Периодическая очистка stale upload-сессий и непривязанных upload-кандидатов.

## Requirements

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

## Notes

- Состав файла — в [files](../spec.md); загрузка — в [upload](../upload/spec.md); планировщик — в [async](../../async/spec.md).
- Реализация: `FileCleanupUploadsUseCase` → `FileUploadRepositoryInterface::deleteExpiredBatch`: CTE с `FOR UPDATE SKIP LOCKED`, `DELETE ... RETURNING id, status, staging_key`; для не-`Completed` `StoragePurgeService` пишет `storage.purge` на staging и финальный ключ. Для `Completed` use case читает активные файлы через `FileRepositoryInterface::listByIds()` и через `FileLifecycleService::deleteUnreferencedCandidates()` удаляет `files` без ссылок (hard delete только строк с `deleted_at IS NULL` + `storage.purge`); soft-deleted кандидат остаётся retention-очистке, `FOR UPDATE` на `files` не берётся. `FileCleanupTmpUseCase` и отдельная очистка `files.status = Temporary` удалены.
- При удалении пользователя/участника/аккаунта не-`Completed` upload-сессии сразу удаляются через `StoragePurgeService` с `storage.purge`; `Completed`-сессии остаются до TTL или retention-чистки (где удаляются вместе с файлом, если он не привязан). Осиротевшие не-`Completed` сессии без владельца/аккаунта чистит `app:orphans:cleanup`; `Completed`-сессии без владельца/аккаунта не считаются сиротами и удаляются TTL-очисткой.
- Привязка файлов в use case'ах проверяет активность файла без локов в PREPARE, поэтому гонка attach ↔ TTL cleanup не сериализуется: cleanup может удалить кандидат после проверки, тогда attach вставит ссылку на отсутствующий/удалённый файл; такая временная сирота удаляется `app:orphans:cleanup`. Чтение агрегата с такой сиротой не падает: элемент с `id` и URL возвращается (`200`), скачивание отсутствующего файла — `404 FILE_NOT_FOUND`.
- Индексы: `IDX_FILES_DELETED_AT` для retention, `IDX_FILES_OWNER_ID_ID` для владельцев, `IDX_FILE_UPLOADS_EXPIRES` (`file_uploads (expires_at, id) WHERE status IN ('Pending','Failed')`) и `IDX_FILE_UPLOADS_UPDATED` (`file_uploads (updated_at, id) WHERE status IN ('Confirming','Completed')`).
- Источники: `api/src/Presentation/Console/File/CleanupUploadsConsole.php`, `api/src/Application/UseCase/File/Action/FileCleanupUploadsUseCase.php`, `api/src/Application/Service/File/Lifecycle/FileLifecycleService.php`, `api/src/Application/Service/File/Lifecycle/StoragePurgeService.php`.
