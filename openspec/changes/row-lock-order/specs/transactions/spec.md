# Transactions — delta

## ADDED Requirements

### Requirement: Единый порядок типов строк

The API SHALL брать локи существующих строк в одном юните работы в порядке типов: `users → refresh_tokens → user_notification_preferences → file_uploads → accounts → account_users → tasks → task_users → task_groups → task_group_task → assets → asset_task → files → asset_file`. Внутри типа явные локи — по возрастанию `id`. `outbox_messages`, изменение уже заблокированной строки, `INSERT` новых строк и фоновые чистки (`app:data:cleanup-deleted`, `app:orphans:cleanup`) вне порядка.

#### Scenario: Удаление аккаунта идёт по порядку типов

- **GIVEN** аккаунт с участниками, настройками уведомлений, refresh-токенами и upload-сессиями
- **WHEN** владелец удаляет аккаунт
- **THEN** лок берётся сначала на `users` (сброс `last_account_id`), затем на `refresh_tokens`, `user_notification_preferences`, `file_uploads`, `accounts` (soft delete) и `account_users`

#### Scenario: Снятие участника идёт по порядку типов

- **GIVEN** пользователь — участник аккаунта с задачами, настройками уведомлений, refresh-токенами и upload-сессиями
- **WHEN** владелец снимает участника
- **THEN** первым берётся лок `users`, затем удаляются `refresh_tokens`, `user_notification_preferences`, `file_uploads`, `account_users`, `task_users`; сброс `last_account_id` — изменение уже заблокированной строки `users`

#### Scenario: Удаление пользователя идёт по порядку типов

- **GIVEN** пользователь с owned-аккаунтами, аватаром, токенами, настройками, upload-сессиями и участием в задачах
- **WHEN** пользователь удаляет профиль
- **THEN** первым берётся лок `users` (`FOR UPDATE`), owned-аккаунты читаются после лока; затем меняются `refresh_tokens`, `user_notification_preferences`, `file_uploads`, `accounts` (owned soft-deleted), `account_users`, `task_users`; профиль помечается soft-deleted как изменение уже заблокированной строки `users`

### Requirement: Корень раньше подсущностей

Если юнит работы блокирует или изменяет корень сущности, лок корня (явный `FOR UPDATE`/`FOR KEY SHARE` или первая мутация существующей строки `UPDATE`/`DELETE`) SHALL браться раньше изменения или удаления существующих подсущностей; лок второго корня связи не требуется, если он не участвует в юните работы. `INSERT` новых строк (включая связи) порядок не нарушает.

#### Scenario: Удаление ассета блокирует корень раньше связей

- **GIVEN** ассет с изображениями и связью с задачей
- **WHEN** владелец удаляет ассет
- **THEN** первым оператором изменения является `UPDATE assets` (soft delete с инкрементом версии), затем удаляются `asset_task` и `asset_file`, затем пишется outbox-интент `file.detached`

#### Scenario: Обновление ассета меняет корень раньше изображений

- **GIVEN** ассет с набором изображений
- **WHEN** владелец обновляет ассет, заменяя набор изображений
- **THEN** лок строки `assets` (`UPDATE assets` с проверкой версии) берётся раньше изменения/удаления существующих строк `asset_file` (новые строки `asset_file` MAY вставляться до — `INSERT` порядок не нарушает), поэтому конкурентные обновление и удаление ассета берут локи в одном порядке

#### Scenario: Добавление участника блокирует users до вставки account_users

- **GIVEN** пользователь добавляется в аккаунт
- **WHEN** выполняется добавление участника
- **THEN** сначала берётся лок существующей строки `users`, и только затем вставляются новые строки `account_users` и `user_notification_preferences`

### Requirement: Подсущности в блоках сущностей

Подсущности SHALL входить в блок основной сущности и идти после её корня: `users` — `refresh_tokens`, `user_notification_preferences`, `file_uploads`; `accounts` — `account_users`; `tasks` — `task_users`; `task_groups` — `task_group_task`; `assets` — `asset_task`; `files` — `asset_file`. Связь двух корней входит в блок более позднего. Главный порядок: `users → accounts → tasks → task_groups → assets → files`. Ссылки-колонки корня (`users.avatar_file_id`) принадлежат типу корня.

#### Scenario: Удаление задачи чистит связи в порядке блоков

- **GIVEN** задача с участниками, связями с группами и ассетами
- **WHEN** владелец удаляет задачу
- **THEN** первым блокируется корень `tasks`, затем удаляются `task_users`, `task_group_task`, `asset_task`, и задача помечается soft-deleted

#### Scenario: Удаление ассета удаляет связи его блока

- **GIVEN** ассет с изображениями и связью с задачей
- **WHEN** владелец удаляет ассет
- **THEN** `assets` меняется раньше `asset_task`, а `asset_task` — раньше `asset_file` (порядок типов `assets → asset_task → files → asset_file` без `files` в этом юните работы)
