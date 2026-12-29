# Assets View Spec Delta

## ADDED Requirements

### Requirement: Ассеты текущего аккаунта
The API SHALL отдавать `GET /api/assets` только собственные ассеты пользователя в текущем аккаунте, `GET /api/assets/{id}` — только ассет текущего аккаунта (чужая или soft-deleted — `404 ASSET_NOT_FOUND`, далее проверка владельца `403 UNAUTHORIZED_ASSET_ACCESS`), `GET /api/tasks/{taskId}/assets` — ассеты задачи текущего аккаунта.

#### Scenario: Ассеты другого аккаунта не видны
- **GIVEN** у пользователя есть ассеты в двух аккаунтах
- **WHEN** `GET /api/assets` под одним аккаунтом
- **THEN** список содержит только ассеты этого аккаунта

#### Scenario: Ассет другого аккаунта по id
- **GIVEN** ассет принадлежит другому аккаунту
- **WHEN** `GET /api/assets/{id}`
- **THEN** `404 ASSET_NOT_FOUND`
