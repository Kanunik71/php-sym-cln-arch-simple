# Proposal

**Задача**: Ввести `AccountEntity` (`id: uuid`, `name: string not null ≤255`, timestamps, `ownerId`, soft delete) и `accountId: uuid` во все сущности; User состоит в нескольких аккаунтах, аккаунты в профиле не выводятся; роли owner/admin/member: owner/admin добавляют/удаляют участников по email (admin может удалить admin, owner нельзя), переименовывает и удаляет аккаунт только owner. Пользователь без аккаунта может существовать и авторизоваться: регистрация с опциональным `accountName` (создаёт owned-аккаунт) или без; логин выбирает `accountId` → `lastAccountId` → токен без аккаунта, смена — `switch-account`; одновременно один активный аккаунт; `accountId` nullable в JWT; без аккаунта закрыта почти вся система (`403 ACCOUNT_REQUIRED`). Все use case других сущностей принимают `$accountId` наравне с `$userId`; данные изолированы по аккаунту (чужой — 404), owner-политики сохраняются, пользователи ищутся среди участников аккаунта, уведомления per-account. Аватар общий: глобальные файлы пользователя (`files.account_id = NULL`) доступны из любого аккаунта. Soft delete `accounts`/`users`/`tasks`/`task_groups`/`assets`/`files` + физическая чистка через 30 дней (конфигурируемо), технические таблицы — hard delete сразу; удалённый владелец сохраняет данные в общем аккаунте; лаг подписанных URL удалённого аккаунта допустим.
**Риск**: высокий

## Why

Сейчас единственный контекст авторизации и владения — `userId`. Нужны аккаунты с изоляцией данных, nullable-контекстом в JWT (accountless-режим) и soft delete на 30 дней.

## What Changes

- **BREAKING**: `Account` (роли, soft delete, участники по email) и `/api/accounts`: список, создание, переименование (owner), удаление (owner), участники; без аккаунта доступны `GET/POST /api/accounts` и `switch-account`.
- **BREAKING**: `accountId` у `tasks`, `task_groups`, `assets`, `files` (nullable: NULL — глобальный файл пользователя, аватар), `file_uploads`, `user_notification_preferences` (unique `(user_id, account_id)`), `refresh_tokens` (nullable); `users.last_account_id`; `account_users`; join-таблицы и `outbox_messages` без колонки (payload событий получает `accountId`).
- **BREAKING**: JWT с `accountId` (uuid|null), роли `ROLE_USER` (+`ROLE_ACCOUNT` при аккаунте); проверка членства и единственного активного аккаунта на каждом запросе при не-null `accountId` (без Redis); login/refresh/`switch-account`/регистрация с опциональным `accountName`; accountless-запросы к account-scoped маршрутам — `403 ACCOUNT_REQUIRED`.
- **BREAKING**: account-scoped use case/порты получают `$accountId`; чужие данные → 404; пользователи/поиск/уведомления — в пределах аккаунта; аватар глобальный; фон/события/кэш ключуются аккаунтом.
- **BREAKING**: soft delete `accounts`/`users`/`tasks`/`task_groups`/`assets`/`files` + `app:data:cleanup-deleted` (30 дней); технические строки доступа/сессий (`refresh_tokens`, `account_users`, `user_notification_preferences`, `file_uploads`, `outbox_messages`) — hard delete сразу; join-таблицы/`task_users` удаляются сразу при удалении задачи/ассета/группы/пользователя/участника, а у soft-deleted аккаунта остаются с его бизнес-данными до retention-чистки; удалённый владелец не сирота.
- Миграции — одна начальная; тесты/фикстуры/спеки обновляются.

## Capabilities

### New Capabilities

- `accounts`, `accounts/list`, `accounts/create`, `accounts/update`, `accounts/delete`, `accounts/members`: поля/роли/изоляция, управление аккаунтами и участниками.
- `auth/switch-account`: смена аккаунта, новая пара токенов.
- `data-retention`: soft delete, окно 30 дней, фоновая чистка, отложенный `storage.purge`.

### Modified Capabilities

- `auth`, `auth/login`, `auth/register`, `auth/refresh`: доступ, nullable-контекст в JWT, выбор аккаунта, опциональный `accountName`.
- `users/get`, `users/list`, `users/query`, `users/update`, `users/delete`: скоуп аккаунта, глобальный аватар, удаление с сохранением данных.
- `tasks/access`, `tasks/create`, `tasks/status`, `tasks/list`, `tasks/delete`, `tasks/recalculation`: account-scope, soft delete, события.
- `task-groups/access`, `task-groups/create`, `task-groups/bind`, `task-groups/status`, `task-groups/summary`, `task-groups/delete`, `task-groups/recalculate`: account-scope, soft delete, сводка/пересчёт.
- `assets/create`, `assets/images`, `assets/update`, `assets/view`, `assets/binding`: account-scope, soft delete.
- `files`, `files/upload`, `files/download`, `files/promote`, `files/cleanup`: scope файла, загрузка, лаг, очистка.
- `notifications`, `notifications/preferences`, `notifications/delivery`: настройки/доставка per-account.
- `async`, `data-integrity`, `console-observability`: payload/группировка, фоновая чистка, удалённый владелец не сирота.

## Impact

Application, Infrastructure (Doctrine, Security/JWT, Outbox, Scheduler, миграция вместо 12 старых), Presentation (AccountController, контроллеры/консоль), конфиг/env, тесты, спеки. Затронуты миграции, безопасность, async/outbox, фоновая очистка, целостность. Вне scope: приглашения, смена владельца/ролей, restore, Redis-кэш, публичный bucket.
