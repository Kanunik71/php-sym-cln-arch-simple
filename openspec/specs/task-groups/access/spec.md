# Task Groups Access Specification

## Purpose

Права на изменение группы задач и правила чтения: владение для операций, доступ к задаче из пути, открытость чтения.

## Requirements

### Requirement: Права на изменение группы
The API SHALL разрешать `attach`, `removeTask` и `DELETE` группы только владельцу группы (`403 UNAUTHORIZED_TASK_GROUP_ACCESS` иначе); доступ к `taskId` из пути определяется правилами доступа к задаче; для `DELETE` дополнительно требуется, чтобы задача из пути входила в группу (`404 TASK_GROUP_NOT_FOUND`); `removeTask` не проверяет доступ к `removeTaskId`. Чтение (detail, список по задаче, summary) не проверяет владельца.

#### Scenario: Чужая группа
- **GIVEN** пользователь — не владелец группы
- **WHEN** `POST /api/tasks/{taskId}/task-groups/{id}/attach`
- **THEN** `403 UNAUTHORIZED_TASK_GROUP_ACCESS`

#### Scenario: Чтение по доступу к задаче
- **GIVEN** пользователь имеет доступ к `taskId`, входящей в группу
- **WHEN** `GET /api/tasks/{taskId}/task-groups/{id}`
- **THEN** `200` даже если он не владелец группы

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

## Notes

- Доступ к задаче — в [tasks/access](../../tasks/access/spec.md); состав группы — в [task-groups](../spec.md).
- Источники: `api/src/Application/Policy/TaskGroup/TaskGroupAccessPolicy.php`, `api/src/Application/Policy/Task/TaskAccessPolicy.php`, `api/src/Application/UseCase/TaskGroup/Action/TaskGroupDeleteUseCase.php`, `api/tests/Integration/TaskGroup/TaskGroupControllerTest.php`.
