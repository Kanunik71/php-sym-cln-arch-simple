# Task Groups Bind Spec Delta

## ADDED Requirements

### Requirement: Привязка в границах аккаунта
The API SHALL выполнять `attach`/`removeTask` только для задачи и группы текущего аккаунта: чужая или soft-deleted группа/задача — `404 TASK_GROUP_NOT_FOUND`/`404 TASK_NOT_FOUND`; `removeTask` по-прежнему не проверяет доступ к `removeTaskId`, но операция ограничена группой текущего аккаунта и её связями.

#### Scenario: Привязка чужой задачи
- **GIVEN** `taskId` из пути принадлежит другому аккаунту
- **WHEN** `POST /api/tasks/{taskId}/task-groups/{id}/attach`
- **THEN** `404 TASK_NOT_FOUND`; связь не создана
- **Covers:** `tests/Integration/Task/TaskTaskGroupControllerTest::testAttachTaskFromAnotherAccountReturnsNotFound`
