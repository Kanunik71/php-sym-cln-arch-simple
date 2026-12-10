# Spec Delta

## MODIFIED Requirements

### Requirement: Создание ассета

The API SHALL создавать ассет через `POST /api/assets` (`name`, `price`, `type` обязательны; `taskIds[]`, `imageFileIds[]` опциональны) с `201` и `AssetViewModel`; владелец — всегда текущий пользователь (`ownerId` из body не принимается). Ошибки: отсутствие обязательного поля или невалидный формат/тип — `400 VALIDATION_ERROR`; значение поля вне правила — `422 VALIDATION_ERROR`; несуществующая ссылка в теле — `422 TASK_NOT_FOUND`/`FILE_NOT_FOUND`; несуществующий `taskId` из пути — `404 TASK_NOT_FOUND`; `403 UNAUTHORIZED_*`.

#### Scenario: Standalone-создание с задачами и картинками

- **GIVEN** пользователь имеет доступ к задачам и владеет загруженными файлами
- **WHEN** `POST /api/assets` с `name`, `price`, `type`, `taskIds`, `imageFileIds`
- **THEN** `201`, `AssetViewModel`; задачи привязаны, изображения прикреплены (`Temporary` повышены до `Permanent`)
- **Covers:** `tests/Integration/Asset/AssetControllerTest::testCreateAssetReturnsCreated`, `AssetCreateServiceTest::testCreatesStandaloneAssetWithTaskIds`

#### Scenario: Создание в контексте задачи

- **GIVEN** пользователь имеет доступ к `taskId`
- **WHEN** `POST /api/tasks/{taskId}/assets` с валидным созданием
- **THEN** `201`; ассет привязан **только** к задаче из пути (идентифицирующим является `taskId` из пути, `taskIds` из body игнорируются)
- **Covers:** `tests/Integration/Task/TaskAssetControllerTest::testCreateAssetReturnsCreated`

#### Scenario: Невалидный тип

- **GIVEN** `type` отсутствует или не `Virtual`/`Physical`
- **WHEN** создание
- **THEN** `400 VALIDATION_ERROR`

#### Scenario: Некорректная цена или имя

- **GIVEN** `price` отрицательная или больше 99 999 999.99, либо `name` длиннее 255 символов
- **WHEN** создание
- **THEN** `422 VALIDATION_ERROR`, ассет не создан

#### Scenario: Порядок прикрепления файлов относительно сохранения

- **GIVEN** в `imageFileIds` передан существующий файл, прикрепление которого отклонено (чужой файл или ошибка storage)
- **WHEN** создание ассета
- **THEN** ассет уже сохранён и остаётся в БД; ошибка прикрепления не откатывает сохранение
- **Covers:** `tests/Application/Service/Asset/Action/AssetCreateServiceTest::testKeepsAssetSavedWhenFileAttachFails`
