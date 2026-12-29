# Task Groups Delete Spec Delta

## ADDED Requirements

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
