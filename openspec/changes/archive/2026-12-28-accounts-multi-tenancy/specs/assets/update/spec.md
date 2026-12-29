# Assets Update Spec Delta

## MODIFIED Requirements

### Requirement: Обновление и удаление
The API SHALL разрешать `PUT /api/assets/{id}` (`name`, `price`, `imageFileIds` заменяются целиком; `type`, задачи, владелец неизменны — `200`, `AssetViewModel`) и `DELETE /api/assets/{id}` (`204`) только владельцу ассета текущего аккаунта; удаление помечает ассет soft-deleted, отвязывает изображения и задачи, а отвязанные файлы без ссылок становятся soft-deleted; физическое удаление и `storage.purge` — `app:data:cleanup-deleted` по retention.

#### Scenario: Обновление владельцем
- **GIVEN** владелец ассета
- **WHEN** `PUT /api/assets/{id}` с новым `name`/`price`/`imageFileIds`
- **THEN** `200`, поля обновлены
- **Covers:** `testUpdateAssetReturnsOk`, `AssetUpdateUseCaseTest::testUpdatesAsset`

#### Scenario: Удаление владельцем
- **GIVEN** владелец ассета с изображениями
- **WHEN** `DELETE /api/assets/{id}`
- **THEN** `204`; ассет soft-deleted и скрыт; связи сняты; файлы без ссылок soft-deleted (объекты storage удаляются по retention)
- **Covers:** `testDeleteAssetReturnsNoContent`

#### Scenario: Изменение типа и владельца
- **GIVEN** владелец ассета
- **WHEN** `PUT /api/assets/{id}` с `type` или `ownerId`
- **THEN** тип, задачи и владелец не изменяются — значения из body игнорируются

#### Scenario: Ассет другого аккаунта
- **GIVEN** ассет принадлежит другому аккаунту
- **WHEN** `PUT /api/assets/{id}` или `DELETE /api/assets/{id}` в текущем аккаунте
- **THEN** `404 ASSET_NOT_FOUND`
