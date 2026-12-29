# Assets Create Specification

## Purpose

Создание ассета по `POST /api/assets` — отдельно и в контексте задачи.

## Requirements

### Requirement: Создание ассета
The API SHALL создавать ассет через `POST /api/assets` (`name` обязателен, trim, ≤255; `price` обязателен, ≥0, ≤99 999 999.99, округление до 2 знаков; `type` обязателен: `Virtual` или `Physical`; `taskIds[]`, `imageFileIds[]` опциональны) с `201` и `AssetViewModel`; владелец — всегда текущий пользователь (`ownerId` из body не принимается). Ошибки: отсутствие обязательного поля или невалидный формат/тип — `400 VALIDATION_ERROR`; значение поля вне правила — `422 VALIDATION_ERROR`; несуществующая ссылка в теле — `422 TASK_NOT_FOUND`/`FILE_NOT_FOUND`; недоступная ссылка в теле — `422 UNAUTHORIZED_TASK_ACCESS`/`UNAUTHORIZED_FILE_ACCESS`; несуществующий `taskId` из пути — `404 TASK_NOT_FOUND`; недоступный ресурс из пути — `403 UNAUTHORIZED_*`.

#### Scenario: Standalone-создание с задачами и картинками
- **GIVEN** пользователь имеет доступ к задачам и владеет загруженными файлами
- **WHEN** `POST /api/assets` с `name`, `price`, `type`, `taskIds`, `imageFileIds`
- **THEN** `201`, `AssetViewModel`; задачи привязаны, изображения прикреплены (`Temporary` повышены до `Permanent`)
- **Covers:** `tests/Integration/Asset/AssetControllerTest::testCreateAssetReturnsCreated`, `AssetCreateUseCaseTest::testCreatesStandaloneAssetWithTaskIds`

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

#### Scenario: Отказ прикрепления файла откатывает создание
- **GIVEN** в `imageFileIds` передан существующий файл, прикрепление которого отклонено (чужой файл)
- **WHEN** создание ассета
- **THEN** транзакция откатывается; ассет не создан
- **Covers:** `tests/Application/UseCase/Asset/Action/AssetCreateUseCaseTest::testRollsBackAssetWhenFileAttachFails`

### Requirement: Создание ассета в границах аккаунта
The API SHALL создавать ассет в текущем аккаунте с `ownerId` = текущий пользователь; `taskIds` ищутся в текущем аккаунте (чужая/soft-deleted задача — `422 TASK_NOT_FOUND`), `imageFileIds` — account-scoped файлы текущего аккаунта и пользователя (чужой аккаунт/глобальный файл — `422 FILE_NOT_FOUND`, другой пользователь — `422 UNAUTHORIZED_FILE_ACCESS`).

#### Scenario: Задача и файл из другого аккаунта
- **GIVEN** `taskIds` или `imageFileIds` указывают на сущность другого аккаунта
- **WHEN** `POST /api/assets` в текущем аккаунте
- **THEN** `422 TASK_NOT_FOUND`/`422 FILE_NOT_FOUND`; ассет не создан
- **Covers:** `tests/Integration/Asset/AssetControllerTest::testCreateAssetWithTaskFromAnotherAccountReturnsUnprocessableEntity`

## Notes

- Реализация: `taskIds`/`taskId` ищутся в текущем аккаунте без локов в PREPARE; файлы в транзакции лочатся глобально `FOR UPDATE` последними в порядке локов (`FileLockInterface::lockForUpdateByIds`), под локом проверяются `account_id`/владение/`asset_file` (`422 FILE_NOT_FOUND`/`UNAUTHORIZED_FILE_ACCESS`); повышение и записи связей — в той же транзакции. Внешних ключей нет: при гонке с удалением задачи возможна временная сирота link-строки, её удаляет `app:orphans:cleanup`; ассет при этом создаётся.
- Состав ассета — в [assets](../spec.md); изображения — в [images](../images/spec.md).
- Ссылки `taskIds`/`imageFileIds` проверяются до сохранения: несуществующая/чужая ссылка — `422`, ассет не создаётся. Ошибка прикрепления уже существующего файла (чужой файл) откатывает транзакцию.
- Реализация: сохранение ассета, связи с задачами и повышение файлов идут в одной транзакции; повышение меняет только статус файла (`files/{id}` иммутабелен, объект в storage не двигается).
- Реализация: повторяющиеся `taskIds`/`imageFileIds` тихо нормализуются конструктором модели (`ArrayUtils::uniquePreservingOrder`) — уникальные id в порядке первого вхождения; в БД связь хранится один раз, дубликат не является ошибкой `400`.
- Источники: `api/src/Presentation/Controller/Asset/AssetController.php`, `api/src/Presentation/Controller/Task/TaskAssetController.php`, `api/src/Application/UseCase/Asset/Action/AssetCreateUseCase.php`, `api/tests/Integration/Asset/AssetControllerTest.php`.
