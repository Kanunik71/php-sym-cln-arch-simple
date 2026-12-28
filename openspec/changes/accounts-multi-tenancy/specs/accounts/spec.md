# Accounts Specification

## Purpose

Домен аккаунтов (рабочих пространств): поля и валидация аккаунта. Поведение разложено по use-case'ам на подразделы: [list](list/spec.md), [create](create/spec.md), [update](update/spec.md), [delete](delete/spec.md), [members](members/spec.md).

## ADDED Requirements

### Requirement: Поля аккаунта
The API SHALL хранить аккаунт с наблюдаемыми полями: `id` (uuid, 36 симв., UUID v7), `name` (string, trim, непустой, ≤255), `ownerId` (uuid владельца), `createdAt`/`updatedAt` (date-time ATOM). Удалённый аккаунт скрыт из API (`deletedAt` наружу не отдаётся); уникальность `name` не проверяется.

#### Scenario: Формат полей аккаунта
- **GIVEN** существует аккаунт
- **WHEN** проверяются его поля
- **THEN** `id` — UUID v7, `name` — непустая строка ≤255, `ownerId` — uuid владельца, `createdAt`/`updatedAt` — ATOM; `deletedAt` в ответе отсутствует

#### Scenario: Невалидное имя аккаунта
- **GIVEN** запрос на создание или переименование аккаунта
- **WHEN** `name` пустой после trim или длиннее 255 символов
- **THEN** `422 VALIDATION_ERROR`; аккаунт не создан/не изменён

#### Scenario: Имя не передан или не строка
- **GIVEN** в запросе отсутствует `name` (или `null`, не строка)
- **WHEN** создание или переименование аккаунта
- **THEN** `400 VALIDATION_ERROR`; аккаунт не создан/не изменён
