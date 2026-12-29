# Notifications Delivery Specification

## Purpose

Отправка уведомлений по событиям: транзакционная отправка и оп-ин отправка с учётом настроек пары пользователь+аккаунт.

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
The API SHALL по событию `UserUpdatedEvent` (публикуется после `PUT` профиля и содержит `accountId` текущего запроса) отправлять `user_updated` по эффективным настройкам пары пользователь+`accountId` события: `enabled=false` → ничего; каналы из снимка пары, отсутствующий тип — дефолт каталога; SMS опускается без телефона (warning), email остаётся. При `DELETE` профиля событие не публикуется.

#### Scenario: Отправка с телефоном
- **GIVEN** `user_updated` включён в аккаунте события, у пользователя есть телефон
- **WHEN** обработан `UserUpdatedEvent` с этим `accountId`
- **THEN** отправлены email и SMS
- **Covers:** `testUserUpdatedSendsSmsWhenPhonePresent`, `tests/Infrastructure/Messaging/User/Handler/UserMessageHandlerTest::testUpdatedHandlerSendsNotification`

#### Scenario: Тип отключён
- **GIVEN** для `user_updated` пары пользователь+аккаунт события задан `enabled=false`
- **WHEN** обработан `UserUpdatedEvent`
- **THEN** уведомление не отправлено
- **Covers:** `tests/Infrastructure/Messaging/User/Handler/UserMessageHandlerTest::testUpdatedHandlerSkipsNotificationWhenTypeDisabled`

#### Scenario: Без телефона
- **GIVEN** телефона нет
- **WHEN** обработан `UserUpdatedEvent` (тип включён)
- **THEN** только email; SMS пропущен с warning в логах
- **Covers:** `testUserUpdatedRespectsPreferencesAndSkipsSmsWithoutPhone`

#### Scenario: Тип отсутствует в снимке
- **GIVEN** сохранённый снимок настроек пары не содержит `user_updated`, у пользователя есть телефон
- **WHEN** обработан `UserUpdatedEvent`
- **THEN** отправлены email и SMS по дефолту каталога
- **Covers:** `NotificationServiceTest::testUserUpdatedUsesCatalogDefaultWhenKeyMissing`

#### Scenario: Настройки другого аккаунта не влияют
- **GIVEN** `user_updated` отключён в аккаунте A и включён в аккаунте B
- **WHEN** обработан `UserUpdatedEvent` с `accountId = B`
- **THEN** уведомление отправлено по настройкам пары пользователь+B
- **Covers:** `tests/Infrastructure/Messaging/User/Handler/UserMessageHandlerTest::testUpdatedHandlerUsesEventAccountPreferences`

### Requirement: Нарушение инварианта снимка при оп-ин отправке
The API SHALL при обработке `UserUpdatedEvent` для пары пользователь+`accountId` события без строки настроек (или если активный пользователь больше не участник аккаунта) не отправлять уведомление и падать с `NOTIFICATION_PREFERENCES_NOT_FOUND` (retry/failed по [async](../../async/spec.md)); если пользователь soft-deleted/удалён — тихий skip (успешно, без retry); пустой снимок `{}` валиден и даёт дефолты каталога. Транзакционный `user_registered` отправляется всегда и снимок не читает.

#### Scenario: Снимок настроек отсутствует
- **GIVEN** пользователь — участник аккаунта, но строки настроек пары нет
- **WHEN** обработан `UserUpdatedEvent` с этим `accountId`
- **THEN** уведомление не отправлено, обработчик завершается ошибкой `NOTIFICATION_PREFERENCES_NOT_FOUND`
- **Covers:** `NotificationServiceTest::testThrowsWhenSnapshotMissing`

#### Scenario: Транзакционная отправка без снимка
- **GIVEN** пользователь существует, но строки настроек у него нет
- **WHEN** обработан `UserRegisteredEvent`
- **THEN** email-уведомление `user_registered` отправлено
- **Covers:** `NotificationServiceTest::testUserRegisteredAlwaysSendsEmail`

#### Scenario: Участник удалён из аккаунта до обработки
- **GIVEN** пользователь обновил профиль под аккаунтом A и был удалён из A до обработки события
- **WHEN** обработан `UserUpdatedEvent` с `accountId = A`
- **THEN** настройки пары отсутствуют: уведомление не отправлено, ошибка `NOTIFICATION_PREFERENCES_NOT_FOUND`, сообщение уходит в retry/failed

#### Scenario: Пользователь удалён до обработки
- **GIVEN** пользователь обновил профиль под аккаунтом A и удалил профиль до обработки события
- **WHEN** обработан `UserUpdatedEvent` с `accountId = A`
- **THEN** уведомление не отправляется, обработчик завершается успешно (skip); retry/failed нет
- **Covers:** `tests/Infrastructure/Messaging/User/Handler/UserMessageHandlerTest::testUpdatedHandlerSkipsDeletedUser`

## Notes

- Типы, каналы и каталог дефолтов — в [notifications](../spec.md); настройки пары пользователь+аккаунт — в [preferences](../preferences/spec.md); асинхронность и retry — в [async](../../async/spec.md).
- Реализация: `NotificationService::notify($userId, $type, ?$accountId)` для нетранзакционного типа проверяет активное участие пользователя в аккаунте события и берёт `NotificationPreferenceRepositoryInterface::findByOwnerId($userId, $accountId)` + `NotificationPreferencesModel::preferenceFor($type)` (сохранённый ключ важнее дефолта каталога; отсутствующий/удалённый ключ — дефолт каталога/игнор; пустой снимок `{}` валиден); если пользователь не найден (soft-deleted/удалён) — тихий skip с логом и успешный обработчик; для transactional `user_registered` снимок не читается — email отправляется всегда (accountId может быть null). Нет строки/пользователь больше не участник — `NotificationPreferencesNotFoundException::afterGet` (`NOTIFICATION_PREFERENCES_NOT_FOUND`), обработчик падает и сообщение уходит в retry/failed по `async`; битая форма снимка — `LogicException` (`500`). SMS без телефона пропускается с warning.
- Реализация: SMS отправляется заглушкой — сообщение пишется в лог вместо вызова провайдера.
- Реализация: письма отправляются в HTML без text-альтернативы.
- Источники: `api/src/Application/Service/Notification/Lifecycle/NotificationService.php`, `api/src/Application/Model/Notification/**`, `api/src/Application/Exception/Notification/**`, `api/src/Infrastructure/Messaging/User/Handler/UserRegisteredMessageHandler.php`, `api/src/Infrastructure/Messaging/User/Handler/UserUpdatedMessageHandler.php`, `api/tests/Application/Service/Notification/Lifecycle/NotificationServiceTest.php`, `api/tests/Infrastructure/Messaging/User/Handler/UserMessageHandlerTest.php`.
