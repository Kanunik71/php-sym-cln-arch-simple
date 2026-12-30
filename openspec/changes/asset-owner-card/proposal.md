# Proposal

**Задача**: В ответах ассетов заменить `ownerId` на карточку владельца `owner` (`UserLightModel`: `id`, `displayName`, `email`, `avatar`, `deleted`) — в detail и view/list; `displayName` = `fname + lname` или `email`, у удалённого владельца `displayName = "Deleted"`; пока реализовать через JOIN, единый batch-загрузчик карточек отложить.
**Риск**: высокий

## Why

Клиенту ассета нужна краткая карточка владельца (имя, email, аватар), а не только голый `ownerId`: иначе он вынужден отдельно запрашивать пользователей. В списках ассетов задачи (`GET /api/tasks/{taskId}/assets`) владельцы разные, а в детали карточка нужна для единообразного рендера. Ссылки на удалённых пользователей при этом сохраняются в данных, поэтому карточка должна отдавать валидный tombstone, а не ломать чтение.

## What Changes

- **BREAKING**: из JSON-ответов ассетов (`AssetDetailModel`, `AssetViewModel`) удаляется поле `ownerId`; вместо него добавляется объект `owner` из полей `id`, `displayName`, `email`, `avatar` (`{id, url}`|null), `deleted` (bool).
- `displayName` активного владельца — `trim(fname + " " + lname)`, если пусто — `email`; у удалённого/отсутствующего владельца — `"Deleted"`, `email` и `avatar` — `null`, `deleted = true`.
- `owner` добавляется в detail (`GET /api/assets/{id}`) и view/list (`GET /api/assets`, `GET /api/tasks/{taskId}/assets`, ответы создания/обновления ассета, возвращающие `AssetViewModel`).
- Загрузка владельца — через JOIN в существующем fetch-запросе (Infrastructure), без отдельного batch-загрузчика.
- Обновляются дельты спек `assets`, `assets/view`, `data-retention`, `users/delete`, `accounts/members` и тесты.

Вне scope: удаление/переименование внутреннего `ownerId` в persistence-моделях и портах; карточка владельца в задачах, группах и файлах; единый batch-загрузчик карточек пользователей; запрет ссылок на удалённых пользователей и переназначение владельцев; миграции БД, async, безопасность/доступы (проверка прав остаётся прежней).

## Capabilities

### New Capabilities

Нет.

### Modified Capabilities

- `assets`: поля ассета и состав ответа — `owner`-карточка вместо `ownerId`; семантика активного, удалённого и отсутствующего владельца.
- `assets/view`: detail и список ассетов задачи возвращают карточку владельца, включая tombstone удалённого владельца.
- `data-retention`, `users/delete`, `accounts/members`: читаемость данных с удалённым владельцем/участником — владелец сохраняется в ответах как `owner` (`owner.id`; у удалённого профиля `owner.deleted = true`, у активного пользователя, удалённого из аккаунта, — обычная карточка).

## Impact

Application: новая response-модель `UserLightModel`, маппер `UserLightModelMapper`, изменение `AssetDetailModel`/`AssetViewModel` (`fromArray`/`toArray`), `AssetQueryUseCase` (проверка владельца по `owner->id`). Infrastructure: `AssetEntityFetcher` (JOIN владельца), `AssetEntity` (nullable-ассоциация для left join), `AssetMapper`, `UserMapper` в `AssetMapper`. Presentation и маршруты не меняются. Публичный JSON-контракт ломается удалением `ownerId`. Безопасность/доступы: проверки не меняются, но в ответах ассетов появляются email и аватар активного владельца (видны тем, у кого есть доступ к ассету/задаче); у удалённого профиля PII скрывается tombstone-ом. Миграций БД и async-сообщений нет.
