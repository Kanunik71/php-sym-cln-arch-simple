# Tasks Delete Spec Delta

## MODIFIED Requirements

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
