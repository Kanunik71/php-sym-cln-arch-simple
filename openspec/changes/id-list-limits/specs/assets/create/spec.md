# Spec Delta

## ADDED Requirements

### Requirement: Лимит списков идентификаторов при создании ассета
The API SHALL принимать при создании ассета (`POST /api/assets` и `POST /api/tasks/{taskId}/assets`) не более 50 уникальных значений в `taskIds[]` и не более 50 уникальных значений в `imageFileIds[]`. Превышение любого списка SHALL отклоняться с `422 VALIDATION_ERROR`, ассет не создаётся. Повторяющиеся значения SHALL нормализоваться до проверки лимита. Ограничение действует и при создании в контексте задачи, даже если `taskIds[]` из тела не используется для состава.

#### Scenario: Превышение лимита задач
- **GIVEN** в `taskIds` более 50 уникальных значений
- **WHEN** `POST /api/assets` или `POST /api/tasks/{taskId}/assets`
- **THEN** `422 VALIDATION_ERROR`, ассет не создан
- **Covers:** `tests/Integration/Asset/AssetControllerTest::testCreateAssetWithTooManyTaskIdsReturnsUnprocessableEntity`, `tests/Integration/Task/TaskAssetControllerTest::testCreateAssetWithTooManyTaskIdsReturnsUnprocessableEntity`

#### Scenario: Превышение лимита изображений
- **GIVEN** в `imageFileIds` более 50 уникальных значений
- **WHEN** `POST /api/assets`
- **THEN** `422 VALIDATION_ERROR`, ассет не создан
- **Covers:** `tests/Integration/Asset/AssetControllerTest::testCreateAssetWithTooManyImageFileIdsReturnsUnprocessableEntity`

#### Scenario: Дубликаты не увеличивают размер списка
- **GIVEN** владелец загруженного файла
- **WHEN** `POST /api/assets` с `imageFileIds` из 51 элемента, где один и тот же файл повторяется 51 раз
- **THEN** `201`, дубликаты нормализованы, у ассета один файл
- **Covers:** `tests/Integration/Asset/AssetControllerTest::testCreateAssetWithDuplicateImageFileIdsWithinLimitReturnsCreated`, `tests/Application/Model/Asset/AssetCreateModelTest::testDeduplicatesBeforeLimitCheck`
