# Proposal

**Задача**: переработать batch-загрузку read-связей в Infrastructure по образцу `EntityMap` / `EntitiesMap` / `*CollectionService` из `hc-next`: общий сборщик `Relations` с типизированными картами-очередями (`addIds` → `load` → `loadFull`), сборка связей под сущность и read-модель (light / view / detail), одинаковый вид read-методов во всех репозиториях; убрать дублирующий `ArrayUtils::uniquePreservingOrder` из пути загрузки (дедуп — только на SQL-границе) и ручной flatten в `DoctrineAssetRepository`; наблюдаемое поведение API не меняется.
**Риск**: обычный

## Why

После перехода на batch loading read-логика репозиториев выросла в ручной оркестратор: `DoctrineAssetRepository::loadRelations()` сам собирает id, дедуплицирует их на каждом шаге, склеивает id задач вложенным циклом, вызывает типизированные методы контекста и вручную собирает карты обратно. `DoctrineTaskRepository` делает то же короче, но другим кодом. `DoctrineBatchLoaderContext` дополнительно дедуплицирует входы через `uniquePreservingOrder`, хотя очереди и карты по id уже уникальны. Новые сущности и модели (light / detail / иной набор связей) потребуют копировать этот оркестратор.

В `hc-next` тот же класс задач уже решён общим `EntitiesMap` с типизированными картами (`EntityMap`): `addIds` складывает id в очередь, `load()` одного вида и `EntitiesMap::load()` (loadFull) загружают всё накопленное, а `*CollectionService::prepareMap*` описывают набор связей под конкретную модель цепочкой вызовов. Перенос этой схемы в Doctrine-проект делает read-путь единообразным и убирает лишние проходы по массивам.

## What Changes

- Новый слой `Persistence/Doctrine/Relations/`: общий сборщик `DoctrineRelations` с типизированными корзинами `EntityRelationMap` (id → Entity) и `ListRelationMap` (parentId → list) и фабрикой `DoctrineRelationsFactory`; очереди `addIds`, явные `load()` у корзин, `DoctrineRelations::load()` (loadFull), кэш промахов, скоуп по `accountId` для account-scoped связей.
- Сборка связей под сущность/модель: `AssetRelationsLoader` (`prepareView`, `prepareDetail`) и `TaskRelationsLoader` (`prepareView`, `prepareUsers`); репозитории только создают/наполняют relations, вызывают `load()` и передают результат в маппер.
- Мапперы `AssetMapper` и `TaskMapper` читают связи из типизированных корзин `DoctrineRelations`; `AssetReadRelations` и `DoctrineBatchLoader`/`DoctrineBatchLoaderContext` удаляются; `AssetEntityFetcher::listTasksByAssetIds()` отдаёт задачи ассетов уже сгруппированными.
- Дедупликация id остаётся только на SQL-границе (фетчеры, локи, raw SQL репозиториев); из контекста/сборщика и репозиториев `uniquePreservingOrder` уходит; ручной flatten id задач в `DoctrineAssetRepository` удаляется.
- Тесты слоя Relations вместо `DoctrineBatchLoaderTest`, обновление `Infrastructure/AGENTS.md`, `api/AGENTS.md`, `api/tests/AGENTS.md`.

Вне scope: Application, Presentation, публичный HTTP-контракт, БД/миграции, write-пути, локи и их порядок, async/outbox, кэш, поведение API.

## Capabilities

### New Capabilities

Нет.

### Modified Capabilities

Нет — внутренняя переработка read-слоя Infrastructure без изменения наблюдаемого поведения (`skip_specs: true`).

## Impact

Infrastructure (`api/src/Infrastructure/Persistence/Doctrine/`): новый каталог `Relations/`, изменения `Mapper/AssetMapper.php`, `Mapper/TaskMapper.php`, `Repository/DoctrineAssetRepository.php`, `Repository/DoctrineTaskRepository.php`, `Query/Asset/AssetEntityFetcher.php`; удаление `Query/Common/DoctrineBatchLoader.php`, `Query/Common/DoctrineBatchLoaderContext.php`, `Query/Asset/AssetReadRelations.php`. Тесты Infrastructure и документация `AGENTS.md`. Миграций БД, изменений Application/Presentation/async/безопасности нет.
