# Proposal

**Задача**: Отказаться от JOIN в read-сборке связей внутри Infrastructure в пользу batch loading: единый batch-загрузчик заводим сразу под будущие многоуровневые графы (ассеты → задачи → пользователи), читаем все связи однотипно (включая to-one), без чанков, без warning-лога и без инвариантов количества связей; наблюдаемое поведение API не меняется.
**Риск**: обычный

## Why

Read-сборка в Infrastructure сейчас держится на fetch-join'ах ассоциаций: `AssetEntityFetcher::viewQuery()` джойнит две коллекции (`tasks` + `assetFiles`) и владельца, поэтому появляются декартово произведение, `uniqueById()`, двухэтапный запрос «страница id → повторный view-запрос по id»; `TaskEntityFetcher::viewQuery()` джойнит `taskUsers`. Мапперы читают связи прямо из ассоциаций Entity, и следующая вложенная read-модель (задачи → участники → пользователи) упрётся либо в новый fetch-join, либо в скрытый N+1.

Batch loading по id убирает декартово произведение и делает число запросов фиксированным и тестируемым. Use case'ы остаются тонкими: сборка read-модели спрятана за существующими портами в Infrastructure, контракт Application не меняется.

## What Changes

- Новый batch-загрузчик связей в Infrastructure (`Query/Common/`): создаётся на одну read-операцию, без static-состояния и кэша между запросами; типизированные методы под нужные сущности; дедуп id и переиспользование уже загруженного между уровнями графа; промах — ключа нет (tombstone/скип решает маппер).
- Read-гидратация ассетов и задач переводится на «корневой запрос по id + связи батчем по id»: `AssetEntityFetcher` (задачи, файлы, владелец), `TaskEntityFetcher` (`taskUsers`). Fetch-join'ы ассоциаций в read-путях, `uniqueById()` и повторный view-запрос по id удаляются.
- Связи и owned-строки читаются батчем по id владельца (`asset_task`, `asset_file`, `task_users`); списки id в новых запросах передаются через `IN` (`DoctrineUuidUtils::expandInList`), существующие `listByIds` фетчеров переиспользуются.
- Мапперы (`AssetMapper`, `TaskMapper`) получают сущности и карты предзагруженных связей; ассоциации Entity в read-пути не читаются, `assertInitialized` из read-пути уходит. Недостающий/удалённый владелец — существующий tombstone (`UserLightModelMapper::deleted`).
- Однотипность: владелец ассета (to-one) тоже загружается батчем, а не JOIN'ом.
- Write-путь задачи (`save` с синхронизацией `task_users`) сохраняет загрузку owned-коллекции для изменения — это не read-гидратация.
- Предикаты, scope и count остаются в SQL (`EXISTS`, join, count); join'ы Account-репозитория для lookup/скоупа не меняются.
- Тесты: фиксированное число запросов для 1 и N корней, дедуп повторяющихся id, отсутствие поштучных `SELECT ... WHERE id = ?`; актуализация `Infrastructure/AGENTS.md` (раздел «Гидратация»).

Вне scope: Application, Presentation и публичный JSON-контракт; миграции БД; write-пути и синхронизация связей; чанкование; warning-логи; инварианты количества связей; кэш между запросами; замена предикатных JOIN/EXISTS; Account-репозиторий.

## Capabilities

### New Capabilities

Нет.

### Modified Capabilities

Нет — чистая внутренняя переработка чтения без изменения наблюдаемого поведения; `skip_specs: true` в `.openspec.yaml`.

## Impact

Infrastructure: новые классы в `Persistence/Doctrine/Query/Common/` и `Query/{Asset,Task}/` (batch-загрузчик, фетчеры owned-строк), изменения `AssetEntityFetcher`, `TaskEntityFetcher`, `AssetMapper`, `TaskMapper`, `DoctrineAssetRepository`, `DoctrineTaskRepository`, видимость `listByIds` у `UserEntityFetcher`; документация `Infrastructure/AGENTS.md`. Тесты Infrastructure/Application. Миграций БД, изменений async-сообщений, кэша, security и Presentation нет.
