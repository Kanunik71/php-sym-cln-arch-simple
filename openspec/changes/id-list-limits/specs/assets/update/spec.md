# Spec Delta

## ADDED Requirements

### Requirement: Лимит списка изображений при обновлении ассета
The API SHALL принимать в `PUT /api/assets/{id}` не более 50 уникальных значений в `imageFileIds[]`. Превышение SHALL отклоняться с `422 VALIDATION_ERROR`, ассет не изменяется. Повторяющиеся значения SHALL нормализоваться до проверки лимита.

#### Scenario: Превышение лимита изображений
- **GIVEN** в `imageFileIds` более 50 уникальных значений
- **WHEN** `PUT /api/assets/{id}` владельцем
- **THEN** `422 VALIDATION_ERROR`, изображения ассета не изменены
- **Covers:** `tests/Integration/Asset/AssetControllerTest::testUpdateAssetWithTooManyImageFileIdsReturnsUnprocessableEntity`

#### Scenario: Дубликаты не увеличивают размер списка
- **GIVEN** владелец ассета и загруженного файла
- **WHEN** `PUT /api/assets/{id}` с `imageFileIds` из 51 элемента, где один и тот же файл повторяется 51 раз
- **THEN** `200`, дубликаты нормализованы, у ассета один файл
- **Covers:** `tests/Integration/Asset/AssetControllerTest::testUpdateAssetWithDuplicateImageFileIdsWithinLimitReturnsOk`, `tests/Application/Model/Asset/AssetUpdateModelTest::testDeduplicatesBeforeLimitCheck`
