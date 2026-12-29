# Assets Update Specification

## Purpose

Обновление и удаление ассета его владельцем: замена полей и набора изображений, неизменность типа и владельца, удаление вместе с изображениями и отвязка файлов.

## Requirements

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

## Notes

- Состав ассета — в [assets](../spec.md); изображения — в [images](../images/spec.md).
- Реализация: `AssetUpdateModel` хранит `price` как `MoneyVo`; проверка цены и сборка новой модели ассета (`withNameAndPrice`) выполняются в PREPARE до транзакции, в транзакции — только запись.
- Реализация: `PUT` заменяет набор изображений в одной транзакции; привязываемые файлы проверяются в PREPARE без локов (`FileRepositoryInterface::listByIds` + `FileAssignmentService::assertAttachable` — владение/активность); строка `files` при привязке не меняется (`files/{id}` иммутабелен); отвязанные файлы получают `FileDetachedEvent` в outbox, `FileDeleteUnreferencedUseCase` мягко удаляет строку при отсутствии ссылок, физическое удаление и `storage.purge` — `app:data:cleanup-deleted` по retention. `DELETE` помечает ассет soft-deleted, удаляет связи и также пишет `FileDetachedEvent` на изображения.
- Источники: `api/src/Presentation/Controller/Asset/AssetController.php`, `api/src/Application/UseCase/Asset/Action/AssetUpdateUseCase.php`, `api/src/Application/UseCase/Asset/Action/AssetDeleteUseCase.php`, `api/src/Application/Service/Asset/Lifecycle/AssetLifecycleService.php`, `api/tests/Integration/Asset/AssetControllerTest.php`.
