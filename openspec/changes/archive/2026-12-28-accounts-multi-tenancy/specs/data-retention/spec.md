# Data Retention Specification

## Purpose

Мягкое удаление агрегатов с окном хранения и отложенной физической чисткой: скрытие удалённого из API сразу, сохранение строк и объектов storage 30 дней (конфигурируемо), затем фоновая очистка.

## ADDED Requirements

### Requirement: Немедленное скрытие soft-deleted агрегатов
The API SHALL при удалении `accounts`, `users`, `tasks`, `task_groups`, `assets`, `files` помечать строку `deleted_at` (кроме удаления аккаунта, скрывающего всё деревом) и сразу скрывать её из всех чтений, списков, поиска, сводок и проверок существования; повторный `GET`/`DELETE` по id даёт `404` с доменным `codeId`; скачивание soft-deleted файла — `404 FILE_NOT_FOUND`. Связи и доменные эффекты удаления выполняются сразу, как прежде.

#### Scenario: Удалённая задача скрыта
- **GIVEN** задача удалена через `DELETE /api/tasks/{id}`
- **WHEN** клиент читает её, ищет в списке или повторно удаляет
- **THEN** `404 TASK_NOT_FOUND` (или отсутствие в списке); связи и пересчёт выполнены сразу

#### Scenario: Удалённый файл недоступен
- **GIVEN** файл soft-deleted (отвязан и не имеет ссылок)
- **WHEN** клиент скачивает его по ранее подписанному URL
- **THEN** `404 FILE_NOT_FOUND`; объект в storage ещё не удалён

#### Scenario: Лаг удалённого аккаунта
- **GIVEN** аккаунт soft-deleted, его account-scoped файлы ещё не прошли retention
- **WHEN** клиент скачивает файл по ранее выданному подписанному URL
- **THEN** до физической чистки файл доступен; после `app:data:cleanup-deleted` — `404 FILE_NOT_FOUND`

### Requirement: Окно хранения и фоновая физическая чистка
The API SHALL хранить soft-deleted строки и объекты storage `DELETED_RETENTION_DAYS` дней (по умолчанию 30), затем физически удалять их `app:data:cleanup-deleted` (планировщик, keyset-батчи, jitter); `storage.purge` — при физической чистке; аккаунт чистится с account-scoped деревом (глобальные файлы не трогаются), пользователь — строка `users`; команда идемпотентна, выводит `Purged N record(s).` и `INFO`-сводку `purged` только при работе.

#### Scenario: Чистка после окна хранения
- **GIVEN** soft-deleted файл старше окна хранения
- **WHEN** выполняется `app:data:cleanup-deleted`
- **THEN** строка `files` удалена физически; записан `storage.purge`; `Purged 1 record(s).`

#### Scenario: Свежие удалённые строки не трогаются
- **GIVEN** soft-deleted задача младше окна хранения
- **WHEN** выполняется `app:data:cleanup-deleted`
- **THEN** строка остаётся; `purged = 0`

#### Scenario: Повторный запуск
- **GIVEN** `app:data:cleanup-deleted` уже удалил истёкшие строки
- **WHEN** команда запускается повторно
- **THEN** `Purged 0 record(s).`, состояние БД и outbox не меняются

#### Scenario: Глобальный аватар не удаляется с аккаунтом
- **GIVEN** файл-аватар с `account_id = NULL`, пользователь состоял в удалённом аккаунте
- **WHEN** истёк retention аккаунта и выполняется `app:data:cleanup-deleted`
- **THEN** файл-аватар и профиль пользователя не затронуты

### Requirement: Технические таблицы удаляются сразу
The API SHALL удалять без окна хранения `refresh_tokens`, `account_users`, `user_notification_preferences`, `file_uploads` (с `storage.purge` не-`Completed`), `outbox_messages`, просроченные `Temporary`-файлы и upload-сессии; join-таблицы/`task_users` — сразу при удалении задачи/ассета/группы/пользователя/участника, а у soft-deleted аккаунта — до retention-чистки; отзыв доступа и сессий действует немедленно.

#### Scenario: Отзыв доступа сразу
- **GIVEN** пользователя удалили из аккаунта или удалили аккаунт
- **WHEN** выполняется запрос с прежним токеном
- **THEN** `401 INVALID_CREDENTIALS`; участия, настройки и refresh-токены удалены hard delete в той же транзакции

#### Scenario: Upload-сессии удаляются сразу
- **GIVEN** аккаунт/участник/пользователь удаляется и имеет активные upload-сессии
- **WHEN** транзакция удаления закоммичена
- **THEN** строки `file_uploads` удалены сразу; для не-`Completed` сессий записан `storage.purge`; retention их не ждёт

#### Scenario: Временные файлы чистятся сразу
- **GIVEN** активный `Temporary`-файл старше 24 часов и soft-deleted `Temporary`-файл
- **WHEN** выполняется `app:files:cleanup-tmp`
- **THEN** активный файл удалён из БД и storage сразу; soft-deleted файл не тронут и ждёт retention

#### Scenario: Join-строки и outbox
- **GIVEN** удаление задачи/ассета/группы
- **WHEN** транзакция удаления закоммичена
- **THEN** строки `task_users`/`asset_task`/`asset_file`/`task_group_task` удалены сразу; outbox-интенты доставлены и чистятся по своему retention

### Requirement: Удалённый владелец не сирота
The API SHALL сохранять бизнес-сущности общего аккаунта с `ownerId` удалённого пользователя (или удалённого из аккаунта участника), оставлять их читаемыми и сохранять `ownerId` в ответах; `app:orphans:cleanup` SHALL NOT удалять их по отсутствующему пользователю; удаляются только `task_users` и технические строки. Строка `users` физически удаляется `app:data:cleanup-deleted`; email занят до этого момента.

#### Scenario: Данные удалённого участника остаются
- **GIVEN** участник удалён из аккаунта (или удалил профиль), у него были задачи и ассеты в этом аккаунте
- **WHEN** выполняется `app:orphans:cleanup` и пользователь физически очищен
- **THEN** задачи и ассеты остаются в аккаунте с прежним `ownerId`; `task_users` с удалённым пользователем сняты; сущности не удалены

#### Scenario: Email занят до физической чистки
- **GIVEN** пользователь soft-deleted, но не прошёл retention
- **WHEN** регистрация с его email
- **THEN** `409 USER_ALREADY_EXISTS`

#### Scenario: Пользователь физически очищен после retention
- **GIVEN** soft-deleted пользователь старше окна хранения
- **WHEN** выполняется `app:data:cleanup-deleted`
- **THEN** строка `users`, деревья его аккаунтов и soft-deleted файл аватара удалены физически; для аватара записан `storage.purge`; email снова доступен для регистрации
