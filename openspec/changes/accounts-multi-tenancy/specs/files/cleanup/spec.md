# Files Cleanup Spec Delta

## MODIFIED Requirements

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
