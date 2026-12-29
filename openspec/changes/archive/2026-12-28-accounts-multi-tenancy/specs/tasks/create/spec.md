# Tasks Create Spec Delta

## ADDED Requirements

### Requirement: Создание задачи в границах аккаунта
The API SHALL создавать задачу в текущем аккаунте с `ownerId` = текущий пользователь; `parentId` SHALL искаться только в текущем аккаунте: задача другого аккаунта или soft-deleted считается отсутствующей (`422 TASK_NOT_FOUND` — ссылка из тела).

#### Scenario: Родитель из другого аккаунта
- **GIVEN** `parentId` указывает на задачу другого аккаунта
- **WHEN** `POST /api/tasks` в текущем аккаунте
- **THEN** `422 TASK_NOT_FOUND`; задача не создана
- **Covers:** `tests/Integration/Task/TaskControllerTest::testCreateChildTaskWithParentFromAnotherAccountReturnsUnprocessableEntity`
