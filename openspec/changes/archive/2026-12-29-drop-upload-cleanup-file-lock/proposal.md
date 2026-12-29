# Proposal

**Задача**: в `FileCleanupUploadsUseCase` убрать лок на файлы (`FileLockInterface`) — для нештатной гонки «файл приаттачили в последнюю секунду перед TTL-очисткой» достаточно ошибки или временной сироты, которую подчистит `app:orphans:cleanup`; главное — чтобы система не падала в 500 даже при наличии сироты.
**Риск**: высокий

## Why

`FileCleanupUploadsUseCase` берёт `FOR UPDATE` на строки `files` перед проверкой `isReferenced()` и удалением upload-кандидата. Этот лок не защищает гонку attach ↔ TTL-очистка (привязка файла по архитектуре идёт без локов и проверяет активность файла в PREPARE), а лишь сериализует очистку с `FileDeleteUnreferencedUseCase`. Редкий случай «пользователь приаттачил файл в последнюю секунду перед очисткой» уже принят как допустимая временная сирота: её чинит `app:orphans:cleanup`. Лок ради этого кейса не нужен и противоречит правилу «локи только когда без них ломается бизнес-результат».

## What Changes

- `FileCleanupUploadsUseCase` больше не зависит от `FileLockInterface`: истёкшие `Completed`-сессии, как и раньше, удаляются, а активные файлы-кандидаты читаются через `FileRepositoryInterface::listByIds()` и удаляются без ссылок (`FileLifecycleService::deleteUnreferencedCandidates()`), без `FOR UPDATE`.
- Hard-delete кандидатов удаляет только активные строки `files` (`deleted_at IS NULL`): уже soft-deleted кандидат остаётся retention-очистке (`app:data:cleanup-deleted`), очистка лишь удаляет строку сессии без `storage.purge` на файл.
- Атомарный claim батча сессий (`FOR UPDATE SKIP LOCKED` в `deleteExpiredBatch`) и `FileLockInterface` у `FileDeleteUnreferencedUseCase` остаются.
- Поведение при гонке attach ↔ TTL-очистка и с сиротской ссылкой закрепляется явным контрактом: чтение агрегата не даёт 500, скачивание отсутствующего файла — `404 FILE_NOT_FOUND`, сироту удаляет `app:orphans:cleanup`.
- Спеки `files/cleanup`, `files` (Notes), `data-integrity` и `api/src/Infrastructure/AGENTS.md` обновляются под отсутствие лока.

Вне scope: удаление `FileLockInterface` у `FileDeleteUnreferencedUseCase`; фильтрация сиротских файлов в read-путях/мапперах; новые логи в очистке; изменение TTL и расписаний.

## Capabilities

### New Capabilities

Нет.

### Modified Capabilities

- `data-integrity`: требование «Допустимые временные сироты» — временная сирота допускается и при гонке с TTL-очисткой файла; явный сценарий, что чтение агрегата с сиротской ссылкой не падает 500 (скачивание отсутствующего файла — `404 FILE_NOT_FOUND`), сирота чистится `app:orphans:cleanup`.
- `files/cleanup`: требование «Очистка upload-сессий» — кандидат с уже отсутствующей/soft-deleted строкой `files` удаляется без ошибки и без `storage.purge` на файл; Notes без `FOR UPDATE` на `files`.

## Impact

Application: `UseCase/File/Action/FileCleanupUploadsUseCase`, `Service/File/Lifecycle/FileLifecycleService` (docblock/сигнатура без «locked»-семантики), `Port/File/FileRepositoryInterface` (docblock), тесты use case. Infrastructure: `DoctrineFileRepository::deleteByIdsReturningStorageKeys` — фильтр `deleted_at IS NULL`; обновляется `api/src/Infrastructure/AGENTS.md`. Миграций БД, изменений async-сообщений, Presentation и security нет.
