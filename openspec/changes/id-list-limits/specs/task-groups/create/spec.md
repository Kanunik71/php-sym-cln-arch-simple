# Spec Delta

## ADDED Requirements

### Requirement: Лимит списка задач при создании группы
The API SHALL принимать при создании группы задач (`POST /api/task-groups` и `POST /api/tasks/{taskId}/task-groups`) не более 500 уникальных значений в `taskIds[]`. Превышение SHALL отклоняться с `422 VALIDATION_ERROR`, группа не создаётся. Повторяющиеся значения SHALL нормализоваться до проверки лимита. Ограничение действует и при создании в контексте задачи, даже если `taskIds[]` из тела не используется для состава.

#### Scenario: Превышение лимита задач
- **GIVEN** в `taskIds` более 500 уникальных значений
- **WHEN** `POST /api/task-groups` или `POST /api/tasks/{taskId}/task-groups`
- **THEN** `422 VALIDATION_ERROR`, группа не создана
- **Covers:** `tests/Integration/TaskGroup/TaskGroupControllerTest::testCreateTaskGroupWithTooManyTaskIdsReturnsUnprocessableEntity`, `tests/Integration/Task/TaskTaskGroupControllerTest::testCreateTaskGroupWithTooManyTaskIdsReturnsUnprocessableEntity`

#### Scenario: Дубликаты не увеличивают размер списка
- **GIVEN** пользователь имеет доступ к задаче
- **WHEN** `POST /api/task-groups` с `taskIds` из 501 элемента, где одна и та же задача повторяется 501 раз
- **THEN** `201`, дубликаты нормализованы, задача привязана к группе
- **Covers:** `tests/Integration/TaskGroup/TaskGroupControllerTest::testCreateTaskGroupWithDuplicateTaskIdsWithinLimitReturnsCreated`, `tests/Application/Model/TaskGroup/TaskGroupCreateModelTest::testDeduplicatesBeforeLimitCheck`
