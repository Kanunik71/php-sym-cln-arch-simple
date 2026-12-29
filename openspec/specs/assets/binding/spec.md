# Assets Binding Specification

## Purpose

Привязка и отвязка ассетов в контексте задачи: идемпотентность привязки и отвязки, ассет не удаляется при отвязке.

## Requirements

### Requirement: Привязка и отвязка в контексте задачи
The API SHALL выполнять `attach` идемпотентно в текущем аккаунте: задача и ассет аккаунта (чужие/удалённые — `404`), доступ к задаче и владение ассетом (`403`). `detach` требует ассет аккаунта и владение (`403`), задачу не проверяет: нет задачи/связи — no-op `204`; удаляется только связь, ассет и изображения остаются.

#### Scenario: Привязка и повтор
- **GIVEN** доступ к задаче текущего аккаунта и владение ассетом
- **WHEN** `POST /api/tasks/{taskId}/assets/{id}/attach` (дважды)
- **THEN** оба раза `204`, связь не дублируется
- **Covers:** `TaskAssetControllerTest::testAttachAssetReturnsNoContent`

#### Scenario: Отвязка последней задачи
- **GIVEN** ассет привязан к единственной задаче
- **WHEN** `DELETE /api/tasks/{taskId}/assets/{id}` владельцем
- **THEN** `204`; связь удалена, ассет и его изображения остаются
- **Covers:** `testDetachAssetReturnsNoContent`, `AssetDetachFromTaskUseCaseTest::testDetachesLastTaskAndKeepsAsset`

#### Scenario: Отвязка при нескольких задачах
- **GIVEN** ассет привязан к двум задачам
- **WHEN** отвязывается одна
- **THEN** ассет остаётся, связь с выбранной задачей удалена
- **Covers:** `testKeepsAssetWhenOtherTasksRemain`

#### Scenario: Отвязка не-владельцем
- **GIVEN** пользователь не владеет ассетом
- **WHEN** `DELETE /api/tasks/{taskId}/assets/{id}`
- **THEN** `403 UNAUTHORIZED_ASSET_ACCESS`
- **Covers:** `testRejectsDetachByNonOwner`

#### Scenario: Отвязка без связи (идемпотентность)
- **GIVEN** ассет не привязан к задаче (привязан к другой задаче, не привязан ни к одной или задачи не существует)
- **WHEN** `DELETE /api/tasks/{taskId}/assets/{id}` владельцем
- **THEN** `204`; ассет и его связи не меняются
- **Covers:** `AssetDetachFromTaskUseCaseTest::testDetachIsNoOpWhenLinkIsAbsent`, `AssetDetachFromTaskUseCaseTest::testDetachDoesNotDeleteStandaloneAsset`, `AssetDetachFromTaskUseCaseTest::testDetachDoesNotRequireTaskAccess`, `AssetDetachFromTaskUseCaseTest::testDetachWithMissingTaskIsNoOp`

#### Scenario: Задача или ассет другого аккаунта
- **GIVEN** `taskId` или `id` ассета принадлежит другому аккаунту (или soft-deleted)
- **WHEN** `POST .../attach`
- **THEN** `404 TASK_NOT_FOUND` или `404 ASSET_NOT_FOUND`; связь не создана
- **Covers:** `tests/Integration/Task/TaskAssetControllerTest::testAttachAssetFromAnotherAccountReturnsNotFound`

#### Scenario: Отвязка ассета другого аккаунта
- **GIVEN** ассет принадлежит другому аккаунту
- **WHEN** `DELETE /api/tasks/{taskId}/assets/{id}` в текущем аккаунте
- **THEN** `404 ASSET_NOT_FOUND`; данные другого аккаунта не затронуты

#### Scenario: Отвязка с задачей другого аккаунта
- **GIVEN** ассет принадлежит текущему аккаунту и не привязан к чужой задаче
- **WHEN** `DELETE /api/tasks/{taskId}/assets/{id}` с `taskId` другого аккаунта
- **THEN** `204` (задача не проверяется, как и при отсутствующей задаче); связь не меняется

## Notes

- Реализация: attach — доступ к задаче и проверка ассета в текущем аккаунте без локов до транзакции, в транзакции только вставка связи (при гонке с параллельным удалением ассета возможна временная сирота, её удаляет `app:orphans:cleanup`); detach — владение ассетом проверяется в текущем аккаунте без локов до транзакции, задача не читается; в транзакции только идемпотентное удаление связи, без локов и без удаления ассета. Чужие задача/ассет считаются отсутствующими (`404`), кроме detach с чужой задачей — no-op `204`.
- Состав ассета — в [assets](../spec.md); флаг активности — в [progress](../progress/spec.md); доступ к задаче — в [tasks/access](../../tasks/access/spec.md).
- Источники: `api/src/Presentation/Controller/Task/TaskAssetController.php`, `api/src/Application/UseCase/Asset/Action/AssetAttachToTaskUseCase.php`, `api/src/Application/UseCase/Asset/Action/AssetDetachFromTaskUseCase.php`, `api/tests/Integration/Task/TaskAssetControllerTest.php`.
