# Spec Delta

## MODIFIED Requirements

### Requirement: Поля ассета
The API SHALL хранить ассет со следующими наблюдаемыми полями:

- `id` — uuid, 36 симв., уникальный
- `owner` — карточка владельца `{id, displayName, email, avatar, deleted}`
- `name` — string ≤255, обязателен
- `price` — денежное значение ≥ 0, ≤ 99 999 999.99, до 2 знаков после запятой
- `type` — `Virtual` | `Physical`
- `createdAt` — date-time ATOM

#### Scenario: Формат идентификационных полей
- **GIVEN** существует ассет
- **WHEN** проверяются его идентификационные поля
- **THEN** `id` — 36-символьный UUID v7, `owner.id` — идентификатор создателя, `type` — одно из двух значений, `price` — неотрицательное число с ≤2 знаками

### Requirement: Состав ассета в ответе
The API SHALL возвращать ассет в JSON-объекте с полями: `id` (uuid-строка), `owner` (объект `{id, displayName, email, avatar, deleted}`), `name` (string), `taskIds` (массив uuid-строк), `price` (number), `type` (`Virtual`|`Physical`), `createdAt` (date-time ATOM), `inProgress` (bool), `mainImage` (объект `{id, url}`|null). Детальный ответ дополнительно содержит `tasks` (массив `{id, name, status, parentId}`) и полный `images` (массив `{id, url}`).

#### Scenario: Форма ассета в ответе
- **GIVEN** существует ассет с задачами и изображениями
- **WHEN** клиент читает ассет
- **THEN** JSON содержит поля `id`, `owner`, `name`, `taskIds`, `price`, `type`, `createdAt`, `inProgress`, `mainImage`; в детальном ответе — `tasks` и `images`; поля `ownerId` нет

## ADDED Requirements

### Requirement: Карточка владельца ассета
The API SHALL возвращать владельца ассета в поле `owner` как объект `{id, displayName, email, avatar, deleted}`. Для активного пользователя `deleted = false`, `displayName` — `trim(fname + " " + lname)` (имя и фамилия через пробел), при пустом результате — `email`; `email` — email пользователя; `avatar` — `{id, url}` или `null`. Для удалённого профиля или отсутствующего пользователя `deleted = true`, `id` — идентификатор владельца, `displayName` — `"Deleted"`, `email` и `avatar` — `null`.

#### Scenario: Карточка активного владельца
- **GIVEN** ассет создан активным пользователем с именем и фамилией
- **WHEN** клиент читает ассет в detail или списке
- **THEN** `owner.id` совпадает с идентификатором владельца, `owner.displayName` — `"fname lname"`, `owner.email` — его email, `owner.avatar` — `{id, url}` или `null`, `owner.deleted = false`
- **Covers:** `tests/Integration/Asset/AssetControllerTest::testGetAssetReturnsOk`, `tests/Integration/Asset/AssetControllerTest::testListAssetsReturnsOk`, `tests/Application/UseCase/Asset/Query/AssetQueryUseCaseTest::testReturnsMappedAssetDetail`, `tests/Application/UseCase/Asset/Action/AssetCreateUseCaseTest::testCreatesAsset`

#### Scenario: Фолбэк имени и аватар владельца
- **GIVEN** активный владелец без `fname`/`lname` с аватаром
- **WHEN** клиент читает ассет
- **THEN** `owner.displayName = owner.email`, `owner.avatar = {id, url}`, `owner.deleted = false`
- **Covers:** `tests/Integration/Asset/AssetControllerTest::testGetAssetOwnerCardUsesEmailFallbackAndAvatar`

#### Scenario: Карточка удалённого или отсутствующего владельца
- **GIVEN** профиль владельца ассета удалён или его строка отсутствует
- **WHEN** клиент читает ассет в списке
- **THEN** `owner.id` совпадает с идентификатором владельца, `owner.displayName = "Deleted"`, `owner.email = null`, `owner.avatar = null`, `owner.deleted = true`
- **Covers:** `tests/Application/UseCase/Asset/Query/AssetListTaskQueryUseCaseTest::testReturnsDeletedOwnerTombstone`, `tests/Integration/Task/TaskAssetControllerTest::testTaskAssetsShowDeletedOwnerTombstone`
