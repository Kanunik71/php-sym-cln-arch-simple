# Tasks Status Spec Delta

## ADDED Requirements

### Requirement: Назначение участника в границах аккаунта
The API SHALL при смене статуса на `Active` с `userId` проверять, что пользователь состоит участником текущего аккаунта; пользователь другого аккаунта или не-участник SHALL давать `422 USER_NOT_FOUND` (ссылка из тела). Задача другого аккаунта — `404 TASK_NOT_FOUND`.

#### Scenario: Назначение не-участника аккаунта
- **GIVEN** `userId` — пользователь другого аккаунта (или не состоит в текущем аккаунте)
- **WHEN** `PATCH /api/tasks/{id}/status` с `status=Active` и этим `userId`
- **THEN** `422 USER_NOT_FOUND`; участник задачи не добавлен

#### Scenario: Задача другого аккаунта
- **GIVEN** задача принадлежит другому аккаунту
- **WHEN** `PATCH /api/tasks/{id}/status`
- **THEN** `404 TASK_NOT_FOUND`
