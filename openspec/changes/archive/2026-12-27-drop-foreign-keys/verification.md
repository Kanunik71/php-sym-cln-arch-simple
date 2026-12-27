# Verification

**Задача**: Отказаться от FK и каскадных удалений (включая ORM-каскады), всё удалять и чистить явно в коде; сирот подчищать периодической job; зафиксировать в спеках идемпотентность удалений и отвязок. Шардирование — гипотеза, дедлоков пока нет, но монолит должен быть готов к распределённой системе.
**Трекер**: не используется
**BASE**: `55b889542d75b8b7e743fa0a62bb20b66774f038`
**Ветка**: `feat/drop-foreign-keys`
**Запуск**: субагенты (`custom-analyse` analyst; `custom-verify`: test-runner ×4, reviewer ×3, critic ×2 — все в изолированном контексте)
**Итог**: PASS

## Трассировка AC

| AC | Сценарий | Код | Тест | Статус |
|----|----------|-----|------|--------|
| AC1 | 17 FK сняты, схема без FK | `api/migrations/Version20261226100000.php`, `.../Schema/NoForeignKeySchemaSubscriber.php` | `SchemaConstraintsTest::testGeneratedSchemaHasNoForeignKeysAndMetadataHasNoDeleteCascades`; ручная проверка миграции up/down на временной БД (critic) | OK |
| AC2 | Нет каскадов БД и ORM (`onDelete`/`cascade remove`/`orphanRemoval`) | `AssetEntity`, `TaskEntity`, `TaskGroupEntity`, `UserEntity`; маппинг только `cascade persist` | `SchemaConstraintsTest` (метаданные) | OK |
| DI-1 | Удаление задачи чистит явные связи | `TaskLifecycleService::delete`, `DoctrineTaskRepository::deleteUsersByTaskId/clearChildrenParentId`, `DoctrineTaskGroupTaskLink::detach`, `DoctrineAssetTaskLink::detachByTaskId` | `TaskDeleteUseCaseTest::testDeleteClearsChildrenParentAndRemovesTaskUsers`, `testDeleteDetachesTaskFromItsGroups`, `testDeleteDetachesTaskFromItsAssets` | OK |
| DI-2 | Удаление группы и ассета чистит связи | `TaskGroupLifecycleService::delete`, `DoctrineTaskGroupTaskLink::detachByGroupId`, `AssetLifecycleService::deleteBatch`, `DoctrineAssetTaskLink::detachByAssetIds` | `TaskGroupDeleteUseCaseTest`, `AssetLifecycleServiceTest`, `AssetDeleteUseCaseTest` | OK |
| DI-3 | Синхронизация owned-коллекций удаляет снятые строки | `TaskMapper::syncTaskUsers`, `DoctrineAssetImageLink::replace` | `UserDeletionCleanupUseCaseTest`, `DoctrineTaskRepositoryTest`, `DoctrineAssetImageLinkTest::testReplaceRemovesDetachedLinksUpdatesPositionsAndIsIdempotent` | OK |
| DI-4 | Удаление пользователя с аватаром и upload-сессией не оставляет ссылок | `UserDeleteUseCase`, `DoctrineUserAvatarLink::clearByFileIds`, `FileUploadDeleteOwnedByUserUseCase`, `UserDeletionCleanupUseCase` | `UserDeleteUseCaseTest::testClearsOwnAvatarOnSoftDeleteAndKeepsOtherUsersAvatar`, `UserDeletionCleanupUseCaseTest::testPurgesOwnedUploadSessionsAndFiles` | OK |
| DI-5 | Повторная отвязка связи | `AssetTaskLinkInterface::detach`, `TaskGroupRemoveTaskUseCase` | `AssetDetachFromTaskUseCaseTest`, `TaskGroupAttachTaskUseCaseTest::testAttachIsIdempotent`, `TaskGroupControllerTest`/`TaskAssetControllerTest` | OK |
| DI-6 | Повторная синхронизация набора связей | `DoctrineAssetImageLink::replace`, `TaskMapper::syncTaskUsers` | `DoctrineAssetImageLinkTest::testReplaceRemovesDetachedLinksUpdatesPositionsAndIsIdempotent`, `DoctrineTaskRepositoryTest::testSavingSameTaskUsersTwiceDoesNotDuplicateRows` | OK |
| DI-7 | Повторное удаление агрегата | доменные use case'ы/репозитории (no-op при отсутствии строки), HTTP-контракт по доменным спекам | `TaskDeleteUseCaseTest`, `TaskGroupDeleteUseCaseTest`, `AssetDeleteUseCaseTest`, `FileDeleteOwnedByUserUseCaseTest` | OK |
| DI-8 | Повторная фоновая очистка | `OrphanCleanupUseCase`, `UserDeletionCleanupUseCase` | `OrphanCleanupUseCaseTest` (повторный `repaired = 0`), `CleanupDeletedUsersConsoleTest` (второй прогон 0), `CleanupOrphansConsoleTest` | OK |
| DI-9 | Повторная доставка события outbox | `OutboxRelayUseCase`, `FileDeleteUnreferencedUseCase`, `FileStorageInterface` no-op, пересчёт групп | `FileDeleteUnreferencedUseCaseTest`, `OutboxRelayUseCaseTest`, `OutboxDispatcherTest` | OK |
| DI-10 | Допустимые временные сироты (ссылка создана после удаления родителя) | `OrphanCleanupUseCase::drainFileDetached`, `do` `DoctrineOrphanCleanupRepository` | `OrphanCleanupUseCaseTest::testRepairsOrphanLinksAndReferencesWithSideEffects` | OK |
| DI-11 | Удаление сиротских связей с побочными эффектами | `OrphanCleanupUseCase`, `DoctrineOrphanCleanupRepository`, outbox `FileDetachedEvent`/`TaskGroupRecalculationByGroupIdsRequestedEvent` | `OrphanCleanupUseCaseTest` (обе стороны link-таблиц, outbox, storage purge) | OK |
| DI-12 | Очистка агрегатов удалённого пользователя | `OrphanCleanupUseCase::cleanupMissingOwners`, `DoctrineOrphanCleanupRepository::listMissingOwnerIdsBatch/deleteOrphanedFileUploadsBatch` | `OrphanCleanupUseCaseTest::testCleansOwnedAggregatesOfMissingUser` | OK |
| DI-13 | Обнуление ссылок на отсутствующие строки | `DoctrineOrphanCleanupRepository::clearOrphanedTaskParentsBatch/clearOrphanedUserAvatarsBatch` | `OrphanCleanupUseCaseTest` (parentId/avatarFileId = null) | OK |
| DI-14 | Сирот нет: команда no-op, `INFO` не пишется | `OrphanCleanupUseCase::execute`, `CleanupOrphansConsole` | `CleanupOrphansConsoleTest::testLogsSummaryOnlyWhenOrphansWereRepaired` (включает пустой повторный прогон), `OrphanCleanupUseCaseTest` (повтор) | OK |
| ASYNC-1 | Пропущенный запуск планировщика | `AppScheduleProvider` (`processOnlyLastMissedRun`) | `AppScheduleProvider` code review; `debug:scheduler` | OK |
| ASYNC-2 | Расписание очисток и outbox | `AppScheduleProvider` (cron `app:orphans:cleanup`), `services.yaml` | `php bin/console debug:scheduler` (6 задач, включая `app:orphans:cleanup` `0 * * * *`) | OK |
| CO-1 | Очистка сирот выполнила работу: `INFO` с `command`/`repaired` | `CleanupOrphansConsole::execute` | `CleanupOrphansConsoleTest::testLogsSummaryOnlyWhenOrphansWereRepaired` | OK |
| CO-2 | Пустой прогон очистки сирот: без `INFO`-сводки | `CleanupOrphansConsole::execute` | `CleanupOrphansConsoleTest::testLogsSummaryOnlyWhenOrphansWereRepaired` (пустой повторный прогон) | OK |
| TX-1 | Нарушение ограничения не ретраится | `DoctrineRetryUtils::classify` (unique/not-null; FK нет) | `DoctrineRetryUtilsTest::testConstraintViolationIsNotRetryable`, `DoctrineTransactionManagerTest` | OK |
| TX-2 | Потеря соединения не ретраится | `DoctrineRetryUtils::classify` | `DoctrineRetryUtilsTest`, `DoctrineTransactionManagerTest` | OK |
| DO-1 | Явное удаление/обнуление без FK (задача, группа, ассет, файл, user cleanup) | `Application/Service/**`, `Infrastructure/.../Link/**`, `DoctrineTaskRepository`, `DoctrineFileUploadRepository` | новые/обновлённые тесты из DI-1…DI-4 + полный `phpunit` | OK |
| DO-2 | Периодическая job очистки сирот | `UseCase/Integrity/Action/OrphanCleanupUseCase`, `DoctrineOrphanCleanupRepository`, `CleanupOrphansConsole` | `OrphanCleanupUseCaseTest`, `CleanupOrphansConsoleTest` | OK |
| DO-3 | Идемпотентность зафиксирована в спеках | `specs/data-integrity/spec.md`, `specs/async/spec.md`, `specs/console-observability/spec.md`, `specs/transactions/spec.md`, Notes main-спек | `openspec validate drop-foreign-keys --strict` | OK |
| DO-4 | Шардирование/saga вне scope; монолит без FK | `design.md` Non-Goals; миграция и подписчик | `SchemaConstraintsTest`; ревью | OK |

## Reviewer

Вердикт: OK (все minor закрыты; blocker/major нет)

- [minor] `api/src/Infrastructure/Persistence/Doctrine/Link/DoctrineUserAvatarLink.php` — raw UPDATE без сброса identity map. Правило: `api/src/Infrastructure/AGENTS.md` (сброс после raw-записи). Исправлено: да (`UPDATE … RETURNING id` + `DoctrineIdentityMap::forget`).
- [minor] `api/src/Infrastructure/AGENTS.md` — карта Persistence не отражала `Schema/`, `DoctrineOrphanCleanupRepository`, `DoctrineUserAvatarLink`. Правило: `api/src/Infrastructure/AGENTS.md` (слой → роль). Исправлено: да.
- [minor] `api/src/Presentation/AGENTS.md` — не добавлен счётчик `repaired`. Правило: `api/src/Presentation/AGENTS.md` (сводка команды). Исправлено: да.
- [minor] `openspec/changes/drop-foreign-keys/specs/data-integrity/spec.md` — `file.detached` для asset_file без файла. Правило: `openspec/config.yaml` (specs = наблюдаемый контракт). Исправлено: да (сценарий уточнён: событие для всех удалённых `asset_file`, обработчик для отсутствующего файла — no-op).
- [minor] `openspec/changes/drop-foreign-keys/specs/data-integrity/spec.md` — имя PHP-метода `replace` в сценарии. Правило: `openspec/config.yaml` (specs не через PHP-классы). Исправлено: да.
- [minor] `api/src/Application/UseCase/Integrity/Action/OrphanCleanupUseCase.php` — ручные batch-циклы вместо `BatchUtils::stream`/`drain`. Правило: `api/src/Application/AGENTS.md` → Масштаб и batch-переборы. Исправлено: да (переведён на `BatchUtils::stream`/`drain`).
- [minor] `FileUploadDeleteOwnedByUserUseCase`/`OrphanCleanupUseCase` — дублирование сбора `storage.purge` по `FileUploadCleanupItemModel`. Правило: чеклист reviewer (дублирование). Исправлено: да (общий `FileUploadPurgeKeyService`).
- [minor] `DoctrineFileUploadRepository`/`DoctrineOrphanCleanupRepository` — дублирование разбора `RETURNING id, status, staging_key`. Правило: чеклист reviewer (дублирование). Исправлено: да (общий `FileUploadCleanupItemMapper::toModels`).
- [minor] `DoctrineOrphanCleanupRepository` — константы чужой Entity для колонок разных таблиц. Правило: `api/src/Infrastructure/AGENTS.md` (SQL-константы Entity). Исправлено: да (у каждой таблицы константы своей Entity).
- [minor] `OrphanCleanupUseCaseTest` — неиспользуемая переменная `$other`. Правило: чеклист reviewer (мёртвый код). Исправлено: да.
- [minor] `tests/.../SchemaConstraintsTest`, `DoctrineAssetImageLinkTest`, `AssetLifecycleServiceTest`, `TaskDeleteUseCaseTest`, `TaskGroupDeleteUseCaseTest`, `AssetDeleteUseCaseTest`, `OrphanCleanupUseCaseTest` — дублирование `toInt`/`rawCount`. Правило: чеклист reviewer (дублирование helper'ов). Исправлено: да (общий `IntValueTrait`).
- [minor] `CleanupOrphansConsoleTest::testEmptyRunDoesNotWriteSummary` — дублирует проверку пустого прогона. Правило: чеклист reviewer (дублирование). Исправлено: да (метод удалён, проверка оставлена в основном тесте).
- [minor] `DoctrineLockUtils` docblock — дефис вместо em dash. Правило: чеклист reviewer (комментарии). Исправлено: да.
- [minor] `design.md` — устаревшая ссылка на раздел «Каскадные удаления». Правило: согласованность артефактов change. Исправлено: да.

## Проверки

Прогоны выполнялись на текущем дереве (`HEAD = BASE = 55b889542d75b8b7e743fa0a62bb20b66774f038`, ветка `feat/drop-foreign-keys`, изменения change не закоммичены) в Docker (`docker compose -f docker/docker-compose.yml exec -T -e XDEBUG_MODE=off php <cmd>`, PHP 8.3.38); внешнее окружение (PostgreSQL, Redis, RabbitMQ, Mailpit) доступно, skipped — 0.

| # | Проверка | Окружение | Результат | Хеш |
|---|----------|-----------|-----------|-----|
| 1 | `composer cs-check` | Docker PHP 8.3.38 | FAIL: 117 из 527 файлов — только CRLF→LF в незатронутых файлах; пересечение с change = 0 | `55b8895` |
| 1 | `composer phpstan` | Docker PHP 8.3.38 | OK | `55b8895` |
| 1 | `php bin/phpunit` | Docker PHP 8.3.38 | OK: 612/612, 3846 assertions | `55b8895` |
| 1 | `ArchitectureTest` | Docker PHP 8.3.38 | OK | `55b8895` |
| 2 | `composer cs-check` | Docker PHP 8.3.38 | FAIL: 116 baseline CRLF-файлов; изменённые/новые 47 чистые | `55b8895` |
| 2 | `composer phpstan` | Docker PHP 8.3.38 | OK | `55b8895` |
| 2 | `php bin/phpunit` | Docker PHP 8.3.38 | OK: 613/613 | `55b8895` |
| 3 | `composer cs-check` | Docker PHP 8.3.38 | FAIL: 116 baseline CRLF-файлов; изменённые/новые 47 чистые | `55b8895` |
| 3 | `composer phpstan` | Docker PHP 8.3.38 | OK | `55b8895` |
| 3 | `php bin/phpunit` | Docker PHP 8.3.38 | OK: 613/613 | `55b8895` |
| 3 | `ArchitectureTest` | Docker PHP 8.3.38 | OK | `55b8895` |
| 4 | `composer cs-check` | Docker PHP 8.3.38 | FAIL: 116 baseline CRLF-файлов; изменённые/новые 48 чистые | `55b8895` |
| 4 | `composer phpstan` | Docker PHP 8.3.38 | OK | `55b8895` |
| 4 | `php bin/phpunit` | Docker PHP 8.3.38 | OK: 614/614, 3860 assertions, failed: 0 | `55b8895` |
| 4 | `ArchitectureTest` | Docker PHP 8.3.38 | OK | `55b8895` |
| 5 | `composer cs-check` | Docker PHP 8.3.38 | FAIL: 116 baseline CRLF-файлов; изменённые/новые 52 чистые (пересечение 0) | `55b8895` |
| 5 | `composer phpstan` | Docker PHP 8.3.38 | OK | `55b8895` |
| 5 | `php bin/phpunit` | Docker PHP 8.3.38 | OK: 613/613, failed: 0, skipped: 0 | `55b8895` |
| 5 | `ArchitectureTest` | Docker PHP 8.3.38 | OK | `55b8895` |
| 6 | `composer cs-check` | Docker PHP 8.3.38 | OK: 0 fixable из 531 (CRLF-файлы нормализованы в LF, diff пустой) | `55b8895` |
| 6 | `composer phpstan` | Docker PHP 8.3.38 | OK | `55b8895` |
| 6 | `php bin/phpunit` | Docker PHP 8.3.38 | OK: 613/613, 3861 assertions, failed: 0, skipped: 0 | `55b8895` |
| 6 | `ArchitectureTest` | Docker PHP 8.3.38 | OK (16 tests) | `55b8895` |
| — | `php bin/console debug:scheduler` | Docker PHP 8.3.38 | OK: `app:orphans:cleanup` в расписании (`0 * * * *`) | `55b8895` |
| — | `openspec validate drop-foreign-keys --strict` | host (openspec 2.4.2) | valid: 1 passed | `55b8895` |
| — | php-cs-fixer по 52 изменённым/новым PHP-файлам (`--dry-run --using-cache=no`) | host PHP 8.6 c `PHP_CS_FIXER_IGNORE_ENV=1` | 0 fixable (52/52 clean) | `55b8895` |
| — | миграция `Version20261226100000` up/down на чистой временной БД + `doctrine:schema:validate` | Docker (critic) | FK 17→0→17, правила совпали; mapping OK; FK diff не предлагает | `55b8895` |

Последний валидный прогон: **#6** на `55b889542d75b8b7e743fa0a62bb20b66774f038`; после него изменений кода/артефактов, влияющих на поведение, не было. После раунда 2 critic все minor-хвосты reviewer закрыты рефакторингом без изменения поведения (BatchUtils, общие helper'ы, константы Entity, IntValueTrait, удаление дублирующего теста), reviewer подтвердил закрытие всех 6 minor на текущем дереве. Baseline-проблема `cs-check` (116 незатронутых PHP-файлов с CRLF при `*.php text eol=lf`) устранена нормализацией рабочей копии в LF: содержимое совпадает с HEAD (`git diff` по ним пуст), полный `composer cs-check` теперь зелёный.

Не запускалось: нет. Автотест миграции не пишется по решению пользователя (миграции будут сквошиться); миграция проверена вручную critic на временной БД.

## Отчёт verify

| Измерение | Статус |
|-----------|--------|
| Completeness | 17/17 tasks, 4 delta capability (1 новая `data-integrity`, 3 modified: `async`, `console-observability`, `transactions`) |
| Correctness | 20/20 сценариев дельт + 4 критерия запроса (DO-1…DO-4) трассированы к коду и тестам |
| Coherence | Followed: решения design.md соблюдены; отступлений от AGENTS.md нет |

- [CRITICAL] нет.
- [WARNING] нет.
- [SUGGESTION] нет: все замечания reviewer исправлены и подтверждены повторной проверкой; baseline `cs-check` нормализован (прогон #6 зелёный).

## Критик

### Раунд 1

Вердикт: NEEDS_WORK

- [blocker] `api/src/Infrastructure/Persistence/Doctrine/Link/DoctrineAssetImageLink.php:100-119` — `replace()` не переупорядочивал коллекцию `assetFiles` в памяти после смены позиций/добавления, из-за чего `mainImage` ответа `PUT /api/assets/{id}` и detail в том же EM возвращали старое главное изображение. Исправлено: `replace()` пересобирает коллекцию (`clear()` + `add()` в порядке `$imageFileIds`); добавлен `AssetUpdateUseCaseTest::testReturnsNewMainImageAndKeepsRequestedImageOrder`.
- [minor] `UserDeletionCleanupUseCase.php:55-58` — порядок вызовов расходился с design. Исправлено: порядок приведён к design (`задачи → ассеты → файлы → upload → группы → preferences → purge`).
- [minor] `DoctrineAssetImageLinkTest` — не покрывал перестановку/смену главного изображения. Исправлено: добавлен тест через `AssetUpdateUseCase` с проверкой `mainImage`, порядка `imageFileIds` и `findDetail()->images`.

### Раунд 2

Вердикт: PASS

Правки раунда 1 закрыты; пробный `CriticProbeAssetImageOrderTest` (6/6 OK, удалён) подтвердил перестановку, смену/удаление главного изображения, пустой набор, detail в том же EM и отсутствие UPDATE строк при повторном `replace` (xmin не изменился). Полный `phpunit` 614/614 OK, `phpstan` OK; новых blocker/major/minor нет. После раунда 2 закрыты minor-хвосты reviewer рефакторингом без изменения поведения; прогон #6: `cs-check` OK, `phpunit` 613/613 OK, `phpstan` OK, reviewer подтвердил закрытие хвостов.

## Хвосты

- Нет. Baseline CRLF устранён, все minor reviewer закрыты; открытых пунктов нет.

## Итог

Реализованы: отказ от 17 FK и всех каскадов БД/ORM, явные удаления/синхронизация связей, очистка upload-сессий владельца, reconciliation-job `app:orphans:cleanup` с расписанием и логами, подписчик схемы без FK, тесты явных удалений/сирот/схемы, спеки `data-integrity`, `async`, `console-observability`, `transactions` и Notes; все minor-замечания reviewer закрыты, baseline CRLF нормализован. Изменения поведения отражены в `openspec/specs/` (после archive дельты вливаются в main-спеки); `tasks.md` 17/17; критик PASS, reviewer OK, прогон #6 полностью зелёный (`cs-check`, `phpstan`, `phpunit`, `ArchitectureTest`). Готово к финальному ревью человека и архивации (`@openspec-archive-change`).
