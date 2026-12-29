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

### Requirement: Удаление группы в границах аккаунта
The API SHALL помечать удаляемую группу soft-deleted (скрыта из API, `404 TASK_GROUP_NOT_FOUND`), сразу снимать её связи `task_group_task`, а физически удалять строку `app:data:cleanup-deleted` по retention; группа, задача или пользователь другого аккаунта не затрагиваются.

#### Scenario: Удаление группы другого аккаунта
- **GIVEN** группа принадлежит другому аккаунту
- **WHEN** `DELETE /api/tasks/{taskId}/task-groups/{id}` в текущем аккаунте
- **THEN** `404 TASK_NOT_FOUND` или `404 TASK_GROUP_NOT_FOUND`; группа не изменена
- **Covers:** `tests/Integration/Task/TaskTaskGroupControllerTest::testDeleteTaskGroupFromAnotherAccountReturnsNotFound`

#### Scenario: Удалённая группа скрыта
- **GIVEN** группа soft-deleted
- **WHEN** `GET`/`DELETE` группы по id
- **THEN** `404 TASK_GROUP_NOT_FOUND`; связь с задачами снята сразу

## Notes

- Реализация: задача лочится `FOR KEY SHARE`, группа — `FOR UPDATE` внутри транзакции перед удалением; `TaskGroupLifecycleService::delete()` явно удаляет `task_group_task` через `TaskGroupTaskLinkInterface::detachByGroupId()` (FK-каскада нет); `TaskGroupDeleteUseCase` делегирует удаление в lifecycle-сервис.
- Права на изменение группы — в [access](../access/spec.md); состав группы — в [task-groups](../spec.md).
- Источники: `api/src/Presentation/Controller/Task/TaskTaskGroupController.php`, `api/src/Application/UseCase/TaskGroup/Action/TaskGroupDeleteUseCase.php`, `api/tests/Integration/Task/TaskTaskGroupControllerTest.php`.
