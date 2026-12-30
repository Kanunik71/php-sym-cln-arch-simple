# Design

## Context

Спека `transactions` (дельта) задаёт единый порядок захвата блокировок строк. Сейчас в `api/src/Application/AGENTS.md` («Паттерн write-UseCase → LOCK») и `api/src/Infrastructure/AGENTS.md` («Локи и гонки») закреплён только порядок явных локов `users → tasks → task_groups → assets → files`; подсущности и неявные локи от raw-мутаций (`UPDATE`/`DELETE`) в нём отсутствуют. Из-за этого `AssetLifecycleService::deleteBatch` удаляет `asset_file`/`asset_task` до soft-delete ассета и берёт локи в обратном порядке относительно `AssetUpdateUseCase` (на flush Doctrine обновляет существующие `assets` раньше `asset_file`).

## Goals / Non-Goals

**Goals:**
- Зафиксировать полный порядок типов строк и правило «корень раньше подсущностей» в `openspec/specs/transactions/spec.md` как единственном каноне.
- Привести к порядку `AssetLifecycleService::deleteBatch` и существующие сценарии accounts/users, которые его нарушают.
- Сохранить существующие контракты: сериализацию `UserDeleteUseCase` ↔ `AccountCreateUseCase` (owned-аккаунт не создаётся после чтения списка) и идемпотентность.
- Покрыть порядок SQL-операторов тестами.

**Non-Goals:**
- Новые лок-порты (`AccountLockInterface` и т.п.) — не заводятся.
- Фоновые `app:data:cleanup-deleted`/`app:orphans:cleanup` не меняются (работают по soft-deleted строкам отдельными фазами).
- Миграции БД, async-контракты, Presentation, security — не меняются.

## Decisions

### Канонический порядок

Полный порядок типов строк (из дельты `transactions`):

`users → refresh_tokens → user_notification_preferences → file_uploads → accounts → account_users → tasks → task_users → task_groups → task_group_task → assets → asset_task → files → asset_file`

- Основные сущности: `users → accounts → tasks → task_groups → assets → files`.
- Подсущности входят в блок основной сущности: `users` — `refresh_tokens`, `user_notification_preferences`, `file_uploads`; `accounts` — `account_users`; `tasks` — `task_users`; `task_groups` — `task_group_task`; `assets` — `asset_task`; `files` — `asset_file`.
- Связь двух корней — в блоке более позднего корня по главному порядку: `account_users` после `accounts` (и `users`), `task_users` после `tasks` (и `users`), `task_group_task` после `task_groups` (и `tasks`), `asset_task` после `assets` (и `tasks`), `asset_file` после `files` (и `assets`). `users.avatar_file_id` — колонка `users`, принадлежит блоку `users`.
- `users` идёт раньше `accounts`: так `UserDeleteUseCase` блокирует `users` (`FOR UPDATE`) до чтения owned-аккаунтов и сохраняет сериализацию с `AccountCreateUseCase` (`FOR KEY SHARE` на `users` до вставки аккаунта — см. `openspec/specs/users/delete/spec.md`, Notes). Альтернатива «`accounts` первым» отклонена: она ломает эту сериализацию или требует перечитывать owned-аккаунты после лока с исключением из порядка.
- Альтернатива «не включать `accounts`» отклонена: `AccountLifecycleService` и `UserDeleteUseCase` берут локи `users`/`accounts`/`account_users` в одном юните работы.

### Правило захвата лока

Порядок — про **захват блокировок существующих строк** (явный `FOR UPDATE`/`FOR KEY SHARE` или первая `UPDATE`/`DELETE`-мутация строки). Изменение уже заблокированной строки (например, `UPDATE users SET deleted_at` на flush или `UPDATE users SET last_account_id`) и `INSERT` новых строк порядок не нарушают. Внутри типа явные локи — по возрастанию `id` (как в `*LockInterface`); пакетные `UPDATE`/`DELETE` берут строки в порядке плана БД — остаточные редкие дедлоки покрывает ретрай `DoctrineTransactionManager`. Alternative: требовать буквальный порядок каждого SQL-оператора — отклонено, ломает ORM-flush (soft delete корня в конце `run()` после лока корня в LOCK; Doctrine ORM 3.7 на flush сначала выполняет INSERT новых строк, затем UPDATE в порядке имени класса — `AssetEntity` раньше `AssetFileEntity`, затем DELETE; новые строки `asset_file` не лочат существующие строки и подпадают под исключение для INSERT).
- Связь двух корней не требует лока второго корня, если он не участвует в юните работы (`TaskLifecycleService::delete` удаляет `task_group_task` без лока `task_groups`; `AccountMemberRemoveUseCase` удаляет `account_users` без лока `accounts`).

### Изменения по слоям

**Application (Service/Lifecycle, UseCase Action):**

- `Service/Asset/Lifecycle/AssetLifecycleService::deleteBatch`: порядок вызовов — `assetRepository->deleteByIds($assetIds)` (raw `UPDATE assets` с инкрементом версии — лок корня первым), затем `assetTaskLink->detachByAssetIds($assetIds)`, затем `assetImageLink->deleteByAssetIdsReturningFileIds($assetIds)`, затем `fileAssignmentService->detach($fileIds)`. Обновить docblock (порядок и причина).
- `Service/Account/Lifecycle/AccountLifecycleService::softDeleteAndDetachAccess`: порядок вызовов — `userRepository->clearLastAccountIdByAccountId` (`users`), `refreshTokenRepository->deleteAllForAccount` (`refresh_tokens`), `notificationPreferenceRepository->deleteAllForAccount` (`user_notification_preferences`), `storagePurgeService->deleteUploadsByAccountId` (`file_uploads`), `accountRepository->softDelete` (`accounts`, raw immediate UPDATE), `accountRepository->deleteAllMembersByAccountId` (`account_users`). В `AccountDeleteUseCase` вызов не меняется.
- `UseCase/User/Action/UserDeleteUseCase`: убрать зависимость от `AccountLifecycleService`; в `run()` стадии по типам: `users` (сначала `userLock->lockForUpdateByIds`, затем `listOwnedByUserId` — owned-аккаунты читаются после лока, поэтому созданный конкурентно `AccountCreateUseCase` аккаунт попадает в список; затем `clearLastAccountIdByAccountId` для owned, `userAvatarLink->clearByFileIds`, `fileAssignmentService->detach`) → `refresh_tokens` (owned + user) → `user_notification_preferences` (owned + user) → `file_uploads` (`deleteUploadsByAccountId` owned + `deleteUploadsByOwnerId`) → `accounts` (`softDelete` owned) → `account_users` (`deleteAllMembersByAccountId` owned + `deleteMembershipsByUserId`) → `task_users` (`deleteUsersByUserId`) → `userRepository->delete($user)` (soft delete на flush уже залоченной строки). Закрытие повторяемо: owned-аккаунты читаются внутри `run()` после лока, поэтому retry перечитывает состояние.
- `UseCase/Account/Action/AccountMemberRemoveUseCase`: добавить `UserLockInterface`; в `run()` первым шагом `lockForUpdateByIds([$targetUserId])`, решение о сбросе `last_account_id` — по залоченной модели; затем `refreshTokenRepository->deleteAllForUserAndAccount` (`refresh_tokens`) → `notificationPreferenceRepository->deleteByOwnerIdAndAccountId` (`user_notification_preferences`) → `storagePurgeService->deleteUploadsByOwnerIdAndAccountId` (`file_uploads`) → `accountRepository->removeMember` (`account_users`) → `taskRepository->deleteUsersByUserIdAndAccountId` (`task_users`) → `userRepository->updateLastAccountId` (изменение уже залоченной строки `users`). Предпроверку `$targetUser` в PREPARE убрать (раньше она читала `lastAccountId` без лока).

Без изменений (уже соответствуют): `TaskDeleteUseCase`/`TaskLifecycleService` (явный `FOR UPDATE tasks` первым), `TaskGroupDeleteUseCase`/`TaskGroupLifecycleService`, `TaskGroupAttachTaskUseCase`/`TaskGroupRemoveTaskUseCase`, `TaskChangeStatusUseCase`, `FileUploadConfirmUseCase`, `FileCleanupUploadsUseCase`, `FileDeleteUnreferencedUseCase`, `UserUpdateUseCase`, `UserSwitchAccountUseCase`, `AccountCreateUseCase`, `AccountMemberAddUseCase` (только `INSERT` новых строк после лока `users`).

**Infrastructure (Doctrine Repository):**

- `DoctrineAccountRepository::softDelete(AccountModel $account)`: заменить ORM `findEntity` + `markDeleted` + `persist` на immediate raw `UPDATE accounts SET deleted_at = :deletedAt WHERE id = :id AND deleted_at IS NULL` (параметры через `DoctrineUuidUtils`, константы `AccountEntity::TABLE/COLUMN_*`, forget в `DoctrineIdentityMap`). Причина: ORM-вариант уходит в flush в конце `run()`, и лок `accounts` берётся позже остальных строк. Сигнатура порта и идемпотентность (повторный вызов — no-op по `deleted_at IS NULL`) сохраняются.

**Presentation:** без изменений.

**Миграции:** нет. **Async/outbox:** новых типов нет; порядок `INSERT` в `outbox_messages` не регулируется. **Кэш:** без изменений.

### Документация

- `api/src/Application/AGENTS.md` («Паттерн write-UseCase → LOCK», «Аккаунты и accountless-режим»): полный порядок со ссылкой на `openspec/specs/transactions/spec.md`, правило «корень раньше подсущностей», актуализировать описание `AccountLifecycleService`/`UserDeleteUseCase`.
- `api/src/Infrastructure/AGENTS.md` («Локи и гонки», «Soft delete»): полный порядок, raw immediate soft delete `accounts`/`assets`, оговорка про фоновые чистки вне порядка.
- `openspec/specs/users/delete/spec.md` (Notes): `UserDeleteUseCase` больше не делегирует owned-аккаунты в `AccountLifecycleService`, а раскладывает стадии по типам; лок `users` по-прежнему до чтения owned-аккаунтов (сериализация с `AccountCreateUseCase`).
- `openspec/specs/data-integrity/spec.md` (Notes): ссылка на требование порядка.
- `openspec/specs/transactions/spec.md` (Purpose): упомянуть порядок захвата блокировок строк.

### Тесты

- Новый трейт-помощник `tests/Support/Trait/Tool/SqlQueryCaptureTrait` поверх `doctrine.debug_data_holder` (DoctrineBundle `DebugMiddleware` активен в test/debug): `captureSql(callable)` возвращает SQL соединения `default`, `assertSqlOrder($statements, $needles)` проверяет относительный порядок фрагментов (игнорируя PREPARE SELECT-ы); добавить в `api/tests/AGENTS.md`.
- `tests/Application/Service/Asset/Lifecycle/AssetLifecycleServiceTest`: `UPDATE assets` раньше `DELETE FROM asset_task`, раньше `DELETE FROM asset_file`, раньше `INSERT INTO outbox_messages`.
- `tests/Application/UseCase/Asset/Action/AssetUpdateUseCaseTest`: обновление с удалением/перестановкой существующих изображений (без новых INSERT) — `UPDATE assets` раньше `UPDATE asset_file` и `DELETE FROM asset_file`.
- `tests/Application/UseCase/Account/Action/AccountDeleteUseCaseTest`: `UPDATE users` → `DELETE refresh_tokens` → `DELETE user_notification_preferences` → `DELETE file_uploads` → `UPDATE accounts` → `DELETE account_users`.
- `tests/Application/UseCase/Account/Action/AccountMemberRemoveUseCaseTest`: первым `FOR UPDATE` (`users`), затем `refresh_tokens` → `user_notification_preferences` → `file_uploads` → `account_users` → `task_users`, затем `UPDATE users` (`last_account_id`).
- `tests/Application/UseCase/Account/Action/AccountMemberAddUseCaseTest`: `FOR UPDATE` (`users`) раньше `INSERT account_users`, раньше `INSERT user_notification_preferences`.
- `tests/Application/UseCase/User/Action/UserDeleteUseCaseTest`: `FOR UPDATE` (`users`) раньше `FROM accounts` (чтение owned после лока), `UPDATE users last_account_id`, `UPDATE users avatar_file_id`, `refresh_tokens` → `user_notification_preferences` → `file_uploads` → `UPDATE accounts` → `account_users` → `task_users` → `UPDATE users deleted_at`.
- `tests/Application/UseCase/Task/Action/TaskDeleteUseCaseTest`: `FOR UPDATE` (`tasks`) → `UPDATE tasks` (дети) → `task_users` → `task_group_task` → `asset_task` → `SET deleted_at`.

## Risks / Trade-offs

- [Реордер `UserDeleteUseCase`/`AccountLifecycleService`/`AccountMemberRemoveUseCase` меняет порядок SQL в существующих сценариях] → покрыть ассертами порядка и прогнать профильные тесты + весь `phpunit`; поведенческие контракты не меняются.
- [Гонка `UserDeleteUseCase` ↔ `AccountCreateUseCase`] → лок `users FOR UPDATE` берётся до чтения owned-аккаунтов (как в `users/delete` Notes); тест проверяет, что `FOR UPDATE` в SQL идёт раньше `SELECT ... FROM accounts`.
- [`DebugDataHolder`/`DebugMiddleware` может быть недоступен в test-конфиге] → проверено на `AssetLifecycleServiceTest`; при смене окружения — test-only DBAL middleware через `doctrine.dbal.middlewares` в `when@test`.
- [Пакетные `UPDATE`/`DELETE` по нескольким `id` не гарантируют порядок строк планом БД] → в требовании зафиксированы явные локи по `id`; остаточные дедлоки покрывает ретрай транзакции (`transactions`: повтор при `conflict`).
- [Остаточные гонки (например, добавление участника в удаляемый аккаунт) не закрываются порядком] → вне scope, как и раньше: допустимые временные сироты + `app:orphans:cleanup`/retention.

## Migration Plan

Миграций нет. Деплой — обычная выкладка кода; откат — revert изменений кода/документации (состояние БД не меняется).
