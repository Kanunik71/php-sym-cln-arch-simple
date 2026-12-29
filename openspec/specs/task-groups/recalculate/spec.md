# Task Groups Recalculate Specification

## Purpose

Принудительный пересчёт группы задач из консоли: команда, её аргументы и условие сохранения нового статуса.

## Requirements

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

## Notes

- Правила вычисления статуса и мьютекс пересчёта — в [status](../status/spec.md); планировщик — в [async](../../async/spec.md).
- Реализация: `--account-id` обязателен (UUID); группа ищется в границах аккаунта (`TaskGroupRepositoryInterface::findById($id, $accountId)`), пересчёт — `TaskGroupRecalculationUseCase::recalculateByGroupIds([$id], $accountId)`; отсутствующая/чужая группа даёт `WARNING` и `FAILURE`. Кеш сводки аккаунта инвалидируется пересчётом.
- Источники: `api/src/Presentation/Console/TaskGroup/RecalculateTaskGroupsConsole.php`, `api/src/Application/UseCase/TaskGroup/Action/TaskGroupRecalculateUseCase.php`, `api/src/Application/UseCase/TaskGroup/Action/TaskGroupRecalculationUseCase.php`.
