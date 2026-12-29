# Tasks Delete Specification

## Purpose

Удаление задачи владельцем по `DELETE /api/tasks/{id}`: снятие связей с группами и ассетами, обнуление родителя у дочерних задач, мягкое удаление с физической чисткой по retention.

## Requirements

### Requirement: Удаление задачи владельцем
The API SHALL позволять владельцу `DELETE /api/tasks/{id}` с `204`, помечая задачу soft-deleted и сразу удаляя `task_users`, снимая связи с ассетами и группами, обнуляя `parentId` дочерних задач; ассеты и группы остаются, события `TaskDeleted` нет. При удалении пользователя его задачи SHALL NOT удаляться: они остаются в общем аккаунте с его `ownerId`, а он снимается с `task_users`.

#### Scenario: Успешное удаление
- **GIVEN** владелец удаляет свою задачу с подзадачей и ассетами
- **WHEN** `DELETE /api/tasks/{id}`
- **THEN** `204`; задача soft-deleted и скрыта; участники удалены, связи с ассетами и группами сняты, у соседей `parentId` стал `null`
- **Covers:** `tests/Integration/Task/TaskControllerTest` (delete)

#### Scenario: Удаление при удалении пользователя
- **GIVEN** пользователь удаляет профиль, у него есть задачи в общем аккаунте
- **WHEN** `UserDeleteUseCase` выполняется
- **THEN** его задачи сохранены с прежним `ownerId`, из `task_users` этих задач он снят
- **Covers:** `tests/Application/UseCase/User/Action/UserDeleteUseCaseTest::testKeepsSharedAccountDataWithDeletedOwner`

#### Scenario: Задача другого аккаунта
- **GIVEN** задача принадлежит другому аккаунту
- **WHEN** `DELETE /api/tasks/{id}`
- **THEN** `404 TASK_NOT_FOUND`

## Notes

- Реализация: задача ищется и лочится `FOR UPDATE` по `(id, accountId)` внутри транзакции; связанные группы и ассеты собираются и отвязываются под тем же локом, пересчёт групп — событие в outbox; `TaskRepositoryInterface::clearChildrenParentId()` обнуляет `parent_id` детей, `TaskLifecycleService::delete()` явно удаляет `task_users` через `TaskRepositoryInterface::deleteUsersByTaskId()` (FK и ORM-каскадов нет). Задача помечается soft-deleted и скрыта запросами; физическая чистка — `app:data:cleanup-deleted` по retention (включая дерево удалённого аккаунта).
- Правила доступа и владения — в [access](../access/spec.md); удаление аккаунта — в [accounts/delete](../../accounts/delete/spec.md) и [data-retention](../../data-retention/spec.md).
- Явные удаления связей — в `api/src/Infrastructure/AGENTS.md` → «Целостность ссылок без FK»; временных сирот при гонках чинит `app:orphans:cleanup`.
- Источники: `api/src/Presentation/Controller/Task/TaskController.php`, `api/src/Application/UseCase/Task/Action/TaskDeleteUseCase.php`, `api/src/Application/UseCase/User/Action/UserDeleteUseCase.php`, `api/tests/Integration/Task/TaskControllerTest.php`.
