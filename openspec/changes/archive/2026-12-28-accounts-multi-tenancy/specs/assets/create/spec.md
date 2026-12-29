# Assets Create Spec Delta

## ADDED Requirements

### Requirement: Создание ассета в границах аккаунта
The API SHALL создавать ассет в текущем аккаунте с `ownerId` = текущий пользователь; `taskIds` ищутся в текущем аккаунте (чужая/soft-deleted задача — `422 TASK_NOT_FOUND`), `imageFileIds` — account-scoped файлы текущего аккаунта и пользователя (чужой аккаунт/глобальный файл — `422 FILE_NOT_FOUND`, другой пользователь — `422 UNAUTHORIZED_FILE_ACCESS`).

#### Scenario: Задача и файл из другого аккаунта
- **GIVEN** `taskIds` или `imageFileIds` указывают на сущность другого аккаунта
- **WHEN** `POST /api/assets` в текущем аккаунте
- **THEN** `422 TASK_NOT_FOUND`/`422 FILE_NOT_FOUND`; ассет не создан
- **Covers:** `tests/Integration/Asset/AssetControllerTest::testCreateAssetWithTaskFromAnotherAccountReturnsUnprocessableEntity`
