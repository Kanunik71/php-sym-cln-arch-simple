# Tasks Create Specification

## Purpose

Создание задачи и подзадачи по `POST /api/tasks`: обязательные и необязательные поля, проверка родителя, начальный статус и состав участников.

## Requirements

### Requirement: Создание задачи и подзадачи
The API SHALL создавать задачу через `POST /api/tasks` (`name` обязателен, trim, непустой, ≤255; `estimateTime` ≥ 0; `parentId` — 36-символьный id, родитель должен существовать) всегда со статусом `Initial` и без участников; `status`, `users`, `cancelReason` при создании не принимаются. При указании `parentId` проверяется только существование родителя — принадлежность родителя пользователю, глубина вложенности и отсутствие циклов не проверяются. Ошибки: пустое/отсутствующее `name`, невалидный формат полей — `400`; `name` длиннее 255, `estimateTime` < 0, несуществующий `parentId` — `422` (`VALIDATION_ERROR` или `TASK_NOT_FOUND`).

#### Scenario: Создание задачи
- **GIVEN** аутентифицированный пользователь
- **WHEN** `POST /api/tasks` с `name`
- **THEN** `201`, `TaskViewModel`, статус `Initial`, `users = []`
- **Covers:** `tests/Integration/Task/TaskControllerTest::testCreateTaskReturnsCreated`, `TaskCreateUseCaseTest::testCreatesTask`

#### Scenario: Создание подзадачи
- **GIVEN** существует родительская задача
- **WHEN** `POST /api/tasks` с `parentId`
- **THEN** `201`, `parentId` сохранён
- **Covers:** `TaskCreateUseCaseTest::testCreatesChildTaskWithParentId`

#### Scenario: Несуществующий родитель
- **GIVEN** `parentId` указывает на несуществующую задачу
- **WHEN** `POST /api/tasks`
- **THEN** `422 TASK_NOT_FOUND` — ссылка из тела
- **Covers:** `tests/Application/UseCase/Task/Action/TaskCreateUseCaseTest::testThrowsWhenParentUnknown`, `tests/Integration/Task/TaskControllerTest::testCreateChildTaskWithUnknownParentReturnsUnprocessableEntity`

#### Scenario: Родитель другого пользователя
- **GIVEN** `parentId` указывает на задачу, принадлежащую другому пользователю
- **WHEN** `POST /api/tasks`
- **THEN** `201`, подзадача создана с указанным `parentId` — доступ к родителю не проверяется
- **Covers:** `tests/Application/UseCase/Task/Action/TaskCreateUseCaseTest::testCreatesChildTaskWithParentOwnedByAnotherUser`

#### Scenario: Пустое имя
- **GIVEN** в запросе `name` отсутствует или пуст
- **WHEN** `POST /api/tasks`
- **THEN** `400 VALIDATION_ERROR`, задача не создана
- **Covers:** `tests/Integration/Task/TaskControllerTest::testCreateTaskRejectsEmptyName`

#### Scenario: Слишком длинное имя
- **GIVEN** `name` длиннее 255 символов
- **WHEN** `POST /api/tasks`
- **THEN** `422 VALIDATION_ERROR`, задача не создана

### Requirement: Создание задачи в границах аккаунта
The API SHALL создавать задачу в текущем аккаунте с `ownerId` = текущий пользователь; `parentId` SHALL искаться только в текущем аккаунте: задача другого аккаунта или soft-deleted считается отсутствующей (`422 TASK_NOT_FOUND` — ссылка из тела).

#### Scenario: Родитель из другого аккаунта
- **GIVEN** `parentId` указывает на задачу другого аккаунта
- **WHEN** `POST /api/tasks` в текущем аккаунте
- **THEN** `422 TASK_NOT_FOUND`; задача не создана
- **Covers:** `tests/Integration/Task/TaskControllerTest::testCreateChildTaskWithParentFromAnotherAccountReturnsUnprocessableEntity`

## Notes

- Реализация: `parentId` ищется в текущем аккаунте и лочится `FOR KEY SHARE` внутри транзакции; задача другого аккаунта или soft-deleted не находится (`422 TASK_NOT_FOUND` — ссылка из тела); параллельное удаление родителя сериализуется локом.
- Состав задачи в ответе — в [tasks](../spec.md); правила доступа — в [access](../access/spec.md).
- Источники: `api/src/Presentation/Controller/Task/TaskController.php`, `api/src/Application/UseCase/Task/Action/TaskCreateUseCase.php`, `api/tests/Integration/Task/TaskControllerTest.php`.
