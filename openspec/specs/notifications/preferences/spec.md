# Notifications Preferences Specification

## Purpose

Чтение и обновление настроек уведомлений пары пользователь+текущий аккаунт: `GET` и `PUT /api/users/me/notification-preferences`.

## Requirements

### Requirement: Чтение настроек
The API SHALL возвращать `GET /api/users/me/notification-preferences` как каталог типов с учётом сохранённого снимка настроек пользователя; тип, отсутствующий в снимке, получает дефолт каталога (`user_updated` включён, каналы email и sms).

#### Scenario: Чтение настроек
- **GIVEN** пользователь сохранённых настроек не менял
- **WHEN** `GET /api/users/me/notification-preferences`
- **THEN** `200`, каталог; `user_updated` — enabled, `[email, sms]`
- **Covers:** `tests/Integration/Notification/NotificationPreferenceControllerTest::testGetPreferencesReturnsOk`

### Requirement: Обновление переопределений
The API SHALL принимать `PUT /api/users/me/notification-preferences` (`preferences[]`: `type`, `enabled`, `channels` ⊆ `{email, sms}`, пустой список каналов допустим), обновляя только присланные пункты сохранённого снимка и дозаполняя отсутствующие типы дефолтами каталога; строку БД не создаёт, неприсланные пункты каталога не меняются. Ответ — каталог (`{type, enabled, channels}`; `id`/`ownerId` не возвращаются). Повтор типа в запросе не отклоняется — применяется последнее вхождение.

#### Scenario: Обновление переопределения
- **GIVEN** пользователь присылает `{"preferences":[{"type":"user_updated","enabled":false,"channels":["email"]}]}`
- **WHEN** `PUT /api/users/me/notification-preferences`
- **THEN** `200`, настройка сохранена; при отключённом типе отправок не будет
- **Covers:** `testUpdatePreferencesReturnsOk`, `NotificationUpdateUseCaseTest::testUpdatesPreferences`

#### Scenario: Создание строки при отсутствии
- **GIVEN** снимок настроек не содержит `user_updated` (тип добавлен после регистрации)
- **WHEN** `PUT` с `user_updated`
- **THEN** `200`, значение типа сохранено в снимке (новая строка БД не создаётся); остальные отсутствующие настраиваемые типы каталога дозаполнены дефолтами
- **Covers:** `NotificationUpdateUseCaseTest::testFillsMissingTypesWithCatalogDefaults`

#### Scenario: Неприсланные типы не меняются
- **GIVEN** у пользователя сохранено `user_updated` с `enabled = false`, каналы `[email]`
- **WHEN** `PUT` с пустым `preferences: []`
- **THEN** `200`, `user_updated` остаётся `enabled = false`, каналы `[email]`
- **Covers:** `NotificationUpdateUseCaseTest::testKeepsUnsentPreferences`

#### Scenario: Повтор типа в запросе
- **GIVEN** запрос содержит два пункта с одним и тем же `type`
- **WHEN** `PUT /api/users/me/notification-preferences`
- **THEN** `200`, сохранено значение последнего пункта; в ответе тип присутствует один раз
- **Covers:** `tests/Application/UseCase/Notification/Action/NotificationUpdateUseCaseTest::testAppliesLastEntryWhenTypeRepeats`

### Requirement: Транзакционные типы не настраиваются
The API SHALL отклонять `PUT` с транзакционным типом (`user_registered`) кодом `422 VALIDATION_ERROR`.

#### Scenario: Попытка настроить user_registered
- **GIVEN** запрос содержит `user_registered`
- **WHEN** `PUT /api/users/me/notification-preferences`
- **THEN** `422 VALIDATION_ERROR`
- **Covers:** `testUpdatePreferencesRejectsTransactionalType`, `NotificationUpdateUseCaseTest::testThrowsWhenTypeIsTransactional`

### Requirement: Нормализация каналов настроек
The API SHALL возвращать `channels` в ответе `GET`/`PUT /api/users/me/notification-preferences` без дублей в фиксированном порядке `email`, `sms` независимо от порядка и повторов во входном списке.

#### Scenario: Повтор и порядок каналов
- **GIVEN** клиент присылает `channels: ["sms", "email", "sms"]`
- **WHEN** `PUT /api/users/me/notification-preferences`
- **THEN** `200`, в ответе `channels` — `["email", "sms"]`
- **Covers:** `NotificationUpdateUseCaseTest::testNormalizesChannels`

### Requirement: Нарушение инварианта снимка настроек
The API SHALL отвечать `500` при отсутствии строки настроек у существующего пользователя (`codeId = NOTIFICATION_PREFERENCES_NOT_FOUND`; в prod `codeId = VALIDATION_ERROR` по [errors](../../errors/spec.md)) и при снимке, не соответствующем формату (`500`, в prod `codeId = VALIDATION_ERROR`); пустой снимок `{}` валиден и даёт дефолты каталога.

#### Scenario: Отсутствует строка настроек при чтении
- **GIVEN** у существующего пользователя нет строки настроек
- **WHEN** `GET /api/users/me/notification-preferences`
- **THEN** `500` (в debug `codeId = NOTIFICATION_PREFERENCES_NOT_FOUND`, в prod `codeId = VALIDATION_ERROR`)
- **Covers:** `NotificationQueryUseCaseTest::testThrowsWhenSnapshotMissing`, `tests/Integration/Notification/NotificationPreferenceControllerTest::testGetPreferencesReturnsInternalErrorWhenSnapshotMissing`

#### Scenario: Отсутствует строка настроек при обновлении
- **GIVEN** у существующего пользователя нет строки настроек
- **WHEN** `PUT /api/users/me/notification-preferences`
- **THEN** `500` (в debug `codeId = NOTIFICATION_PREFERENCES_NOT_FOUND`), строка не создаётся
- **Covers:** `NotificationUpdateUseCaseTest::testThrowsWhenSnapshotMissing`

#### Scenario: Некорректная форма снимка
- **GIVEN** сохранённый снимок не соответствует формату (например, `enabled` не булево или неизвестный канал)
- **WHEN** `GET /api/users/me/notification-preferences`
- **THEN** `500` (в prod `codeId = VALIDATION_ERROR`)
- **Covers:** `NotificationQueryUseCaseTest::testThrowsOnMalformedSnapshot`

#### Scenario: Пустой снимок валиден
- **GIVEN** сохранённый снимок настроек — `{}`
- **WHEN** `GET /api/users/me/notification-preferences`
- **THEN** `200`, `user_updated` — включён, каналы `[email, sms]`
- **Covers:** `NotificationQueryUseCaseTest::testReturnsCatalogDefaultWhenTypeMissingFromSnapshot`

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

## Notes

- Типы, каналы и каталог дефолтов — в [notifications](../spec.md); отправка — в [delivery](../delivery/spec.md).
- Реализация: ключ снимка — `(user_id, account_id)` (`UserNotificationPreferencesEntity`, unique); `GET` читает `NotificationPreferenceRepositoryInterface::findByOwnerId($currentUserId, $accountId)` и отдаёт `NotificationPreferencesModel::resolved()` — сохранённые значения поверх дефолтов каталога; пустой снимок `{}` валиден. Нет строки у участника аккаунта — `NotificationPreferencesNotFoundException::afterGet` (`500`, `NOTIFICATION_PREFERENCES_NOT_FOUND`; в prod маскируется в `VALIDATION_ERROR`); снимок не по формату — `LogicException` (`500`).
- Реализация: `PUT` в одной транзакции (`TransactionManagerInterface::run`) вызывает `merge($currentUserId, $accountId, defaults, updates)` — одну raw-SQL инструкцию `UPDATE … SET preferences = (CAST(:defaults AS jsonb) || preferences) || CAST(:updates AS jsonb), updated_at = :now WHERE user_id = :ownerId AND account_id = :accountId RETURNING id`; строка БД не создаётся (`merge() === null` → `NOTIFICATION_PREFERENCES_NOT_FOUND`), поля `preferences[]` валидируются `UpdateNotificationPreferencesPolicy` (transactional-тип → `422 VALIDATION_ERROR`), повтор типа — последнее вхождение. Каналы нормализуются в `NotificationPreferenceModel` (без дублей, `email → sms`). При удалении участника/аккаунта/пользователя строки удаляются hard delete через `deleteByOwnerIdAndAccountId`/`deleteAllForAccount`/`deleteAllForUser`.
- Источники: `api/src/Presentation/Controller/Notification/NotificationPreferenceController.php`, `api/src/Application/UseCase/Notification/Action/NotificationUpdateUseCase.php`, `api/src/Application/UseCase/Notification/Query/NotificationQueryUseCase.php`, `api/src/Application/Model/Notification/**`, `api/src/Application/Policy/Notification/UpdateNotificationPreferencesPolicy.php`, `api/src/Application/Service/Notification/Lifecycle/NotificationPreferenceLifecycleService.php`, `api/src/Infrastructure/Persistence/Doctrine/Repository/DoctrineNotificationPreferenceRepository.php`, `api/tests/Integration/Notification/NotificationPreferenceControllerTest.php`.
