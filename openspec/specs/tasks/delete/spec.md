# Tasks Delete Specification

## Purpose

Удаление задачи владельцем по `DELETE /api/tasks/{id}`: снятие связей с группами и ассетами, обнуление родителя у дочерних задач, удаление задач вместе с аккаунтом.

## Requirements

### Requirement: Удаление задачи владельцем
The API SHALL позволять владельцу `DELETE /api/tasks/{id}` с `204`, удаляя `task_users`, снимая связи с ассетами и группами, а у дочерних задач обнуляя `parentId`; ассеты и группы остаются, события `TaskDeleted` нет. Удаление пользователя удаляет его задачи тем же путём и снимает его с чужих.

#### Scenario: Успешное удаление
- **GIVEN** владелец удаляет свою задачу с подзадачей и ассетами
- **WHEN** `DELETE /api/tasks/{id}`
- **THEN** `204`; участники удалены, связи с ассетами и группами сняты, у соседей `parentId` стал `null`
- **Covers:** `tests/Integration/Task/TaskControllerTest` (delete)

#### Scenario: Удаление при удалении пользователя
- **GIVEN** пользователь удаляет аккаунт
- **WHEN** `UserDeleteUseCase` выполняется
- **THEN** его задачи удалены (с пересчётом затронутых групп), из чужих задач он снят

## Notes

- Реализация: задача лочится `FOR UPDATE` внутри транзакции; связанные группы и ассеты собираются и отвязываются под тем же локом, пересчёт групп — событие в outbox.
- Правила доступа и владения — в [access](../access/spec.md); удаление аккаунта — в [users/delete](../../users/delete/spec.md).
- Связи с ассетами и группами снимает Application до удаления задачи — в БД таких каскадов нет; правило — в `api/src/Infrastructure/AGENTS.md` → «Каскадные удаления».
- Источники: `api/src/Presentation/Controller/Task/TaskController.php`, `api/src/Application/UseCase/Task/Action/TaskDeleteUseCase.php`, `api/src/Application/UseCase/User/Action/UserDeleteUseCase.php`, `api/tests/Integration/Task/TaskControllerTest.php`.
