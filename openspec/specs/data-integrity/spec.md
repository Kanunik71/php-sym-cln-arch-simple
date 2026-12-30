# Data Integrity Specification

## Purpose

Целостность ссылок между таблицами без внешних ключей: явное программное удаление и обнуление связей, допустимые временные сироты в гонках, идемпотентность повторных операций и фоновая очистка сирот.

## Requirements

### Requirement: Программное удаление ссылок

The API SHALL поддерживать целостность ссылок явными операциями Application в транзакции без FK/каскадов БД. Удаление задачи помечает её soft-deleted и сразу обнуляет `parentId` детей, удаляет `task_users` и связи; удаление группы/ассета помечает их soft-deleted и сразу удаляет link-строки; удаление пользователя снимает аватар (detach-событие → soft delete файла), участия, настройки, токены и upload-сессии; физическая чистка soft-deleted выполняется `app:data:cleanup-deleted`.

#### Scenario: Удаление задачи чистит явные связи

- **GIVEN** задача с подзадачей, участником, связью с группой и ассетом
- **WHEN** владелец выполняет `DELETE /api/tasks/{id}`
- **THEN** `204`; задача soft-deleted; `task_users`, `task_group_task` и `asset_task` этой задачи удалены; у подзадачи `parentId = null`; для затронутой группы записан пересчёт

#### Scenario: Удаление группы и ассета чистит связи

- **GIVEN** группа и ассет, связанные с задачами, и изображения ассета
- **WHEN** владелец выполняет `DELETE /api/tasks/{taskId}/task-groups/{id}` и `DELETE /api/assets/{id}`
- **THEN** `204`; группы и ассеты soft-deleted; строки `task_group_task`, `asset_task` и `asset_file` удалены, файлы отвязаны событием для удаления неиспользуемых файлов

#### Scenario: Синхронизация owned-коллекций удаляет снятые строки

- **GIVEN** участник задачи снят при обновлении задачи, а у ассета заменён набор изображений
- **WHEN** выполняются обновление задачи и обновление ассета
- **THEN** снятые строки `task_users` и `asset_file` удалены явно, остальные сохранены, дубликатов нет

#### Scenario: Удаление пользователя с аватаром и upload-сессией не оставляет ссылок

- **GIVEN** пользователь с файлом-аватаром и upload-сессиями
- **WHEN** `DELETE /api/users/{id}`, затем доставка outbox и после retention `app:data:cleanup-deleted`
- **THEN** не-`Completed` upload-сессии удалены сразу при удалении (с `storage.purge`), `Completed` — остаются кандидатами до TTL/retention; аватар отвязан событием `FileDetachedEvent`, файл soft-deleted после обработки события (при отсутствии других ссылок); после retention строка `users` и файл аватара (если на него не осталось ссылок) удалены физически, для файла записан `storage.purge`; ссылок на отсутствующие строки не осталось

### Requirement: Идемпотентность удаления и отвязки

The API SHALL обеспечивать идемпотентность операций по состоянию: повторный вызов с теми же входами после успешного завершения не меняет строки БД и вычисляемое состояние и не создаёт новых доменных эффектов или outbox-интентов. HTTP-статус повторного вызова определяется доменной спекой.

#### Scenario: Повторная отвязка связи

- **GIVEN** связь задачи с группой или ассетом уже отсутствует
- **WHEN** выполняется повторная отвязка
- **THEN** состояние БД не меняется, дубликат строки не появляется, новый пересчёт не запрашивается

#### Scenario: Повторная синхронизация набора связей

- **GIVEN** набор изображений ассета или участников задачи уже совпадает с переданным
- **WHEN** повторно выполняется синхронизация того же набора
- **THEN** ни одна строка `asset_file`/`task_users` не вставлена и не удалена, событие пересчёта не добавлено

#### Scenario: Повторное удаление агрегата

- **GIVEN** задача, группа, ассет или файл уже удалены
- **WHEN** повторно вызывается `DELETE` или доменное удаление
- **THEN** состояние БД и outbox не меняются; HTTP-ответ соответствует доменной спеке (`404 TASK_NOT_FOUND` и т.п.)

#### Scenario: Повторная фоновая очистка

- **GIVEN** `app:orphans:cleanup` уже исправил сирот, а `app:data:cleanup-deleted` уже очистил истёкшие удалённые строки
- **WHEN** команды запускаются повторно
- **THEN** `repaired = 0`, `purged = 0`, состояние БД и outbox не меняются

#### Scenario: Повторная доставка события outbox

- **GIVEN** событие `file.detached`, `storage.purge` или запрос пересчёта группы уже обработано
- **WHEN** обработчик получает то же событие повторно
- **THEN** отсутствующая строка или объект storage считаются no-op, конечное состояние не меняется

### Requirement: Допустимые временные сироты

The API SHALL допускать временное существование сиротской ссылки до ближайшего запуска `app:orphans:cleanup`, если она возникла из гонки создания ссылки с удалением родителя или файла (в том числе с TTL-очисткой upload-кандидата): создание ссылки при этом считается успешным. Чтение агрегата с такой ссылкой SHALL не давать `500`. Очистка SHALL удалить или обнулить такую ссылку и записать в outbox пересчёт, `file.detached` или `storage.purge` по затронутым сущностям.

#### Scenario: Ссылка создана после удаления родителя

- **GIVEN** `asset_file` или `asset_task` вставлена после удаления ассета и не была отвязана явно
- **WHEN** выполняется `app:orphans:cleanup`
- **THEN** сиротские link-строки удалены; по удалённым `asset_file` записан `file.detached` для их `file_id` (для отсутствующего файла обработчик — no-op), а для существующего файла после обработки события файл удаляется с `storage.purge`, если на него не осталось ссылок

#### Scenario: Чтение агрегата с сиротской ссылкой на файл

- **GIVEN** у ассета `asset_file` или у пользователя `avatar_file_id` ссылается на отсутствующий/удалённый файл
- **WHEN** клиент читает ассет или профиль, а затем запрашивает скачивание по полученному URL
- **THEN** чтение возвращает `200` с элементом, содержащим `id` и URL; скачивание возвращает `404 FILE_NOT_FOUND`; `500` нет

### Requirement: Фоновая очистка сирот

The API SHALL по расписанию запускать `app:orphans:cleanup`, который батчами исправляет ссылки на отсутствующие строки: удаляет строки связей, обнуляет `tasks.parent_id`/`users.avatar_file_id`, удаляет upload-сессии, настройки уведомлений и `account_users` без пользователя/аккаунта и пишет в outbox пересчёт групп, `file.detached` и `storage.purge`. Сущности с `ownerId` удалённого пользователя сиротами SHALL NOT считаться; пересчёты по группам разных аккаунтов группируются по `accountId`.

#### Scenario: Удаление сиротских связей с побочными эффектами

- **GIVEN** `task_group_task` ссылается на отсутствующую задачу при существующей группе, `asset_file` — на отсутствующий ассет при существующем файле, `asset_task` — на отсутствующую задачу, `task_users` — на отсутствующую задачу или пользователя
- **WHEN** выполняется `app:orphans:cleanup`
- **THEN** строки связей удалены; для существующей группы записан пересчёт (сгруппированный по аккаунту), для файла — `file.detached`; осиротевший файл удаляется по retention

#### Scenario: Очистка агрегатов удалённого пользователя

- **GIVEN** задачи, ассеты, файлы, группы имеют `ownerId` отсутствующего пользователя; не-`Completed` upload-сессии, настройки уведомлений и `account_users` ссылаются на отсутствующего пользователя или аккаунт
- **WHEN** выполняется `app:orphans:cleanup`
- **THEN** бизнес-сущности с `ownerId` отсутствующего пользователя сохранены; удалены только не-`Completed` upload-сессии, настройки и `account_users` без пользователя/аккаунта; `Completed` upload-сессии остаются кандидатами до TTL; `task_users` с отсутствующим пользователем сняты

#### Scenario: Обнуление ссылок на отсутствующие строки

- **GIVEN** `tasks.parent_id` и `users.avatar_file_id` указывают на отсутствующие строки
- **WHEN** выполняется `app:orphans:cleanup`
- **THEN** оба поля стали `null`

#### Scenario: Сирот нет

- **GIVEN** в БД нет ссылок на отсутствующие строки
- **WHEN** выполняется `app:orphans:cleanup`
- **THEN** состояние БД не меняется, команда выводит `Repaired 0 orphan reference(s).`, `INFO`-сводка в канал `command` не пишется

## Notes

- Порядок блокировок и мутаций строк (в т.ч. при удалении связей) — требование «Единый порядок типов строк» и «Корень раньше подсущностей» в `openspec/specs/transactions/spec.md`.
- Реализация: явные удаления связей выполняют lifecycle/use case'ы и link-адаптеры (`TaskLifecycleService`, `TaskGroupLifecycleService`, `AssetLifecycleService`, `UserDeleteUseCase`, `AccountLifecycleService`, `AssetImageLinkInterface`, `AssetTaskLinkInterface`, `TaskGroupTaskLinkInterface`, `UserAvatarLinkInterface`); внешних ключей и каскадов нет (`NoForeignKeySchemaSubscriber`).
- Реализация: `app:data:cleanup-deleted` — `DeletedCleanupUseCase` + `DoctrineRetentionRepository` (keyset-батчи по soft-deleted строкам, короткая транзакция на батч, jitter, `StoragePurgeService`); удалённый аккаунт чистится с деревом сущностей и связей; файлы, оставшиеся без ссылок (включая завершённые upload-кандидаты), удаляются с `storage.purge`, а файлы-аватары, на которые ссылаются пользователи, сохраняются; удалённый пользователь — строка `users`, технические строки и его upload-кандидаты, бизнес-сущности в общих аккаунтах сохраняются.
- Реализация: `app:orphans:cleanup` — `OrphanCleanupUseCase` + `DoctrineOrphanCleanupRepository` (read-only поиск отсутствующих пользователей/аккаунтов) и доменные `*CleanupOrphansUseCase`; технические сироты (`task_users`, не-`Completed` upload-сессии, prefs, `account_users`) чистятся без удаления бизнес-сущностей с отсутствующим `ownerId`; `Completed` upload-сессии без владельца/аккаунта не считаются сиротами и чистятся TTL-очисткой; пересчёты группируются по `accountId`.
- Источники: `api/src/Application/Service/**/Lifecycle/**`, `api/src/Application/UseCase/{Asset,Task,TaskGroup,User}/Action/*CleanupOrphansUseCase.php`, `api/src/Application/UseCase/Integrity/Action/OrphanCleanupUseCase.php`, `api/src/Application/UseCase/Retention/Action/DeletedCleanupUseCase.php`, `api/src/Infrastructure/Persistence/Doctrine/Repository/{DoctrineRetentionRepository,DoctrineOrphanCleanupRepository}.php`, `api/migrations/Version20261227090000.php`.
