# Tasks Recalculation Specification

## Purpose

Пересчёт связанных групп задач при изменениях в задачах: публикация события пересчёта при смене статуса, удалении и создании задачи.

## Requirements

### Requirement: Пересчёт групп при изменениях
The API SHALL при смене статуса задачи публиковать `TaskGroupRecalculationByTaskRequestedEvent` (`taskId`), при удалении — `TaskGroupRecalculationByGroupIdsRequestedEvent` с id затронутых групп (см. [task-groups](../../task-groups/spec.md)); при создании задачи событие публикуется, но обработчик только логирует. Список задач не кэшируется.

#### Scenario: Пересчёт после смены статуса
- **GIVEN** задача входит в группы
- **WHEN** сменён статус задачи
- **THEN** группы пересчитаны асинхронно через `RecalculateTaskGroupsByTaskMessageHandler`

#### Scenario: Пересчёт после удаления
- **GIVEN** задача входит в группы
- **WHEN** задача удалена
- **THEN** событие публикуется со списком затронутых `taskGroupIds`

### Requirement: События пересчёта привязаны к аккаунту
The API SHALL включать `accountId` в `TaskGroupRecalculationByTaskRequestedEvent` и `TaskGroupRecalculationByGroupIdsRequestedEvent`; обработчики передают `accountId` из события в пересчёт, а сводка/кэш пересчитываются в границах аккаунта.

#### Scenario: Пересчёт после смены статуса
- **GIVEN** задача в группе аккаунта A меняет статус
- **WHEN** событие записано в outbox
- **THEN** payload содержит `accountId = A` и `taskId`; обработчик пересчитывает группы задачи в аккаунте A

#### Scenario: Пересчёт после удаления задачи
- **GIVEN** задача в группе аккаунта A удалена
- **WHEN** событие записано в outbox
- **THEN** payload содержит `accountId = A` и `taskGroupIds`; кэш сводки аккаунта A инвалидируется

## Notes

- Правила вычисления статуса группы и мьютекс пересчёта — в [task-groups](../../task-groups/spec.md).
- Реализация: список задач не кэшируется. События пересчёта несут `accountId`; обработчики передают его в `TaskGroupRecalculationUseCase`, пересчёт и инвалидация кэша сводки идут в границах аккаунта.
- Источники: `api/src/Application/UseCase/Task/Action/TaskChangeStatusUseCase.php`, `api/src/Application/UseCase/Task/Action/TaskDeleteUseCase.php`, `api/src/Application/Event/TaskGroup/TaskGroupRecalculationByTaskRequestedEvent.php`, `api/src/Application/Event/TaskGroup/TaskGroupRecalculationByGroupIdsRequestedEvent.php`, `api/src/Infrastructure/Messaging/TaskGroup/Handler/**`.
