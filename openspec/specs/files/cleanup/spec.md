# Files Cleanup Specification

## Purpose

Периодическая очистка просроченных временных файлов по расписанию.

## Requirements

### Requirement: Очистка временных файлов
The API SHALL удалять только `Temporary` файлы старше 24 часов из storage и БД по команде `app:files:cleanup-tmp` (cron `0 3 * * *`, `SCHEDULER_FILE_CLEANUP_CRON`) с выводом счётчика удалённых. `Permanent` не удаляются.

#### Scenario: Очистка
- **GIVEN** временные файлы старше TTL
- **WHEN** `app:files:cleanup-tmp`
- **THEN** файлы удалены из storage и БД; вывод вида `Deleted N temporary file(s).`

#### Scenario: Постоянные файлы не удаляются
- **GIVEN** постоянные файлы любой давности
- **WHEN** `app:files:cleanup-tmp`
- **THEN** постоянные файлы сохранены

## Notes

- Состав файла — в [files](../spec.md); планировщик — в [async](../../async/spec.md).
- Реализация: при очистке строки удаляются атомарным условным `DELETE … WHERE status = 'Temporary' AND updated_at < :threshold … LIMIT :batch FOR UPDATE SKIP LOCKED RETURNING storage_key` (размер батча — `app.file.cleanup_batch_size`, по умолчанию 500); конкурентно повышенный файл перепроверяется предикатом и не удаляется. Удаление из storage — интент `storage_purge` в outbox (доставляет воркер `app:outbox:relay`).
- Источники: `api/src/Presentation/Console/File/CleanupTmpFilesConsole.php`, `api/src/Application/Service/File/Lifecycle/FileCleanupTmpService.php`.
