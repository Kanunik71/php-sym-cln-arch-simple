# Tasks Recalculation Spec Delta

## ADDED Requirements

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
