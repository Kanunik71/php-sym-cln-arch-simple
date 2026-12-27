# Task Groups Delete Specification

## Purpose

Удаление группы задач владельцем: снятие связей с задачами и отсутствие пересчёта при удалении.

## Requirements

### Requirement: Удаление группы
The API SHALL удалять группу через `DELETE /api/tasks/{taskId}/task-groups/{id}` (`204`) вместе со связями с задачами; пересчёт при этом не запрашивается.

#### Scenario: Удаление группы
- **GIVEN** `taskId` входит в группу
- **WHEN** `DELETE /api/tasks/{taskId}/task-groups/{id}`
- **THEN** `204`; группа и связи удалены
- **Covers:** `TaskTaskGroupControllerTest::testDeleteTaskGroupReturnsNoContent`

#### Scenario: Задача не входит в группу
- **GIVEN** `taskId` из пути не входит в группу
- **WHEN** `DELETE /api/tasks/{taskId}/task-groups/{id}`
- **THEN** `404 TASK_GROUP_NOT_FOUND`
- **Covers:** `tests/Application/UseCase/TaskGroup/Action/TaskGroupDeleteUseCaseTest::testThrowsWhenTaskIsNotInGroup`

## Notes

- Реализация: задача лочится `FOR KEY SHARE`, группа — `FOR UPDATE` внутри транзакции перед удалением; `TaskGroupLifecycleService::delete()` явно удаляет `task_group_task` через `TaskGroupTaskLinkInterface::detachByGroupId()` (FK-каскада нет); `TaskGroupDeleteUseCase` делегирует удаление в lifecycle-сервис.
- Права на изменение группы — в [access](../access/spec.md); состав группы — в [task-groups](../spec.md).
- Источники: `api/src/Presentation/Controller/Task/TaskTaskGroupController.php`, `api/src/Application/UseCase/TaskGroup/Action/TaskGroupDeleteUseCase.php`, `api/tests/Integration/Task/TaskTaskGroupControllerTest.php`.
