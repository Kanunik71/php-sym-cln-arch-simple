# Spec Delta

## MODIFIED Requirements

### Requirement: Создание группы

The API SHALL создавать группу через `POST /api/task-groups` (`name` обязателен, trim, непустой, ≤255; `taskIds[]` опционален) со статусом `Initial`; каждый `taskId` должен существовать (`422 TASK_NOT_FOUND` — ссылка из тела) и быть доступен пользователю (`403 UNAUTHORIZED_TASK_ACCESS`). При непустом `taskIds` запрашивается пересчёт статуса. Ошибки разбора `name`/`taskIds` (пустое или отсутствующее имя, невалидный формат id) — `400 VALIDATION_ERROR`; `name` длиннее 255 — `422 VALIDATION_ERROR`.

#### Scenario: Группа с задачами

- **GIVEN** пользователь имеет доступ к задачам
- **WHEN** `POST /api/task-groups` с `name` и непустым `taskIds`
- **THEN** `201`, `TaskGroupViewModel` (статус `Initial`), запрошен пересчёт
- **Covers:** `tests/Integration/TaskGroup/TaskGroupControllerTest::testCreateTaskGroupReturnsCreated`, `TaskGroupCreateServiceTest::testCreatesTaskGroupWithTaskIds`

#### Scenario: Несуществующая задача в составе

- **GIVEN** `taskIds` содержит несуществующую задачу
- **WHEN** создание группы
- **THEN** `422 TASK_NOT_FOUND`
- **Covers:** `tests/Application/Service/TaskGroup/Action/TaskGroupCreateServiceTest::testThrowsWhenTaskUnknown`, `tests/Integration/TaskGroup/TaskGroupControllerTest::testCreateTaskGroupWithUnknownTaskReturnsUnprocessableEntity`

#### Scenario: Задача без доступа

- **GIVEN** `taskIds` содержит задачу с участниками, к которой у пользователя нет доступа
- **WHEN** создание группы
- **THEN** `403 UNAUTHORIZED_TASK_ACCESS`
- **Covers:** `tests/Application/Service/TaskGroup/Action/TaskGroupCreateServiceTest::testThrowsWhenTaskIsNotAccessible`

#### Scenario: Пустая группа

- **GIVEN** `taskIds` пуст
- **WHEN** создание группы
- **THEN** `201`, статус `Initial`, пересчёт не запрашивается
- **Covers:** `testCreatesEmptyTaskGroupWithoutRecalculation`

#### Scenario: Создание в контексте задачи

- **GIVEN** доступ к `taskId` из пути
- **WHEN** `POST /api/tasks/{taskId}/task-groups` с `name`
- **THEN** `201`, группа привязана к задаче из пути; `taskIds` из body принимаются и проверяются на формат, но не используются — состав группы определяется задачей из пути
- **Covers:** `TaskGroupCreateServiceTest`

#### Scenario: Несуществующая задача в пути

- **GIVEN** `taskId` из пути не существует
- **WHEN** `POST /api/tasks/{taskId}/task-groups`
- **THEN** `404 TASK_NOT_FOUND` — ресурс из маршрута
- **Covers:** `tests/Integration/Task/TaskTaskGroupControllerTest::testCreateTaskGroupForUnknownTaskReturnsNotFound`
