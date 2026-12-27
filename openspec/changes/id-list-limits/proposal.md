# Proposal

**Задача**: Убрать деление на чанки в `DoctrineFileRepository`; ограничить списки id в моделях (ассет — 50 файлов и 50 задач, группа задач — 500 задач); технических assert'ов в репозитории не добавлять — ограничения держит бизнес-логика.
**Риск**: обычный

## Why

Списки id в запросах не ограничены по размеру: `listByIds()` строит по одному bind-параметру на каждый id, поэтому большой список превращается в гигантский SQL и упирается в лимит параметров БД. Чанкование лишь маскирует проблему: множит запросы, лишает чтение единого снапшота вне транзакции и не даёт явного отказа. Нужны бизнес-лимиты на входе, а размеры списков держат request-модели.

## What Changes

- `AssetCreateModel`: не более 50 уникальных `taskIds` и не более 50 уникальных `imageFileIds`; `AssetUpdateModel`: не более 50 уникальных `imageFileIds`. Превышение — `422 VALIDATION_ERROR`; дубликаты нормализуются до проверки лимита.
- `TaskGroupCreateModel`: не более 500 уникальных `taskIds`; превышение — `422 VALIDATION_ERROR`.
- `DoctrineFileRepository`: убрать `CHUNK_SIZE` и чанк-циклы в `listByIds()`, `lockForUpdateByIds()`, `deleteByIdsReturningStorageKeys()`; `sort()` в `lockForUpdateByIds()` сохраняется; технических проверок размера списка в репозитории нет.
- Тесты моделей (граница, дубликаты), интеграционные тесты `422` на затронутых эндпоинтах; дельты спек.

## Capabilities

### New Capabilities

Нет.

### Modified Capabilities

- `assets/create`: лимит списков `taskIds[]` и `imageFileIds[]` — не более 50 уникальных значений, `422 VALIDATION_ERROR`.
- `assets/update`: лимит списка `imageFileIds[]` — не более 50 уникальных значений, `422 VALIDATION_ERROR`.
- `task-groups/create`: лимит списка `taskIds[]` — не более 500 уникальных значений, `422 VALIDATION_ERROR`.

## Impact

Application: request-модели `AssetCreateModel`, `AssetUpdateModel`, `TaskGroupCreateModel` и их тесты. Infrastructure: `DoctrineFileRepository`. Presentation: код не меняется, добавляются интеграционные проверки HTTP-контракта. Миграций БД, изменений async-сообщений и security нет. Вне scope: лимиты и чанкование в остальных репозиториях, технический предел размера списка в репозитории, поштучные `attach`/`detach` связей, изменение прочих правил валидации.
