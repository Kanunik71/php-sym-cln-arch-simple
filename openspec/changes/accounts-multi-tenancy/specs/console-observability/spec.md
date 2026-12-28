# Console Observability Spec Delta

## MODIFIED Requirements

### Requirement: Сводки фоновых задач без idle-шума

The API SHALL писать `INFO`-сводку фоновой команды только при выполненной работе: `app:data:cleanup-deleted` — с `purged`, `app:files:cleanup-tmp`, `app:files:cleanup-uploads` и `app:auth:cleanup-refresh-tokens` — с `deleted`, `app:outbox:relay` — с `processed`. При нулевом счётчике `INFO`-запись SHALL NOT писаться; в каждой сводке SHALL быть поле `command`.

#### Scenario: Очистка пользователей выполнила работу

- **GIVEN** есть soft-deleted записи старше окна хранения (в т.ч. пользователи)
- **WHEN** выполняется `app:data:cleanup-deleted`
- **THEN** написана `INFO`-запись с `command = app:data:cleanup-deleted` и `purged > 0`

#### Scenario: Пустой прогон фоновой очистки

- **GIVEN** подходящих записей нет
- **WHEN** выполняется любая из команд `app:data:cleanup-deleted`, `app:files:cleanup-tmp`, `app:files:cleanup-uploads`, `app:auth:cleanup-refresh-tokens` или `app:outbox:relay`
- **THEN** `INFO`-сводка не пишется; остаётся только `DEBUG`-событие завершения прогона (`command`, `run_id`, `outcome`, `exit_code`, `duration_ms`)

#### Scenario: Очистка временных файлов выполнила работу

- **GIVEN** есть временные файлы старше TTL
- **WHEN** выполняется `app:files:cleanup-tmp`
- **THEN** написана `INFO`-запись с `command = app:files:cleanup-tmp` и `deleted > 0`

#### Scenario: Очистка upload-сессий выполнила работу

- **GIVEN** есть устаревшие upload-сессии
- **WHEN** выполняется `app:files:cleanup-uploads`
- **THEN** написана `INFO`-запись с `command = app:files:cleanup-uploads` и `deleted > 0`

#### Scenario: Очистка refresh-токенов выполнила работу

- **GIVEN** есть просроченные или отозванные refresh-токены старше retention
- **WHEN** выполняется `app:auth:cleanup-refresh-tokens`
- **THEN** написана `INFO`-запись с `command = app:auth:cleanup-refresh-tokens` и `deleted > 0`

#### Scenario: Relay обработал интенты

- **GIVEN** в outbox есть готовые интенты
- **WHEN** выполняется `app:outbox:relay`
- **THEN** написана `INFO`-запись с `command = app:outbox:relay` и `processed > 0`

### Requirement: Логирование ручного пересчёта

The API SHALL логировать команду `app:task-groups:recalculate <id> --account-id=<uuid>`: при успехе — `INFO` с `command` и `task_group_id`, при отсутствии группы в аккаунте — `WARNING` с теми же полями. Код возврата и вывод `writeln` при этом не меняются.

#### Scenario: Пересчёт найденной группы

- **GIVEN** группа задач с переданным id существует в указанном аккаунте
- **WHEN** выполняется `app:task-groups:recalculate <id> --account-id=<uuid>`
- **THEN** написана `INFO`-запись с `command = app:task-groups:recalculate` и `task_group_id = <id>`

#### Scenario: Группа не найдена

- **GIVEN** группы задач с переданным id нет в указанном аккаунте
- **WHEN** выполняется `app:task-groups:recalculate <id> --account-id=<uuid>`
- **THEN** написана `WARNING`-запись с `command = app:task-groups:recalculate` и `task_group_id = <id>`, команда возвращает `FAILURE`
