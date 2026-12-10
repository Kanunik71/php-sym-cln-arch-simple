# Spec Delta

## MODIFIED Requirements

### Requirement: Транзакционные типы не настраиваются

The API SHALL отклонять `PUT` с транзакционным типом (`user_registered`) кодом `422 VALIDATION_ERROR`.

#### Scenario: Попытка настроить user_registered

- **GIVEN** запрос содержит `user_registered`
- **WHEN** `PUT /api/users/me/notification-preferences`
- **THEN** `422 VALIDATION_ERROR`
- **Covers:** `testUpdatePreferencesRejectsTransactionalType`, `NotificationUpdateServiceTest::testThrowsWhenTypeIsTransactional`
