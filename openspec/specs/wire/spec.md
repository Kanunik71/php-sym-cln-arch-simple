# Wire Specification

## Purpose

Формат полей в wire-контракте, общий для всех доменов: идентификаторы и даты. Состав объектов по доменам — в их спеках ([users](../users/spec.md), [tasks](../tasks/spec.md), [assets](../assets/spec.md), [files](../files/spec.md), [task-groups](../task-groups/spec.md)).

## Requirements

### Requirement: Идентификаторы и даты

The API SHALL использовать UUID v7 как идентификаторы (в JSON — строка в каноническом виде, 36 символов с дефисами) и отдавать все даты в формате `DateTimeInterface::ATOM`.

#### Scenario: Форматы полей

- **GIVEN** любой ответ с объектами
- **WHEN** клиент читает `id` и дату
- **THEN** `id` — UUID-строка (36 символов, hex и дефисы), дата — ATOM (ISO-8601 с часами, минутами и секундами)

### Requirement: Нормализация `uuid[]`

The API SHALL тихо нормализовать любой входной список `uuid[]`: дубликаты отбрасываются без ошибки, порядок первых вхождений сохраняется. Нормализация выполняется в конструкторе модели (`ArrayUtils::uniquePreservingOrder`), поэтому Application и сервисы никогда не видят дубликатов; повторяющийся id в `taskIds`, `imageFileIds` и любых будущих `uuid[]` не является ошибкой `400`. Ошибкой `400` остаётся только неверный формат элемента (не UUID, не массив).

#### Scenario: Дубликаты в `uuid[]`

- **GIVEN** запрос с `taskIds` или `imageFileIds`, где один id повторяется
- **WHEN** модель разбирается из JSON или создаётся конструктором
- **THEN** поле содержит уникальные id в порядке первого вхождения; `400` не возвращается

## Notes

- В БД идентификаторы хранятся как `BINARY(16)`; наружу отдаются только строкой — см. `api/src/Infrastructure/Persistence/Doctrine/Utils/DoctrineUuidUtils.php`.
- Денежные значения — свойство домена [assets](../assets/spec.md) (`NUMERIC(10,2)`, неотрицательные, ≤ 2 знаков).
- Request-модели могут хранить поля с инвариантом как VO (`MoneyVo`, `EmailVo`, `PhoneVo`) — инвариант проверяется при разборе модели (`fromArray`) до транзакции; VO не сериализуется наружу, `toArray` отдаёт скаляр wire-формата.
- Наружу отдаются только `*ViewModel`/`*PageModel`; правила архитектуры — `api/AGENTS.md`, `api/src/Application/AGENTS.md`.
- Источники: `api/src/Shared/Utils/**` (`UidUtils`, `DateUtils`), `api/config/packages/**`.
