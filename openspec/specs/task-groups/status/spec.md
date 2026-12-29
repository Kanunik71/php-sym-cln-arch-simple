# Task Groups Status Specification

## Purpose

Вычисление статуса группы по составу задач и асинхронный пересчёт, защищённый локом от параллельного запуска.

## Requirements

### Requirement: Вычисление статуса группы
The API SHALL вычислять статус группы: 0 задач → `Initial`; есть задача в `Initial` или `Active` → `InProgress`; иначе → `Completed`. Пересчёт выполняется асинхронно (`TaskGroupRecalculationByTaskRequestedEvent` → `RecalculateTaskGroupsByTaskMessageHandler` для групп задачи, `TaskGroupRecalculationByGroupIdsRequestedEvent` → `RecalculateTaskGroupsByGroupIdsMessageHandler` для указанных групп), батчами по 1000, и статус сохраняется, только если изменился.

#### Scenario: Пересчёт по составу
- **GIVEN** группа с задачами в терминальных статусах
- **WHEN** обработано событие пересчёта
- **THEN** статус группы — `Completed`, сохранён одним `save`
- **Covers:** `TaskGroupRecalculationUseCaseTest::testRecalculateByTaskIdPersistsCompletedStatus`, `testRecalculateSkipsSaveWhenStatusUnchanged`

#### Scenario: Один пересчёт по задаче
- **GIVEN** обработчик уже пересчитывает группы задачи
- **WHEN** приходит повторное событие пересчёта по той же задаче
- **THEN** повторный пересчёт пропущен — лок `task_group_recalc.task.{taskId}` уже взят
- **Covers:** `RecalculateTaskGroupsByTaskMessageHandlerTest::testSkipsRecalculationWhileChannelIsLocked`

#### Scenario: Один пересчёт по набору групп
- **GIVEN** обработчик уже пересчитывает указанные группы
- **WHEN** приходит повторное событие пересчёта по тому же набору групп
- **THEN** повторный пересчёт пропущен — лок `task_group_recalc.groups.{sha256(sorted ids)}` уже взят
- **Covers:** `RecalculateTaskGroupsByGroupIdsMessageHandlerTest::testSkipsRecalculationWhileChannelIsLocked`

#### Scenario: Лок освобождается после пересчёта
- **GIVEN** пересчёт канала завершился
- **WHEN** приходит новое событие пересчёта по тому же каналу
- **THEN** пересчёт выполняется: лок снят, ресурс снова свободен
- **Covers:** `RecalculateTaskGroupsByTaskMessageHandlerTest::testReleasesLockAfterRecalculation`, `RecalculateTaskGroupsByGroupIdsMessageHandlerTest::testReleasesLockAfterRecalculation`

#### Scenario: Триггеры пересчёта
- **GIVEN** группа существует
- **WHEN** создаётся группа с задачами, привязывается новая задача, отвязывается существующая, меняется статус задачи или задача удаляется
- **THEN** пересчёт запрашивается; при создании пустой группы, удалении группы и создании задачи — не запрашивается

### Requirement: Пересчёт в границах аккаунта
The API SHALL выполнять пересчёт статуса группы и инвалидацию кэша сводки в границах аккаунта из события/контекста; статус группы вычисляется по задачам её аккаунта, кэш сводки — ключ `task_group.summaries.{accountId}`; события пересчёта содержат `accountId`.

#### Scenario: Пересчёт после изменения состава
- **GIVEN** группа задач аккаунта A
- **WHEN** изменён состав/статус задачи или группы в аккаунте A
- **THEN** пересчёт и инвалидация кэша выполняются для аккаунта A; кэши других аккаунтов не затронуты

## Notes

- Состав группы — в [task-groups](../spec.md); ключи мьютекса пересчёта — в [task-groups](../spec.md) → Notes.
- Пересчёт состава и изменения состава групп (`TaskGroupCreateUseCase`, `TaskGroupDeleteUseCase`, `TaskGroupAttachTaskUseCase`, `TaskGroupRemoveTaskUseCase`) сбрасывают кеш сводки аккаунта (см. [summary](../summary/spec.md)): счётчики статусов в сводке выведены из задач, поэтому после изменений сводка считается заново; кеши других аккаунтов не затрагиваются.
- Источники: `api/src/Application/UseCase/TaskGroup/Action/TaskGroupRecalculationUseCase.php`, `api/src/Application/Cache/TaskGroup/TaskGroupSummaryCache.php`, `api/src/Application/Event/TaskGroup/TaskGroupRecalculationByTaskRequestedEvent.php`, `api/src/Application/Event/TaskGroup/TaskGroupRecalculationByGroupIdsRequestedEvent.php`, `api/src/Application/Port/Messaging/MessageBusInterface.php`, `api/src/Application/Port/TaskGroup/TaskGroupMutexInterface.php`, `api/src/Infrastructure/Mutex/TaskGroupMutex.php`, `api/src/Infrastructure/Messaging/MessengerMessageBus.php`, `api/src/Infrastructure/Messaging/TaskGroup/Handler/**`, `api/tests/Application/UseCase/TaskGroup/Action/TaskGroupRecalculationUseCaseTest.php`, `api/tests/Infrastructure/Messaging/TaskGroup/Handler/**`, `api/tests/Infrastructure/Mutex/TaskGroupMutexTest.php`.
