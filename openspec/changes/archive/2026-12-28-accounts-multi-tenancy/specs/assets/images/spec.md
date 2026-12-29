# Assets Images Spec Delta

## MODIFIED Requirements

### Requirement: Изображения — только свои файлы
The API SHALL при указании `imageFileIds` требовать account-scoped файлы текущего аккаунта, принадлежащие текущему пользователю: нет в аккаунте/удалён/глобальный — `422 FILE_NOT_FOUND`, чужой пользователь того же аккаунта — `422 UNAUTHORIZED_FILE_ACCESS`; статус повышается до `Permanent`; порядок задаёт `mainImage`; `PUT` заменяет набор, удалённые отвязываются и soft-deleted.

#### Scenario: Чужой файл
- **GIVEN** `imageFileIds` содержит файл другого пользователя текущего аккаунта
- **WHEN** создание или обновление ассета
- **THEN** `422 UNAUTHORIZED_FILE_ACCESS`
- **Covers:** `tests/Integration/Asset/AssetControllerTest::testCreateAssetWithForeignImageFileReturnsUnprocessableEntity`, `testUpdateAssetWithForeignImageFileReturnsUnprocessableEntity`, `tests/Application/UseCase/Asset/Action/AssetCreateUseCaseTest::testRollsBackAssetWhenFileAttachFails`

#### Scenario: Файл из другого аккаунта
- **GIVEN** `imageFileIds` содержит файл текущего пользователя, загруженный в другом аккаунте, или глобальный файл
- **WHEN** создание или обновление ассета в текущем аккаунте
- **THEN** `422 FILE_NOT_FOUND`; ассет не изменён

#### Scenario: Смена набора изображений
- **GIVEN** владелец обновляет ассет
- **WHEN** `PUT /api/assets/{id}` с новым списком `imageFileIds`
- **THEN** добавленные прикреплены (повышены при необходимости), отсутствующие отвязаны и soft-deleted, порядок задаёт `mainImage`

#### Scenario: Пустой набор изображений
- **GIVEN** владелец обновляет ассет
- **WHEN** `PUT /api/assets/{id}` с пустым `imageFileIds`
- **THEN** все изображения ассета отвязаны и soft-deleted; `mainImage` — `null`
