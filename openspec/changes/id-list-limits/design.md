# Design

## Context

См. `proposal.md` → Why. Текущее состояние:

- `AssetCreateModel` (`api/src/Application/Model/Asset/Action/AssetCreateModel.php`) и `AssetUpdateModel` (`.../AssetUpdateModel.php`), `TaskGroupCreateModel` (`api/src/Application/Model/TaskGroup/Action/TaskGroupCreateModel.php`) нормализуют списки id через `ArrayUtils::uniquePreservingOrder()`, но размер списков не ограничивают.
- `DoctrineFileRepository` (`api/src/Infrastructure/Persistence/Doctrine/Repository/DoctrineFileRepository.php`) — единственный репозиторий с `CHUNK_SIZE = 500`: режет списки в `listByIds()`, `lockForUpdateByIds()`, `deleteByIdsReturningStorageKeys()`. `FileEntityFetcher::listByIds()` / `lockForUpdateByIds()` строят дизъюнкцию `f.id = :idN` — по параметру на id.
- Фоновый обход `FileDeleteOwnedByUserUseCase` передаёт в `deleteByIdsReturningStorageKeys()` батч до 500 id — параметр `app.user_deletion.batch_size = 500` (`api/config/services.yaml`).

Правила слоёв: `api/src/Application/AGENTS.md` (Model — инварианты полей; Policy — предикаты по фактам), `api/src/Infrastructure/AGENTS.md` (Persistence/Doctrine, репозиторий не владеет транзакцией, SQL-константы из Entity).

## Goals / Non-Goals

**Goals:**
- Бизнес-лимиты размера списков id в request-моделях (ассет — 50, группа задач — 500), `ValidationException` → `422 VALIDATION_ERROR`.
- Один запрос на список id в `DoctrineFileRepository`.
- Тесты моделей; интеграционные проверки HTTP-контракта.

**Non-Goals:**
- Лимиты и чанкование в других репозиториях (`Task`, `User`, `Asset`, `TaskGroup`) и других request-моделях.
- Технический предел/assert размера списка id в репозитории: размеры списков держит бизнес-логика (request-модели).
- Ограничение количества связей, накопленных поштучными `attach`/`detach`.
- Миграции БД, async-сообщения, безопасность, изменение лимитов других полей.

## Decisions

### Application: лимиты — инварианты request-моделей

Лимиты проверяются в конструкторе request-модели после `ArrayUtils::uniquePreservingOrder()`: дубликаты нормализуются до проверки, поэтому не позволяют обойти лимит и не считаются в нём. Превышение — `ValidationException` (роль `UnprocessablePayload` → `422 VALIDATION_ERROR`). Константы лимитов объявляются в моделях и используются в тестах:

| Модель | Константа | Значение |
|--------|-----------|----------|
| `AssetCreateModel` | `MAX_TASK_IDS` | 50 |
| `AssetCreateModel` | `MAX_IMAGE_FILE_IDS` | 50 |
| `AssetUpdateModel` | `MAX_IMAGE_FILE_IDS` | 50 |
| `TaskGroupCreateModel` | `MAX_TASK_IDS` | 500 |

Альтернативы: Policy — отклонено, правило не требует данных из БД и относится к форме входа (инвариант модели, как `FileModel`/`TaskModel`); проверка в use case — отклонено, дублировало бы разбор для вложенного маршрута и не защищала бы прямой вызов модели.

### Infrastructure: репозиторий без чанкования

- `CHUNK_SIZE` и циклы `array_chunk()` удаляются из `listByIds()`, `lockForUpdateByIds()`, `deleteByIdsReturningStorageKeys()`; каждый метод выполняет один запрос.
- `sort($ids, SORT_STRING)` в `lockForUpdateByIds()` сохраняется — детерминированный порядок захвата локов.
- Репозиторий не проверяет размер списка: контракт размера обеспечивают request-модели; для внутренних вызовов размер задаёт вызывающий (фоновый `FileDeleteOwnedByUserUseCase` — батч 500 по `app.user_deletion.batch_size`, что укладывается в лимит параметров PostgreSQL 65 535).
- `listByIds()` маппит результат через `FileMapper::toModelArray()`; `lockForUpdateByIds()` — через `FileMapper::toModelMap()`, как соседние репозитории.
- `deleteByIdsReturningStorageKeys()` выполняет один `DELETE ... WHERE id IN (...)` с плейсхолдерами из `DoctrineUuidUtils::expandInList()`; `forget()` в `DoctrineIdentityMap` остаётся после удаления.
- Docblock-и `FileRepositoryInterface::deleteByIdsReturningStorageKeys()` и `FileLifecycleService::deleteBatch()`, упоминающие «one statement per chunk», приводятся к «одному запросу».

Альтернатива — оставить чанкование: отклонено, потому что вход в порт не ограничен для внутренних вызывающих, а чанкование в одном репозитории и отсутствие его в остальных непоследовательно. Альтернатива — технический assert/`LogicException` в репозитории при превышении размера: отклонено по решению пользователя — ограничения размера — ответственность бизнес-логики (request-моделей), а не адаптера.

### Presentation: без изменений кода

Контроллеры уже разбирают модели через `BaseController::parse()`; `ValidationException` из конструктора модели не является `InvalidArgumentException` и доходит до `ApiExceptionSubscriber` как `422 VALIDATION_ERROR`. Добавляются только интеграционные проверки.

## Risks / Trade-offs

- **BREAKING для клиентов с большими списками**: запросы с >50 файлами/задачами у ассета или >500 задачами у группы теперь получают `422 VALIDATION_ERROR` → зафиксировано в дельтах спек.
- Внутренний вызывающий, передавший неограниченно большой список id, упрётся в лимит параметров БД или получит тяжёлый запрос — осознанный выбор: размеры ограничиваются на входе (request-модели), репозиторий проверку не дублирует. Фоновый батч файлов — 500 id, один `DELETE ... IN` с 500 плейсхолдерами.
- Пятьдесят/пятьсот id в одном `OR`/`IN`-запросе без чанков — приемлемая стоимость для ограниченных списков; `listByIds` моделей ограничен 50, `TaskGroupCreateModel` — 500.
- Поштучные `attach` могут накопить больше связей, чем лимит создания → осознанно вне scope.

## Migration Plan

Миграций и изменений данных нет; откат — возврат правок кода и спек.
