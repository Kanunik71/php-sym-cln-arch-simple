# Assets Create Specification

## Purpose

Создание ассета по `POST /api/assets` — отдельно и в контексте задачи.

## Requirements

### Requirement: Создание ассета
The API SHALL создавать ассет через `POST /api/assets` (`name` обязателен, trim, ≤255; `price` обязателен, ≥0, ≤99 999 999.99, округление до 2 знаков; `type` обязателен: `Virtual` или `Physical`; `taskIds[]`, `imageFileIds[]` опциональны) с `201` и `AssetViewModel`; владелец — всегда текущий пользователь (`ownerId` из body не принимается). Ошибки: отсутствие обязательного поля или невалидный формат/тип — `400 VALIDATION_ERROR`; значение поля вне правила — `422 VALIDATION_ERROR`; несуществующая ссылка в теле — `422 TASK_NOT_FOUND`/`FILE_NOT_FOUND`; недоступная ссылка в теле — `422 UNAUTHORIZED_TASK_ACCESS`/`UNAUTHORIZED_FILE_ACCESS`; несуществующий `taskId` из пути — `404 TASK_NOT_FOUND`; недоступный ресурс из пути — `403 UNAUTHORIZED_*`.

#### Scenario: Standalone-создание с задачами и картинками
- **GIVEN** пользователь имеет доступ к задачам и владеет загруженными файлами
- **WHEN** `POST /api/assets` с `name`, `price`, `type`, `taskIds`, `imageFileIds`
- **THEN** `201`, `AssetViewModel`; задачи привязаны, изображения прикреплены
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

#### Scenario: Отказ прикрепления файла не создаёт ассет
- **GIVEN** в `imageFileIds` передан файл, прикрепление которого отклонено (чужой или удалённый файл)
- **WHEN** создание ассета
- **THEN** запрос отклонён до транзакции; ассет не создан
- **Covers:** `tests/Application/UseCase/Asset/Action/AssetCreateUseCaseTest::testRejectsForeignFileBeforeCreate`, `AssetCreateUseCaseTest::testRejectsSoftDeletedFileBeforeCreate`

### Requirement: Создание ассета в границах аккаунта
The API SHALL создавать ассет в текущем аккаунте с `ownerId` = текущий пользователь; `taskIds` ищутся в текущем аккаунте (чужая/soft-deleted задача — `422 TASK_NOT_FOUND`), `imageFileIds` — активные файлы текущего пользователя (отсутствует/удалён — `422 FILE_NOT_FOUND`, другой пользователь — `422 UNAUTHORIZED_FILE_ACCESS`). Файл не хранит аккаунт, поэтому свой файл MAY быть привязан в любом аккаунте пользователя.

#### Scenario: Задача и файл из другого аккаунта
- **GIVEN** `taskIds` указывают на задачу другого аккаунта или `imageFileIds` — на файл другого пользователя
- **WHEN** `POST /api/assets` в текущем аккаунте
- **THEN** `422 TASK_NOT_FOUND`/`422 UNAUTHORIZED_FILE_ACCESS`; ассет не создан
- **Covers:** `tests/Integration/Asset/AssetControllerTest::testCreateAssetWithTaskFromAnotherAccountReturnsUnprocessableEntity`

#### Scenario: Свой файл из другого аккаунта
- **GIVEN** `imageFileIds` содержит свой файл, загруженный под другим аккаунтом
- **WHEN** `POST /api/assets` в текущем аккаунте
- **THEN** `201`; файл привязан к ассету текущего аккаунта
- **Covers:** `tests/Integration/Asset/AssetControllerTest::testCreateAssetWithOwnFileFromAnotherAccountReturnsCreated`

## Notes

- Реализация: `taskIds`/`taskId` ищутся в текущем аккаунте без локов в PREPARE; файлы также проверяются в PREPARE без локов (`FileRepositoryInterface::listByIds` + `FileAssignmentService::assertAttachable` — владение и активность, `422 FILE_NOT_FOUND`/`UNAUTHORIZED_FILE_ACCESS`); записи связей — в транзакции. Внешних ключей нет: при гонке с удалением задачи или файла возможна временная сирота link-строки, её удаляет `app:orphans:cleanup`; ассет при этом создаётся.
- Состав ассета — в [assets](../spec.md); изображения — в [images](../images/spec.md).
- Ссылки `taskIds`/`imageFileIds` проверяются до сохранения: несуществующая/чужая ссылка — `422`, ассет не создаётся. Ошибка прикрепления файла (чужой/удалённый) отклоняется в PREPARE, до транзакции.
- Реализация: сохранение ассета, связи с задачами и файлами идут в одной транзакции; строка `files` при привязке не меняется (`files/{id}` иммутабелен, объект в storage не двигается).
- Реализация: повторяющиеся `taskIds`/`imageFileIds` тихо нормализуются конструктором модели (`ArrayUtils::uniquePreservingOrder`) — уникальные id в порядке первого вхождения; в БД связь хранится один раз, дубликат не является ошибкой `400`.
- Источники: `api/src/Presentation/Controller/Asset/AssetController.php`, `api/src/Presentation/Controller/Task/TaskAssetController.php`, `api/src/Application/UseCase/Asset/Action/AssetCreateUseCase.php`, `api/tests/Integration/Asset/AssetControllerTest.php`.
