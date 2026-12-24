# Spec Delta

## MODIFIED Requirements

### Requirement: Каталог настроек по умолчанию
API SHALL фиксировать настройки при регистрации как снимок дефолтов всех настраиваемых типов (`user_updated` — включён, каналы `email` и `sms`); изменение дефолта в коде не меняет сохранённые значения, а тип, отсутствующий в снимке (добавлен после регистрации), получает дефолт каталога; неизвестные (удалённые) ключи игнорируются. `user_registered` — транзакционный, не настраивается, каналы `email`.

#### Scenario: Дефолт без переопределения
- **GIVEN** пользователь не менял настройки `user_updated`
- **WHEN** запрошены настройки уведомлений
- **THEN** `user_updated` — включён, каналы `[email, sms]`
- **Covers:** `tests/Integration/Notification/NotificationPreferenceControllerTest::testGetPreferencesReturnsOk`

#### Scenario: Снимок настроек при регистрации
- **GIVEN** пользователь зарегистрирован
- **WHEN** запрошены настройки уведомлений
- **THEN** `user_updated` — включён, каналы `[email, sms]`; сохранённый снимок содержит все настраиваемые типы каталога
- **Covers:** `testGetPreferencesReturnsOk`, `UserRegisterUseCaseTest::testRegistersNewUser`

#### Scenario: Тип отсутствует в сохранённом снимке
- **GIVEN** сохранённый снимок настроек пользователя не содержит тип `user_updated` (тип добавлен после регистрации)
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
- **THEN** возвращается сохранённое значение, а не дефолт каталога `enabled = true`, каналы `[email, sms]`
- **Covers:** `NotificationUpdateUseCaseTest::testUpdatesPreferences`, `NotificationQueryUseCaseTest::testReturnsPreferences`
