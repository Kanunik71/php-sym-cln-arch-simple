# Notifications Preferences Spec Delta

## ADDED Requirements

### Requirement: Настройки уведомлений принадлежат паре пользователь+аккаунт
The API SHALL выполнять `GET`/`PUT /api/users/me/notification-preferences` в контексте текущего аккаунта и читать/обновлять снимок пары текущий пользователь+текущий аккаунт; у пары одна строка настроек (unique `user_id`+`account_id`); настройки разных аккаунтов независимы; при удалении участника/аккаунта настройки пары удаляются.

#### Scenario: Настройки независимы между аккаунтами
- **GIVEN** пользователь состоит в аккаунтах A и B и отключил `user_updated` в аккаунте A
- **WHEN** он читает настройки в аккаунте B
- **THEN** `200`, `user_updated` в аккаунте B остаётся включённым с каналами `[email, sms]`

#### Scenario: Изменение в текущем аккаунте
- **GIVEN** пользователь под аккаунтом A
- **WHEN** `PUT /api/users/me/notification-preferences` с `{"preferences":[{"type":"user_updated","enabled":false,"channels":["email"]}]}`
- **THEN** `200`; изменены настройки только пары пользователь+A; настройки пары пользователь+B не изменены
- **Covers:** `tests/Integration/Notification/NotificationPreferenceControllerTest::testPreferencesAreScopedToCurrentAccount`

#### Scenario: Удалённый участник не имеет настроек
- **GIVEN** участник удалён из аккаунта
- **WHEN** проверяется строка настроек этой пары
- **THEN** строка удалена hard delete; бизнес-данные участника в аккаунте не затронуты

#### Scenario: Отсутствие строки у участника аккаунта
- **GIVEN** у существующего участника аккаунта нет строки настроек пары
- **WHEN** `GET` или `PUT /api/users/me/notification-preferences`
- **THEN** `500` (в debug `codeId = NOTIFICATION_PREFERENCES_NOT_FOUND`), строка не создаётся
