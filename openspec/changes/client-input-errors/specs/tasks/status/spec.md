# Spec Delta

## MODIFIED Requirements

### Requirement: Переходы статусов

The API SHALL допускать переходы `Initial→Active`, `Active→Canceled`, `Active→Finished` через `PATCH /api/tasks/{id}/status` и отклонять остальные (`409 INVALID_TASK_STATUS_TRANSITION`). Переход в `Active` требует `estimateTime`, в `Canceled` — непустой `cancelReason` (≤1000); `finishedDate`/`cancellationDate` ставит сервер; self-transition запрещён (`status=Initial` — `422`), отсутствие обязательного поля перехода — `422` с `codeId = VALIDATION_ERROR`.

#### Scenario: Активация и завершение

- **GIVEN** задача в `Initial`
- **WHEN** `PATCH /api/tasks/{id}/status` с `status=Active`, `estimateTime`, `userId`, затем `status=Finished`
- **THEN** `200`; при завершении выставлен `finishedDate`
- **Covers:** `TaskChangeStatusServiceTest::testActivateAndFinishTask`

#### Scenario: Недопустимый переход

- **GIVEN** задача в `Initial`
- **WHEN** `PATCH /api/tasks/{id}/status` с `status=Finished`
- **THEN** `409 INVALID_TASK_STATUS_TRANSITION`
- **Covers:** `testInvalidStatusTransitionReturnsConflict`, `TaskChangeStatusServiceTest::testInvalidStatusTransitionIsRejected`

#### Scenario: Отмена с причиной

- **GIVEN** задача в `Active`
- **WHEN** `PATCH /api/tasks/{id}/status` с `status=Canceled` и `cancelReason`
- **THEN** `200`, сохранены `cancelReason` и `cancellationDate`
- **Covers:** `testCancelRequiresReasonAndSetsDates`

#### Scenario: Отсутствует обязательное поле перехода

- **GIVEN** задача в `Initial`
- **WHEN** `PATCH /api/tasks/{id}/status` с `status=Active` без `estimateTime` (или `status=Canceled` без `cancelReason`)
- **THEN** `422` с `codeId = VALIDATION_ERROR`

### Requirement: Участники задачи

The API SHALL при переходе в `Active` с переданным `userId` добавлять пользователя в участники: новый участник создаётся со статусом `Active`, существующий переводится в `Active` принудительно; уникальность пары задача-пользователь соблюдается; создатель задачи в участники не добавляется. Несуществующий `userId` — `422 USER_NOT_FOUND` (ссылка из тела).

#### Scenario: Добавление участника

- **GIVEN** задача в `Initial`
- **WHEN** `PATCH /api/tasks/{id}/status` с `status=Active` и `userId`
- **THEN** пользователь добавлен в `users` со статусом `Active`

#### Scenario: Несуществующий участник

- **GIVEN** `userId` указывает на несуществующего пользователя
- **WHEN** `PATCH /api/tasks/{id}/status` с `status=Active`
- **THEN** `422 USER_NOT_FOUND`
- **Covers:** `tests/Integration/Task/TaskControllerTest::testChangeStatusWithUnknownAssigneeReturnsUnprocessableEntity`
