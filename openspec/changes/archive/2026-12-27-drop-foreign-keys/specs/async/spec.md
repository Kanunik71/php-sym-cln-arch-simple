# Spec Delta

## MODIFIED Requirements

### Requirement: Планировщик

The API SHALL по расписанию `scheduler_default` выполнять зарегистрированные фоновые команды с политикой `processOnlyLastMissedRun`; другие консольные команды в планировщик не регистрируются.

#### Scenario: Пропущенный запуск

- **GIVEN** worker был недоступен в момент cron
- **WHEN** worker поднимается
- **THEN** запускается только последний пропущенный прогон

## ADDED Requirements

### Requirement: Состав фоновых команд планировщика

The API SHALL включать в расписание `scheduler_default` команды очистки и `app:outbox:relay`; периодичность задаётся env-переменными с указанными значениями по умолчанию.

#### Scenario: Расписание очисток и доставки outbox

- **GIVEN** переменные `SCHEDULER_*_CRON` не заданы
- **WHEN** строится расписание `scheduler_default`
- **THEN** запланированы `app:files:cleanup-tmp` (`*/10 * * * *`), `app:files:cleanup-uploads` (`*/10 * * * *`), `app:auth:cleanup-refresh-tokens` (`30 3 * * *`), `app:users:cleanup-deleted` (`* * * * *`), `app:orphans:cleanup` (`0 * * * *`, env `SCHEDULER_ORPHAN_CLEANUP_CRON`) и `app:outbox:relay` раз в секунду
