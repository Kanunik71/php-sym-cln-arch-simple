# Verification

**Задача**: в `FileCleanupUploadsUseCase` убрать лок на файлы (`FileLockInterface`) — для нештатной гонки «файл приаттачили в последнюю секунду перед TTL-очисткой» достаточно ошибки или временной сироты, которую подчистит `app:orphans:cleanup`; главное — чтобы система не падала в 500 даже при наличии сироты.
**Трекер**: не использовался
**Риск**: высокий
**BASE**: `748aa4fab06e6947c83ca1330393bc828e1b42db`
**Ветка**: `feat/drop-upload-cleanup-file-lock`
**Роли**: reviewer; critic — субагенты (изолированный контекст); analyst — субагент (`custom-analyse`) до apply
**Итог**: PASS

## Трассировка AC

| AC | Источник | Код | Тест | Статус |
|----|----------|-----|------|--------|
| AC1 | `specs/files/cleanup/spec.md` → Очистка upload-сессий / Просроченный upload-кандидат; `**Задача**`: убрать лок на файлы из `FileCleanupUploadsUseCase` | `api/src/Application/UseCase/File/Action/FileCleanupUploadsUseCase.php:27-76`; `api/src/Application/Service/File/Lifecycle/FileLifecycleService.php:40-51` | `FileCleanupUploadsUseCaseTest::testDeletesExpiredCompletedUploadCandidateAndPurgesStorage`, `::testKeepsReferencedCompletedUploadFileOnExpiry`; `ArchitectureTest::testUploadCleanupDoesNotUseRowLocks` | ✅ |
| AC2 | `specs/files/cleanup/spec.md` → Очистка upload-сессий / Просроченная сессия, Активная сессия не удаляется; `**Задача**`: атомарный claim сессий и остальные удаляющие пути не ломаются | `api/src/Infrastructure/Persistence/Doctrine/Repository/DoctrineFileUploadRepository.php:57-118`; `api/src/Application/UseCase/File/Action/FileDeleteUnreferencedUseCase.php:30-36` | `FileCleanupUploadsUseCaseTest::testDeletesExpiredSessionAndPurgesStagingObject`, `::testKeepsActiveSession` | ✅ |
| AC3 | `specs/files/cleanup/spec.md` → Очистка upload-сессий / Привязанный файл сохраняется; `**Задача**`: гонка attach ↔ TTL-очистка допустима (ошибка или временная сирота) | `api/src/Application/UseCase/Asset/Action/AssetCreateUseCase.php`; `AssetUpdateUseCase.php`; `UserUpdateUseCase.php` (attach без локов); `api/src/Infrastructure/Persistence/Doctrine/Repository/DoctrineFileRepository.php:70-107` | `FileCleanupUploadsUseCaseTest::testKeepsReferencedCompletedUploadFileOnExpiry`; `AssetCleanupOrphansUseCaseTest::testRemovesOrphanAssetLinksAndQueuesFileDetachment` | ✅ |
| AC4 | `specs/files/cleanup/spec.md` → Очистка upload-сессий / Кандидат с отсутствующей строкой файла; `**Задача**: проигнорировать и удалить невалидную запись молча, без 500` | `api/src/Infrastructure/Persistence/Doctrine/Repository/DoctrineFileRepository.php:70-107` (`AND deleted_at IS NULL`); `api/src/Application/Port/File/FileRepositoryInterface.php:31-40` | `FileCleanupUploadsUseCaseTest::testDeletesExpiredCompletedSessionOfSoftDeletedCandidateWithoutPurge`, `::testDeletesExpiredCompletedSessionWhenFileRowIsMissing`; `DoctrineFileRepositoryTest::testDeleteByIdsReturningStorageKeysSkipsSoftDeletedFiles` | ✅ |
| AC5 | `specs/data-integrity/spec.md` → Допустимые временные сироты / Ссылка создана после удаления родителя | `api/src/Application/UseCase/Asset/Action/AssetCleanupOrphansUseCase.php:31-43`; `api/src/Infrastructure/Persistence/Doctrine/Link/DoctrineAssetImageLink.php:79-123`; `api/src/Application/UseCase/User/Action/UserCleanupOrphansUseCase.php` | `AssetCleanupOrphansUseCaseTest::testRemovesOrphanAssetLinksAndQueuesFileDetachment`, `::testRemovesAssetFileLinkWithMissingFile`; `OrphanCleanupUseCaseTest::testRepairsOrphanLinksAndReferencesWithSideEffects` | ✅ |
| AC6 | `specs/data-integrity/spec.md` → Допустимые временные сироты / Чтение агрегата с сиротской ссылкой на файл; `**Задача**: при наличии сироты система не падает в 500` | `api/src/Application/Mapper/Common/FileItemModelMapper.php:12-37`; `api/src/Infrastructure/Persistence/Doctrine/Mapper/AssetMapper.php:88-91,126-139`; `api/src/Application/Mapper/User/UserViewModelMapper.php:28`; `api/src/Application/UseCase/File/Query/FileDownloadQueryUseCase.php:31-35` | `AssetControllerTest::testGetAssetWithMissingImageFileReturnsOkAndDownloadNotFound`; `UserControllerTest::testProfileWithMissingAvatarFileReturnsOkAndDownloadNotFound` | ✅ |
| AC7 | `**Задача**: новые логи/исключения в очистке не нужны; `specs/files/cleanup/spec.md` Notes без `FOR UPDATE` | `api/src/Application/UseCase/File/Action/FileCleanupUploadsUseCase.php:58-74` (отсутствующие/soft-deleted id пропускаются `listByIds`); `openspec/specs/files/cleanup/spec.md:35-37`; `openspec/specs/files/spec.md:69`; `api/src/Infrastructure/AGENTS.md:104,118` | `FileCleanupUploadsUseCaseTest::testDeletesExpiredCompletedSessionWhenFileRowIsMissing`; просмотр diff | ✅ |

## Проверки

Окружение: Docker `docker compose -f docker/docker-compose.yml exec -T php` (PHP 8.3.38, PHPUnit 11.5.56; для тестов дополнительно передавались `DATABASE_URL=postgresql://app:app@postgres:5432/app?serverVersion=16&charset=utf8`, `REDIS_URL=redis://redis:6379`).

| Что | Окружение | Результат |
|-----|-----------|-----------|
| `composer cs-check` | `docker compose … exec -T php` | OK: 0 of 572 files fixable |
| `composer phpstan` | `docker compose … exec -T php` | OK: No errors |
| `php bin/phpunit` | `docker compose … exec -T -e DATABASE_URL=… -e REDIS_URL=… php` | 866/866 passed, 5900 assertions, failed: 0 |
| `ArchitectureTest` | там же | 17/17 OK |
| `openspec validate drop-upload-cleanup-file-lock` | host | valid (принятый warning: длина MODIFIED-требования `files/cleanup` >500 — существующий текст сохранён целиком по правилу схемы) |

Последний прогон: **`748aa4fab06e6947c83ca1330393bc828e1b42db`** (HEAD + незакоммиченные изменения этого change; правок кода после прогона не было) — все вердикты ниже относятся к нему.

Падения: нет.

Не запускалось: нет.

## Reviewer

Раунд 1: ЕСТЬ ЗАМЕЧАНИЯ.

- [major] `openspec/changes/drop-upload-cleanup-file-lock/tasks.md:3` — файл в повреждённой кодировке (mojibake). Правило: `AGENTS.md` → «Артефакты OpenSpec»; `openspec/config.yaml` → язык русский. Исправлено: да (переписан в UTF-8 без BOM).
- [minor] `api/tests/Integration/Asset/AssetControllerTest.php:646`, `UserControllerTest.php:611` — `relativePath()` продублирован и повторяет хелпер `FileControllerTest`. Правило: по образцу `FileControllerTest.php:431-438`. Исправлено: да (вынесен в `api/tests/AuthenticatedWebTestCase.php`, переиспользован тремя тестами).

Раунд 2: OK.

## Critic

### Раунд 1

Вердикт: PASS

- [minor] `api/tests/Application/UseCase/File/Action/FileCleanupUploadsUseCaseTest.php:98-138` — новые сценарии soft-deleted/отсутствующего кандидата последовательные и не исполняют ветку гонки «строка стала soft-deleted между `listByIds()` и `DELETE`»; SQL-гард `AND deleted_at IS NULL` доказывается отдельным `DoctrineFileRepositoryTest::testDeleteByIdsReturningStorageKeysSkipsSoftDeletedFiles`. Принято без правки (на приём не влияет).

## Хвосты

- `FileLockInterface` у `FileDeleteUnreferencedUseCase` оставлен (вне scope; после снятия лока очистки у него не осталось конкурентов на `FOR UPDATE` по `files`) — отдельный возможный change.

## Итог

`FileCleanupUploadsUseCase` больше не берёт `FOR UPDATE` на `files`: активные файлы-кандидаты читаются через `FileRepositoryInterface::listByIds()`, удаляются только строки без ссылок и с `deleted_at IS NULL` (soft-deleted остаётся `app:data:cleanup-deleted`); `FOR UPDATE SKIP LOCKED` в `deleteExpiredBatch()` и `FileLockInterface` у `FileDeleteUnreferencedUseCase` сохранены. Чтение ассета/профиля с сиротской ссылкой отдаёт `200`, скачивание отсутствующего файла — `404 FILE_NOT_FOUND`, сироту чистит `app:orphans:cleanup`. При archive в main-спеки войдут дельты `data-integrity` и `files/cleanup`; Notes `files/cleanup`, `files` и `api/src/Infrastructure/AGENTS.md` уже обновлены. Все проверки зелёные, reviewer — OK, critic — PASS; change готов к финальному осмотру и архивации.
