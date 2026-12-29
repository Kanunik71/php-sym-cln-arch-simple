# Design

## Context

`FileCleanupUploadsUseCase` (`Application/UseCase/File/Action`, см. `api/src/Application/AGENTS.md` → «Паттерн write-UseCase», «Масштаб и batch-переборы») удаляет истёкшие upload-сессии и upload-кандидаты. Сейчас после `deleteExpiredBatch()` он берёт `FileLockInterface::lockForUpdateByIds($completedFileIds)` на строки `files` и через `FileLifecycleService::deleteUnreferencedCandidates()` (Service/Lifecycle) проверяет `isReferenced()` и делает hard delete + `storage.purge`.

Мотив — `proposal.md`. Ограничения архитектуры:

- привязка файлов к ассету/аватару локи не берёт: проверка владения/активности в PREPARE (`listByIds` + `FileAssignmentService::assertAttachable`), поэтому `FOR UPDATE` на `files` гонку attach ↔ TTL-очистка не сериализует (`api/src/Application/AGENTS.md` → LOCK; `openspec/specs/files/spec.md` → Notes);
- временная сирота при гонке допустима и чинится `app:orphans:cleanup` (`openspec/specs/data-integrity/spec.md`);
- мапперы (`FileItemModelMapper`, `AssetMapper`, `UserViewModelMapper`) не ходят в БД: `FileItemModel` собирается из `fileId` и подписанного URL, поэтому чтение агрегата с сиротской ссылкой не требует строки `files`.

## Goals / Non-Goals

**Goals:**
- Убрать `FOR UPDATE` на `files` из очистки upload-кандидатов; читать активные файлы-кандидаты обычным `listByIds()` и удалять только без ссылок.
- Зафиксировать контракт «сирота не роняет чтение в 500; скачивание отсутствующего файла — `404 FILE_NOT_FOUND`» тестами и дельтой `data-integrity`.
- Явно зафиксировать в спеке/доке отсутствие лока и поведение при уже отсутствующей/soft-deleted строке `files`.

**Non-Goals:**
- Не трогать `FOR UPDATE SKIP LOCKED` в `deleteExpiredBatch()`: это атомарный claim батча `file_uploads`, а не защита от гонки attach.
- Не убирать `FileLockInterface` у `FileDeleteUnreferencedUseCase` (отдельный change).
- Не добавлять фильтрацию сиротских ссылок в read-пути/мапперы и новое логирование в cleanup.

## Decisions

**1. Вместо лока — `FileRepositoryInterface::listByIds()` + проверка ссылок.**
`FileCleanupUploadsUseCase` (UseCase Action) теряет зависимость `FileLockInterface`; после `deleteExpiredBatch()` для `Completed`-сессий вызывает `FileRepositoryInterface::listByIds($completedFileIds)` (Port, возвращает только активные строки; отсутствующие и soft-deleted пропускаются молча) и передаёт список в `FileLifecycleService::deleteUnreferencedCandidates()` (Service/Lifecycle, участвует в чужой транзакции, `TransactionManagerInterface` не использует). Сервис меняет сигнатуру на `list<FileModel>`, проверяет `isReferenced($file->id)` по каждой модели и вызывает `deleteBatch()` — без изменений в `DELETE ... RETURNING storage_key` и `storage.purge`.
Альтернатива — оставить map `id => FileModel` и `CollectionUtils::keyById`; отклонено: map нужен был только как результат лок-порта (ключи — id залоченных строк), списку моделей он не нужен.

**2. Мапперы и read-пути не меняем.**
Чтение ассета/профиля не запрашивает `files`: `AssetMapper`/`UserViewModelMapper` → `FileItemModelMapper` строит элемент из `fileId` и URL, значит сиротская ссылка даёт `200` с элементом, а скачивание по URL — `404 FILE_NOT_FOUND` (`FileDownloadQueryUseCase`). Фильтрация в маппере нарушила бы правило «Mapper не ходит в БД» (`api/src/Application/AGENTS.md` → Оркестрация), а фильтрация в read-SQL — это join/подзапрос на каждое чтение ради окна до ближайшего `app:orphans:cleanup`. Вместо кода — тесты-пины на `200`/`404` и сценарий в `data-integrity`.

**3. Никаких try/catch и логов в cleanup.**
`listByIds()` не бросает на отсутствующих/soft-deleted id; `deleteByIdsReturningStorageKeys()` удаляет только реально существующие строки и возвращает ключи только по ним. Исключений в штатном пути нет, поэтому «молча пропустить и залогировать» нечего: пропуск — нормальное состояние (`files` уже удалён `FileDeleteUnreferencedUseCase`/retention). Ошибка гонки на стороне attach — штатный `404/422` контракт, сирота — забота `app:orphans:cleanup`.

**4. Гонка cleanup ↔ `FileDeleteUnreferencedUseCase` без лока: hard-delete только активных строк.**
Оба пути удаляют только файл без ссылок. Чтобы гонка не укорачивала retention-окно soft-deleted кандидата, `DoctrineFileRepository::deleteByIdsReturningStorageKeys()` (Infrastructure) добавляет `AND deleted_at IS NULL`: если `FileDeleteUnreferencedUseCase` успел soft-deleted строку до `DELETE`, очистка удаляет 0 строк и не ставит `storage.purge` — строка чистится `app:data:cleanup-deleted`. Если cleanup удалил активную строку первым, `FileDeleteUnreferencedUseCase` получает пустой `lockForUpdateByIds()` и выходит; двойного purge нет (его ставит только statement, реально удаливший строку). Альтернатива — принять ранний hard delete soft-deleted кандидата и квалифицировать спеку — отклонена: противоречит контракту retention и делает текст дельты неверным.

## Риски / компромиссы

- [Attach в гонке с очисткой оставляет `asset_file`/`users.avatar_file_id` на отсутствующий файл] → `app:orphans:cleanup` удаляет/обнуляет ссылку (`file.detached` на отсутствующий файл — no-op); до этого чтение отдаёт `200`, скачивание — `404 FILE_NOT_FOUND`; клиент, вернувший id сироты в `PUT`, получит `422 FILE_NOT_FOUND` до чистки.
- [Отсутствие лока убирает сериализацию с `FileDeleteUnreferencedUseCase`] → hard-delete очистки фильтрует `deleted_at IS NULL` (см. Решение 4), поэтому конкурентный soft-delete оставляет файл retention-очистке; `FOR UPDATE` в `FileDeleteUnreferencedUseCase` остаётся без конкурентов и может быть снят отдельным change.
- [Существующий текст MODIFIED-требования `files/cleanup` >500 символов] → `openspec validate --strict` даёт warning; правило схемы требует сохранять MODIFIED-блок целиком, поэтому проверка change — `openspec validate` без `--strict` (warning принят).

## Migration Plan

Миграций БД и изменений формата данных нет — только код Application, тесты и документация. Откат: вернуть `FileLockInterface` в конструктор `FileCleanupUploadsUseCase` и вызов `lockForUpdateByIds()` (сигнатуру `deleteUnreferencedCandidates()` можно оставить списочной или вернуть map).

## Изменяемые файлы и тесты

- `api/src/Application/UseCase/File/Action/FileCleanupUploadsUseCase.php` — состав зависимостей и чтение файлов.
- `api/src/Application/Service/File/Lifecycle/FileLifecycleService.php` — `deleteUnreferencedCandidates(list<FileModel>)` и docblock.
- `api/src/Application/Port/File/FileRepositoryInterface.php` — docblock `deleteByIdsReturningStorageKeys()` (только активные строки).
- `api/src/Infrastructure/Persistence/Doctrine/Repository/DoctrineFileRepository.php` — `AND deleted_at IS NULL` в `deleteByIdsReturningStorageKeys()`.
- `api/tests/Application/ArchitectureTest.php` — пин: `FileCleanupUploadsUseCase` не импортирует `*LockInterface` (red-before-green для AC1).
- `api/tests/Application/UseCase/File/Action/FileCleanupUploadsUseCaseTest.php` — soft-deleted/отсутствующий файл-кандидат, hard-delete не трогает soft-deleted.
- `api/tests/Application/UseCase/Asset/Action/AssetCleanupOrphansUseCaseTest.php` — `asset_file` с существующим ассетом и отсутствующим файлом.
- `api/tests/Integration/Asset/AssetControllerTest.php`, `api/tests/Integration/User/UserControllerTest.php` — чтение с сиротой (`200`) и скачивание (`404 FILE_NOT_FOUND`); `relativePath()` вынесен в `api/tests/AuthenticatedWebTestCase.php` и переиспользован `FileControllerTest`.
- Спеки: `openspec/specs/data-integrity/spec.md` (дельта), `openspec/specs/files/cleanup/spec.md` (дельта + Notes), `openspec/specs/files/spec.md` (Notes); `api/src/Infrastructure/AGENTS.md` → «Локи и гонки», «Ссылки на файл».
- Новых портов, моделей, событий, миграций, ключей кэша и async-сообщений нет.
