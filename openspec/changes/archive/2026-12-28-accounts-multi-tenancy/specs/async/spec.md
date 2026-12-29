# Async Spec Delta

## MODIFIED Requirements

### Requirement: Контракт записи outbox-эффекта
The API SHALL хранить интент как `type` и `payload` (JSON-объект без имени класса); типы: `task.created`, `file.detached`, `task_group.recalculation_by_task_requested`, `task_group.recalculation_by_group_ids_requested`, `user.registered`, `user.updated`, `storage.purge`. Payload: `accountId` (uuid) в `task.created`/recalc/`user.updated`, uuid|null в `user.registered`; `file.detached` — `fileId`; `storage.purge` — `storageKey`; батчи группируют по `accountId`.

#### Scenario: Событие записано с типом контракта
- **GIVEN** use case пишет `UserUpdatedEvent` в outbox
- **WHEN** транзакция закоммичена
- **THEN** в строке `type = user.updated`, payload — JSON-объект с полями `userId`, `accountId`, без имени класса

#### Scenario: Очистка storage записана с типом контракта
- **GIVEN** удаление файла пишет интент очистки storage
- **WHEN** транзакция закоммичена
- **THEN** строка имеет `type = storage.purge`, payload — JSON-объект с полем `storageKey` (без `accountId`)

#### Scenario: Legacy-строки конвертированы миграцией
- **GIVEN** данных в БД нет, миграции схлопнуты в одну начальную
- **WHEN** применяется миграция
- **THEN** таблица `outbox_messages` создаётся сразу с `type`/`payload`, legacy-колонок нет

#### Scenario: Битый legacy payload при миграции
- **GIVEN** данных в БД нет
- **WHEN** применяется единственная начальная миграция
- **THEN** legacy-конвертации нет, миграция не падает

#### Scenario: Отвязка файла без привязки к аккаунту события
- **GIVEN** общий аватар заменён под аккаунтом B, а файл загружен в аккаунте A
- **WHEN** записан `FileDetachedEvent`
- **THEN** payload содержит только `fileId`; обработчик находит файл глобально по id и soft-delete его при отсутствии ссылок

#### Scenario: Батч-пересчёт по нескольким аккаунтам
- **GIVEN** orphan cleanup нашёл затронутые группы аккаунтов A и B
- **WHEN** пишутся запросы пересчёта
- **THEN** записано отдельное событие на каждый аккаунт с его `accountId` и id групп; группы одного аккаунта в одном событии

### Requirement: Состав фоновых команд планировщика

The API SHALL включать в расписание `scheduler_default` команды очистки и `app:outbox:relay`; периодичность задаётся env-переменными с указанными значениями по умолчанию.

#### Scenario: Расписание очисток и доставки outbox

- **GIVEN** переменные `SCHEDULER_*_CRON` не заданы
- **WHEN** строится расписание `scheduler_default`
- **THEN** запланированы `app:files:cleanup-tmp` (`*/10 * * * *`), `app:files:cleanup-uploads` (`*/10 * * * *`), `app:auth:cleanup-refresh-tokens` (`30 3 * * *`), `app:data:cleanup-deleted` (`0 * * * *`, env `SCHEDULER_DELETED_CLEANUP_CRON`), `app:orphans:cleanup` (`0 * * * *`, env `SCHEDULER_ORPHAN_CLEANUP_CRON`) и `app:outbox:relay` раз в секунду
