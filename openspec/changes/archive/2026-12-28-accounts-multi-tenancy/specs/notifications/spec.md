# Notifications Spec Delta

## MODIFIED Requirements

### Requirement: Каталог настроек по умолчанию
API SHALL фиксировать настройки при появлении участия пользователя в аккаунте (регистрация с `accountName`, создание аккаунта, добавление участника): для каждой пары пользователь+аккаунт создаётся снимок дефолтов всех настраиваемых типов (`user_updated` включён, каналы `email` и `sms`); настройки одного аккаунта не влияют на другой; отсутствующий в снимке тип получает дефолт каталога.

#### Scenario: Дефолт без переопределения
- **GIVEN** пользователь не менял настройки `user_updated` в аккаунте
- **WHEN** запрошены настройки уведомлений этого аккаунта
- **THEN** `user_updated` — включён, каналы `[email, sms]`
- **Covers:** `tests/Integration/Notification/NotificationPreferenceControllerTest::testGetPreferencesReturnsOk`

#### Scenario: Снимок настроек при регистрации
- **GIVEN** пользователь зарегистрирован с `accountName`
- **WHEN** запрошены настройки уведомлений этого аккаунта
- **THEN** `user_updated` — включён, каналы `[email, sms]`; сохранённый снимок содержит все настраиваемые типы каталога
- **Covers:** `testGetPreferencesReturnsOk`, `UserRegisterUseCaseTest::testRegistersWithAccount`

#### Scenario: Тип отсутствует в сохранённом снимке
- **GIVEN** сохранённый снимок настроек пары пользователь+аккаунт не содержит тип `user_updated` (тип добавлен после регистрации)
- **WHEN** запрошены настройки уведомлений
- **THEN** `user_updated` — включён, каналы `[email, sms]`
- **Covers:** `NotificationQueryUseCaseTest::testReturnsCatalogDefaultWhenTypeMissingFromSnapshot`

#### Scenario: Неизвестный тип в снимке игнорируется
- **GIVEN** сохранённый снимок содержит ключ типа, которого больше нет в каталоге
- **WHEN** запрошены настройки уведомлений
- **THEN** `200`, в каталоге только настраиваемые типы; неизвестный ключ не возвращается
- **Covers:** `NotificationQueryUseCaseTest::testIgnoresUnknownStoredTypes`

#### Scenario: Сохранённое значение важнее дефолта
- **GIVEN** пользователь сохранил для `user_updated` значение `enabled = false`, каналы `[email]`
- **WHEN** запрошены настройки уведомлений
- **THEN** возвращается сохранённое значение, а не дефолт каталога
- **Covers:** `NotificationUpdateUseCaseTest::testUpdatesPreferences`, `NotificationQueryUseCaseTest::testReturnsPreferences`

#### Scenario: Снимок настроек при добавлении в аккаунт
- **GIVEN** существующий пользователь добавлен участником в аккаунт
- **WHEN** запрошены его настройки уведомлений в этом аккаунте
- **THEN** `user_updated` — включён, каналы `[email, sms]`; настройки в других его аккаунтах не затронуты
- **Covers:** `tests/Application/UseCase/Account/Action/AccountMemberAddUseCaseTest::testCreatesDefaultPreferences`
