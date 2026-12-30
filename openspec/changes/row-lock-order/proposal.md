# Proposal

**Задача**: поменять порядок вызовов в `AssetLifecycleService::deleteBatch` (корень ассета должен блокироваться раньше `assetTask`/`assetImage`); в спеках жёстко прописать порядок блокировок и мутаций строк: главный порядок основных сущностей и для каждой сущности порядок её подсущностей, чтобы реверс порядка (как с `asset_file` до `assets`) не повторялся.
**Риск**: высокий

## Why

Строковые локи в одном юните работы берутся не только явными `*LockInterface`-локами, но и первыми мутациями (raw `UPDATE`/`DELETE`). `AssetLifecycleService::deleteBatch` удаляет `asset_file`/`asset_task` раньше soft-delete ассета, а `AssetUpdateUseCase` на flush обновляет корень `assets` раньше изменений существующих `asset_file` — встречный порядок локов даёт дедлок (лечится ретраем, но это лишние попытки и возможный `500` при исчерпании). Общий порядок локов в `AGENTS.md` описан только для основных сущностей и не покрывает подсущности/связи, поэтому ошибка воспроизводится.

## What Changes

- `AssetLifecycleService::deleteBatch`: сначала soft-delete ассета (инкремент версии), затем `asset_task`, затем `asset_file`, затем outbox-отсрочка файлов.
- В `transactions` spec — три новых требования: «Единый порядок типов строк» (`users → refresh_tokens → user_notification_preferences → file_uploads → accounts → account_users → tasks → task_users → task_groups → task_group_task → assets → asset_task → files → asset_file`, внутри типа явные локи по `id`), «Корень раньше подсущностей», «Подсущности в блоках сущностей» (главный порядок `users → accounts → tasks → task_groups → assets → files`, связь двух корней — в блоке более позднего).
- Приведение существующих сценариев к порядку: `AccountLifecycleService` (`users` → `refresh_tokens` → `user_notification_preferences` → `file_uploads` → `accounts` → `account_users`), `UserDeleteUseCase` (лок `users` до чтения owned-аккаунтов, затем стадии по типам), `AccountMemberRemoveUseCase` (лок `users` первым, затем `refresh_tokens` → `user_notification_preferences` → `file_uploads` → `account_users` → `task_users`), `DoctrineAccountRepository::softDelete` (raw immediate `UPDATE accounts`).
- `api/src/Application/AGENTS.md`, `api/src/Infrastructure/AGENTS.md`, Notes `users/delete` и `data-integrity`, Purpose `transactions`; тесты порядка SQL (трейт поверх `doctrine.debug_data_holder`).

Вне scope: новые лок-порты и `AccountLockInterface`; фоновые `app:data:cleanup-deleted` и `app:orphans:cleanup` (работают по soft-deleted строкам отдельными фазами); миграции, async-контракты, безопасность не меняются.

## Capabilities

### New Capabilities

Нет.

### Modified Capabilities

- `transactions`: новые требования «Единый порядок типов строк», «Корень раньше подсущностей», «Подсущности в блоках сущностей» (канон порядка локов и сценарии).

## Impact

Application: `Service/Asset/Lifecycle/AssetLifecycleService`, `Service/Account/Lifecycle/AccountLifecycleService`, `UseCase/User/Action/UserDeleteUseCase`, `UseCase/Account/Action/AccountMemberRemoveUseCase`; Infrastructure: `DoctrineAccountRepository::softDelete` (immediate raw soft-delete); тесты `tests/Application/**`, трейт `tests/Support/Trait/Tool/SqlQueryCaptureTrait`; документация `AGENTS.md`, Notes `users/delete` и `data-integrity`, Purpose `transactions`. Миграций БД, изменений async-сообщений и security нет.
