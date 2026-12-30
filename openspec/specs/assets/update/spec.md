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

#### Scenario: Конкурентное обновление
- **GIVEN** два одновременных `PUT /api/assets/{id}` и один из них успел изменить ассет или его изображения первым
- **WHEN** второй запрос конфликтует по версии ассета на записи
- **THEN** попытка второго запроса откатывается, он повторяется с PREPARE на актуальном состоянии (ассет, версия, текущий набор изображений), применяет свой `PUT` и получает `200`; последний запрос побеждает, outbox содержит отвязанные относительно актуального набора файлы
- **Covers:** `AssetUpdateUseCaseTest::testRetriesOnOptimisticLockAndAppliesUpdateAfterConflict`

#### Scenario: Исчерпание повторов при конфликте
- **GIVEN** обновление конфликтует по версии на каждой попытке
- **WHEN** все попытки (первая и три повтора) исчерпаны
- **THEN** каждая попытка откатывается без применения, изменения победителя остаются целиком, outbox пуст, запрос получает `409 ASSET_UPDATE_CONFLICT`
- **Covers:** `testUpdateAssetOnVersionConflictReturnsConflict`, `AssetUpdateUseCaseTest::testExhaustsRetriesOnPersistentOptimisticLockAndReturnsConflict`

#### Scenario: Конкурентное удаление
- **GIVEN** `PUT /api/assets/{id}` и одновременное удаление того же ассета
- **WHEN** удаление побеждает в конфликте версии до записи обновления
- **THEN** первая попытка обновления откатывается, на повторной PREPARE не находит ассет, запрос получает `404 ASSET_NOT_FOUND`, ассет остаётся soft-deleted, отвязанные события не пишутся
- **Covers:** `AssetUpdateUseCaseTest::testRetriesOnConcurrentSoftDeleteThenReturnsNotFound`

## Notes

- Состав ассета — в [assets](../spec.md); изображения — в [images](../images/spec.md).
- Реализация: `AssetUpdateModel` хранит `price` как `MoneyVo`; проверка цены — в VO. В PREPARE без локов: загрузка ассета, Policy, `withNameAndPrice`, `FileAssignmentService::prepare($currentImageFileIds, $model->getFileIds(), $userId)` — diff и проверка только добавляемых файлов (`addedFileIds`; уже привязанные файлы не перепроверяются). Внутри `transactionManager->run()`: `update`, `FileAssignmentService::apply($this->assetImageLink, $saved->id, $changes->newFileIds)` — сервис вызывает `AssetImageLinkInterface::replaceFiles()` (сам удаляет/добавляет/переставляет ссылки и возвращает отвязанные file ids — повтор на дедлоке перечитывает состояние) и пишет outbox-интенты `FileDetachedEvent` на отвязанные file ids. Конфликт оптимистичной версии (`assets.version`, `#[ORM\Version]`) не ретраится на уровне `DoctrineTransactionManager` (`TransactionConflictException` порта после отката и восстановления EntityManager). `AssetUpdateUseCase` оборачивает попытку целиком (PREPARE + транзакция) в `ConflictRetryUtils::run()` с `retries = 3` (всего до 4 попыток): каждая повторная попытка заново читает ассет и текущий набор изображений в PREPARE, пересчитывает diff и пишет outbox внутри транзакции, поэтому откатанные попытки не оставляют следов; при исчерпании `AssetUpdateConflictException` (`StateConflict`, `409`, `ASSET_UPDATE_CONFLICT`). `DoctrineAssetRepository::deleteByIds()` инкрементирует версию вместе с `deleted_at`, поэтому update vs delete тоже даёт конфликт, а повторная попытка получает `404 ASSET_NOT_FOUND`.
- Реализация: `PUT` заменяет набор изображений в одной транзакции; добавляемые файлы проверяются без локов (`FileAssignmentService::prepare` — владение/активность); строка `files` при привязке не меняется (`files/{id}` иммутабелен); отвязанные файлы получают `FileDetachedEvent` в outbox, `FileDeleteUnreferencedUseCase` мягко удаляет строку при отсутствии ссылок, физическое удаление и `storage.purge` — `app:data:cleanup-deleted` по retention. `DELETE` помечает ассет soft-deleted, удаляет связи и также пишет `FileDetachedEvent` на изображения.
- Источники: `api/src/Presentation/Controller/Asset/AssetController.php`, `api/src/Application/UseCase/Asset/Action/AssetUpdateUseCase.php`, `api/src/Application/UseCase/Asset/Action/AssetDeleteUseCase.php`, `api/src/Application/Service/Asset/Lifecycle/AssetLifecycleService.php`, `api/tests/Integration/Asset/AssetControllerTest.php`.
