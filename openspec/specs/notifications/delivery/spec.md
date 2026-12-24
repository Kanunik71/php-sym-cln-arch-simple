# Notifications Delivery Specification

## Purpose

Отправка уведомлений по событиям: транзакционная отправка и оп-ин отправка с учётом настроек.

## Requirements

### Requirement: Транзакционная отправка
The API SHALL по событию `UserRegisteredEvent` (публикуется после регистрации) отправлять email `user_registered` **независимо от настроек** — обработчик вызывает отправку уведомления.

#### Scenario: Письмо после регистрации
- **GIVEN** успешная регистрация
- **WHEN** worker обрабатывает `UserRegisteredEvent`
- **THEN** email-уведомление отправлено
- **Covers:** `NotificationServiceTest::testUserRegisteredAlwaysSendsEmail`, `tests/Infrastructure/Messaging/User/Handler/UserMessageHandlerTest::testRegisteredHandlerSendsTransactionalEmail`

#### Scenario: Повторная доставка события
- **GIVEN** обработчик уже отправлял уведомление по этому событию
- **WHEN** событие доставляется повторно
- **THEN** уведомление отправляется снова — обработчик не дедуплицирует
- **Covers:** `tests/Infrastructure/Messaging/User/Handler/UserMessageHandlerTest::testRepeatedDeliverySendsAgain`

### Requirement: Оп-ин отправка с уважением настроек и телефона
The API SHALL по событию `UserUpdatedEvent` (публикуется после успешного `PUT` профиля) отправлять уведомление `user_updated` по эффективным настройкам: `enabled=false` → ничего; каналы берутся из сохранённого снимка настроек, а для типа, отсутствующего в снимке, — из дефолта каталога; SMS опускается при отсутствии телефона (warning в лог), email остаётся. При `DELETE` аккаунта событие не публикуется.

#### Scenario: Отправка с телефоном
- **GIVEN** `user_updated` включён, у пользователя есть телефон
- **WHEN** обработан `UserUpdatedEvent`
- **THEN** отправлены email и SMS
- **Covers:** `testUserUpdatedSendsSmsWhenPhonePresent`, `tests/Infrastructure/Messaging/User/Handler/UserMessageHandlerTest::testUpdatedHandlerSendsNotification`

#### Scenario: Тип отключён
- **GIVEN** для `user_updated` задан `enabled=false`
- **WHEN** обработан `UserUpdatedEvent`
- **THEN** уведомление не отправлено
- **Covers:** `tests/Infrastructure/Messaging/User/Handler/UserMessageHandlerTest::testUpdatedHandlerSkipsNotificationWhenTypeDisabled`

#### Scenario: Без телефона
- **GIVEN** телефона нет
- **WHEN** обработан `UserUpdatedEvent` (тип включён)
- **THEN** только email; SMS пропущен с warning в логах
- **Covers:** `testUserUpdatedRespectsPreferencesAndSkipsSmsWithoutPhone`

#### Scenario: Тип отсутствует в снимке
- **GIVEN** сохранённый снимок настроек не содержит `user_updated` (тип добавлен после регистрации), у пользователя есть телефон
- **WHEN** обработан `UserUpdatedEvent`
- **THEN** отправлены email и SMS по дефолту каталога
- **Covers:** `NotificationServiceTest::testUserUpdatedUsesCatalogDefaultWhenKeyMissing`

### Requirement: Нарушение инварианта снимка при оп-ин отправке
The API SHALL при обработке `UserUpdatedEvent` для существующего пользователя без строки настроек не отправлять уведомление и завершаться ошибкой `NOTIFICATION_PREFERENCES_NOT_FOUND` (обработчик падает — retry/failed по [async](../../async/spec.md)); пустой снимок `{}` валиден и даёт дефолты каталога. Транзакционный `user_registered` отправляется всегда и снимок не читает.

#### Scenario: Снимок настроек отсутствует
- **GIVEN** пользователь существует, но строки настроек у него нет
- **WHEN** обработан `UserUpdatedEvent`
- **THEN** уведомление не отправлено, обработчик завершается ошибкой `NOTIFICATION_PREFERENCES_NOT_FOUND`
- **Covers:** `NotificationServiceTest::testThrowsWhenSnapshotMissing`

#### Scenario: Транзакционная отправка без снимка
- **GIVEN** пользователь существует, но строки настроек у него нет
- **WHEN** обработан `UserRegisteredEvent`
- **THEN** email-уведомление `user_registered` отправлено
- **Covers:** `NotificationServiceTest::testUserRegisteredAlwaysSendsEmail`

## Notes

- Типы, каналы и каталог дефолтов — в [notifications](../spec.md); настройки пользователя — в [preferences](../preferences/spec.md); асинхронность и retry — в [async](../../async/spec.md).
- Реализация: эффективные настройки — `NotificationPreferenceRepositoryInterface::findByOwnerId` + `NotificationPreferencesModel::preferenceFor($type)` (сохранённый ключ важнее дефолта каталога; отсутствующий/удалённый ключ — дефолт каталога/игнор; пустой снимок `{}` валиден); для transactional `user_registered` снимок не читается — email отправляется всегда. Нет строки настроек у существующего пользователя — `NotificationPreferencesNotFoundException::afterGet` (`NOTIFICATION_PREFERENCES_NOT_FOUND`), обработчик падает и сообщение уходит в retry/failed по `async`; битая форма снимка — `LogicException` (`500`).
- Реализация: SMS отправляется заглушкой — сообщение пишется в лог вместо вызова провайдера.
- Реализация: письма отправляются в HTML без text-альтернативы.
- Источники: `api/src/Application/Service/Notification/Lifecycle/NotificationService.php`, `api/src/Application/Model/Notification/**`, `api/src/Application/Exception/Notification/**`, `api/src/Infrastructure/Messaging/User/Handler/UserRegisteredMessageHandler.php`, `api/src/Infrastructure/Messaging/User/Handler/UserUpdatedMessageHandler.php`, `api/tests/Application/Service/Notification/Lifecycle/NotificationServiceTest.php`, `api/tests/Infrastructure/Messaging/User/Handler/UserMessageHandlerTest.php`.
