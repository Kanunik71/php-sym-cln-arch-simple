# Assets Binding Specification

## Purpose

Привязка и отвязка ассетов в контексте задачи: идемпотентность привязки и отвязки, ассет не удаляется при отвязке.

## Requirements

### Requirement: Привязка и отвязка в контексте задачи
The API SHALL поддерживать `POST /api/tasks/{taskId}/assets/{id}/attach` (идемпотентно, без дубликата) и `DELETE /api/tasks/{taskId}/assets/{id}` (идемпотентно: отсутствие связи или задачи — no-op `204`). `attach` требует доступ к задаче **и** владение ассетом (`403 UNAUTHORIZED_*`); `detach` требует только владение ассетом (`403 UNAUTHORIZED_ASSET_ACCESS`), задача и доступ к ней не проверяются. Отвязка удаляет только связь: ассет и его изображения сохраняются, даже если других задач не осталось.

#### Scenario: Привязка и повтор
- **GIVEN** доступ к задаче и владение ассетом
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

## Notes

- Реализация: attach — доступ к задаче и проверка ассета без локов до транзакции, в транзакции только вставка связи (при гонке с параллельным удалением ассета возможна временная сирота, её удаляет `app:orphans:cleanup`); detach — владение ассетом проверяется без локов до транзакции, задача не читается; в транзакции только идемпотентное удаление связи, без локов и без удаления ассета.
- Состав ассета — в [assets](../spec.md); флаг активности — в [progress](../progress/spec.md); доступ к задаче — в [tasks/access](../../tasks/access/spec.md).
- Источники: `api/src/Presentation/Controller/Task/TaskAssetController.php`, `api/src/Application/UseCase/Asset/Action/AssetAttachToTaskUseCase.php`, `api/src/Application/UseCase/Asset/Action/AssetDetachFromTaskUseCase.php`, `api/tests/Integration/Task/TaskAssetControllerTest.php`.
