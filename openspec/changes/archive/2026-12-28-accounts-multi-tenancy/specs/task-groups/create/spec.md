# Task Groups Create Spec Delta

## MODIFIED Requirements

### Requirement: Создание группы
The API SHALL создавать группу в текущем аккаунте через `POST /api/task-groups` (`name` обязателен, trim, непустой, ≤255; `taskIds[]` опционален) со статусом `Initial`; каждый `taskId` ищется в текущем аккаунте: отсутствует, удалён или из другого аккаунта — `422 TASK_NOT_FOUND`, недоступен пользователю — `422 UNAUTHORIZED_TASK_ACCESS`. При непустом `taskIds` запрашивается пересчёт. Ошибки разбора `name`/`taskIds` — `400 VALIDATION_ERROR`; `name` длиннее 255 — `422 VALIDATION_ERROR`.

#### Scenario: Группа с задачами
- **GIVEN** пользователь имеет доступ к задачам текущего аккаунта
- **WHEN** `POST /api/task-groups` с `name` и непустым `taskIds`
- **THEN** `201`, `TaskGroupViewModel` (статус `Initial`), запрошен пересчёт
- **Covers:** `tests/Integration/TaskGroup/TaskGroupControllerTest::testCreateTaskGroupReturnsCreated`, `TaskGroupCreateUseCaseTest::testCreatesTaskGroupWithTaskIds`

#### Scenario: Несуществующая задача в составе
- **GIVEN** `taskIds` содержит несуществующую задачу
- **WHEN** создание группы
- **THEN** `422 TASK_NOT_FOUND`
- **Covers:** `tests/Application/UseCase/TaskGroup/Action/TaskGroupCreateUseCaseTest::testThrowsWhenTaskUnknown`, `tests/Integration/TaskGroup/TaskGroupControllerTest::testCreateTaskGroupWithUnknownTaskReturnsUnprocessableEntity`

#### Scenario: Задача другого аккаунта
- **GIVEN** `taskIds` содержит существующую задачу другого аккаунта (или soft-deleted)
- **WHEN** создание группы в текущем аккаунте
- **THEN** `422 TASK_NOT_FOUND` — для текущего аккаунта задача не существует
- **Covers:** `tests/Integration/TaskGroup/TaskGroupControllerTest::testCreateTaskGroupWithTaskFromAnotherAccountReturnsUnprocessableEntity`

#### Scenario: Задача без доступа
- **GIVEN** `taskIds` содержит задачу текущего аккаунта с участниками, к которой у пользователя нет доступа
- **WHEN** создание группы
- **THEN** `422 UNAUTHORIZED_TASK_ACCESS`
- **Covers:** `tests/Application/UseCase/TaskGroup/Action/TaskGroupCreateUseCaseTest::testThrowsWhenTaskIsNotAccessible`, `tests/Integration/TaskGroup/TaskGroupControllerTest::testCreateTaskGroupWithForeignTaskReturnsUnprocessableEntity`

#### Scenario: Пустая группа
- **GIVEN** `taskIds` пуст
- **WHEN** создание группы
- **THEN** `201`, статус `Initial`, пересчёт не запрашивается
- **Covers:** `testCreatesEmptyTaskGroupWithoutRecalculation`

#### Scenario: Создание в контексте задачи
- **GIVEN** доступ к `taskId` из пути в текущем аккаунте
- **WHEN** `POST /api/tasks/{taskId}/task-groups` с `name`
- **THEN** `201`, группа привязана к задаче из пути; `taskIds` из body принимаются и проверяются на формат, но не используются
- **Covers:** `TaskGroupCreateUseCaseTest`

#### Scenario: Несуществующая задача в пути
- **GIVEN** `taskId` из пути не существует, удалён или принадлежит другому аккаунту
- **WHEN** `POST /api/tasks/{taskId}/task-groups`
- **THEN** `404 TASK_NOT_FOUND` — ресурс из маршрута
- **Covers:** `tests/Integration/Task/TaskTaskGroupControllerTest::testCreateTaskGroupForUnknownTaskReturnsNotFound`
