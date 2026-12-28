# Task Groups Access Spec Delta

## ADDED Requirements

### Requirement: Доступ к группе в границах аккаунта
The API SHALL искать группу и задачу из маршрута только в текущем аккаунте: чужая или soft-deleted группа — `404 TASK_GROUP_NOT_FOUND`, чужая или soft-deleted задача — `404 TASK_NOT_FOUND`; правила владения группой и доступа к задаче применяются после проверки аккаунта.

#### Scenario: Группа другого аккаунта
- **GIVEN** группа принадлежит другому аккаунту
- **WHEN** `GET`/`DELETE`/`attach`/`removeTask` группы по id в текущем аккаунте
- **THEN** `404 TASK_GROUP_NOT_FOUND`
- **Covers:** `tests/Integration/TaskGroup/TaskGroupControllerTest::testCannotAccessTaskGroupOfAnotherAccount`

#### Scenario: Задача другого аккаунта в пути
- **GIVEN** `taskId` из маршрута принадлежит другому аккаунту
- **WHEN** `GET /api/tasks/{taskId}/task-groups/{id}`
- **THEN** `404 TASK_NOT_FOUND`
