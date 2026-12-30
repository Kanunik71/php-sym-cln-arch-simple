# Spec Delta

## ADDED Requirements

### Requirement: Карточка владельца в просмотре ассетов
The API SHALL включать поле `owner` с карточкой владельца в ответы `GET /api/assets`, `GET /api/assets/{id}`, `GET /api/tasks/{taskId}/assets`, `POST /api/assets`, `PUT /api/assets/{id}` и `POST /api/tasks/{taskId}/assets`, не возвращая в JSON поле `ownerId`. Список ассетов задачи показывает карточку каждого владельца, включая tombstone удалённого профиля.

#### Scenario: Владелец в детали и списке своих ассетов
- **GIVEN** у пользователя есть ассет
- **WHEN** `GET /api/assets` или `GET /api/assets/{id}`
- **THEN** `200`; каждый ассет содержит `owner` с данными текущего пользователя, поля `ownerId` нет
- **Covers:** `tests/Integration/Asset/AssetControllerTest::testListAssetsReturnsOk`, `tests/Integration/Asset/AssetControllerTest::testGetAssetReturnsOk`

#### Scenario: Владельцы в списке ассетов задачи
- **GIVEN** к задаче привязаны ассеты разных владельцев, один из владельцев удалён
- **WHEN** `GET /api/tasks/{taskId}/assets`
- **THEN** `200`; у каждого ассета свой `owner`, у удалённого владельца `owner.deleted = true`, `owner.displayName = "Deleted"`, `owner.email = null`, `owner.avatar = null`
- **Covers:** `tests/Integration/Task/TaskAssetControllerTest::testListAssetsReturnsOk`, `tests/Integration/Task/TaskAssetControllerTest::testTaskAssetsShowDeletedOwnerTombstone`
