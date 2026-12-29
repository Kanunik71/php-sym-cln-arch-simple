# Task Groups Specification

## Purpose

Домен групп задач: создание группы, привязка и отвязка задач, вычисление статуса по составу, права на изменение, сводка, удаление, консольный пересчёт. Поведение разложено по use-case'ам на подразделы: [create](create/spec.md), [status](status/spec.md), [bind](bind/spec.md), [access](access/spec.md), [summary](summary/spec.md), [delete](delete/spec.md), [recalculate](recalculate/spec.md).

## Requirements

### Requirement: Поля группы задач
The API SHALL хранить группу задач со следующими наблюдаемыми полями:

- `id` — uuid, 36 симв., уникальный
- `ownerId` — uuid владельца
- `name` — string ≤255, обязателен
- `status` — `Initial` | `InProgress` | `Completed`
- `createdAt` — date-time ATOM

#### Scenario: Формат идентификационных полей
- **GIVEN** существует группа
- **WHEN** проверяются её идентификационные поля
- **THEN** `id` — 36-символьный UUID v7, `ownerId` — идентификатор создателя, `status` — одно из трёх значений

### Requirement: Состав группы в ответе
The API SHALL возвращать группу в JSON-объекте с полями: `id` (uuid-строка), `ownerId` (uuid-строка), `name` (string), `status` (одно из `Initial`/`InProgress`/`Completed`), `createdAt` (date-time ATOM).

#### Scenario: Форма группы в ответе
- **GIVEN** существует группа
- **WHEN** клиент читает группу
- **THEN** JSON содержит поля `id`, `ownerId`, `name`, `status`, `createdAt`

## Notes

- `TaskGroupStatusEnum`: `Initial`, `InProgress`, `Completed` (события `TaskGroupStatusChangedEvent` больше нет).
- Mutex пересчёта (`symfony/lock`): ресурс `task_group_recalc.task.{taskId}` либо `task_group_recalc.groups.{sha256(sorted ids)}`, TTL 120 с, продлевается перед каждым батчем и снимается в `finally`; при занятом мьютексе пересчёт пропускается.
- Account-scoped use case/порты получают `$accountId`: lookup/мутации/локи идут по `(id, accountId)`, группы другого аккаунта/soft-deleted — `TASK_GROUP_NOT_FOUND` (404), задачи другого аккаунта — `TASK_NOT_FOUND` (404 из маршрута / 422 из `taskIds` тела); кэш сводки — `task_group.summaries.{accountId}`.
- `codeId`: `VALIDATION_ERROR` (400 — разбор, 422 — нарушение правила), `UNAUTHORIZED_TASK_ACCESS` (403 — задача из маршрута; 422 — `taskIds` из тела), `UNAUTHORIZED_TASK_GROUP_ACCESS` (403), `TASK_NOT_FOUND`/`TASK_GROUP_NOT_FOUND` (404 — ресурс из маршрута; 422 — `taskIds` из тела).
- Источники: `api/src/Presentation/Controller/TaskGroup/**`, `api/src/Presentation/Controller/Task/TaskTaskGroupController.php`, `api/src/Application/UseCase/TaskGroup/**`, `api/src/Application/Service/TaskGroup/**`, `api/src/Application/Policy/TaskGroup/TaskGroupAccessPolicy.php`, `api/src/Infrastructure/Messaging/TaskGroup/Handler/**`.
