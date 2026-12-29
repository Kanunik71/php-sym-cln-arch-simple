# Task Groups Recalculate Spec Delta

## MODIFIED Requirements

### Requirement: Консольный пересчёт
The API SHALL предоставлять `app:task-groups:recalculate <id> --account-id=<uuid>` для принудительного пересчёта группы в указанном аккаунте (в scheduler не зарегистрирована); группа ищется в пределах указанного аккаунта, отсутствие/невалидный `--account-id` — ошибка ввода, группа не найдена — `WARNING` и `FAILURE`.

#### Scenario: Ручной пересчёт
- **GIVEN** id группы и `--account-id` аккаунта группы
- **WHEN** `app:task-groups:recalculate <id> --account-id=<uuid>`
- **THEN** статус группы пересчитан и сохранён при изменении
- **Covers:** `TaskGroupRecalculateUseCase::execute`

#### Scenario: Группа другого аккаунта
- **GIVEN** группа существует в другом аккаунте
- **WHEN** `app:task-groups:recalculate <id> --account-id=<other>`
- **THEN** группа не найдена: `WARNING` в канал `command`, `FAILURE`, статус не изменён
