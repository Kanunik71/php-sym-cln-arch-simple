# Tasks Access Specification

## Purpose

Правила доступа к задаче: чтение, смена статуса и удаление в зависимости от участия в задаче и владения ею.

## Requirements

### Requirement: Доступ к задаче
The API SHALL разрешать чтение и смену статуса только для задачи текущего аккаунта: задача другого аккаунта или soft-deleted — `404 TASK_NOT_FOUND`; для задачи своего аккаунта доступ есть, если список участников пуст (открыта всем участникам аккаунта) или пользователь есть в `task_users` (с любым статусом, включая Declined/Finished), иначе `403 UNAUTHORIZED_TASK_ACCESS`. Владелец — создатель задачи, его единственное особое право — `DELETE`, даже не будучи участником.

#### Scenario: Чужая задача
- **GIVEN** задача с участниками, пользователь не среди них и не владелец
- **WHEN** `GET /api/tasks/{id}` или `PATCH /api/tasks/{id}/status`
- **THEN** `403 UNAUTHORIZED_TASK_ACCESS`
- **Covers:** `testCannotChangeStatusOfAnotherUsersTask`, `TaskQueryUseCaseTest::testThrowsWhenAccessingAnotherUsersTask`

#### Scenario: Задача другого аккаунта
- **GIVEN** задача принадлежит другому аккаунту
- **WHEN** `GET /api/tasks/{id}`, `PATCH /api/tasks/{id}/status` или `DELETE /api/tasks/{id}`
- **THEN** `404 TASK_NOT_FOUND`
- **Covers:** `tests/Integration/Task/TaskControllerTest::testCannotAccessTaskOfAnotherAccount`

#### Scenario: Удаление не-владельцем
- **GIVEN** участник задачи, не являющийся владельцем
- **WHEN** `DELETE /api/tasks/{id}`
- **THEN** `403`

#### Scenario: Открытая задача
- **GIVEN** задача без участников
- **WHEN** любой пользователь — участник аккаунта задачи читает задачу
- **THEN** `200` — доступ не ограничен составом участников, но ограничен аккаунтом

## Notes

- Состав задачи — в [tasks](../spec.md); удаление — в [delete](../delete/spec.md).
- Источники: `api/src/Application/Policy/Task/TaskAccessPolicy.php`, `api/src/Application/UseCase/Task/Query/TaskQueryUseCase.php`, `api/src/Application/UseCase/Task/Action/TaskDeleteUseCase.php`, `api/tests/Integration/Task/TaskControllerTest.php`.
