# Notifications Specification

## Purpose

Домен уведомлений: типы и каналы, каталог настроек по умолчанию, переопределения пользователя, транзакционная и оп-ин отправка. Поведение разложено по use-case'ам на подразделы: [preferences](preferences/spec.md), [delivery](delivery/spec.md).

## Requirements

### Requirement: Типы и каналы уведомлений
The API SHALL поддерживать типы уведомлений `user_registered` и `user_updated` и каналы `email` и `sms`; тип `user_registered` — транзакционный (отправляется всегда, не настраивается), тип `user_updated` — настраиваемый.

#### Scenario: Набор типов и каналов
- **GIVEN** клиент читает настройки уведомлений
- **WHEN** запрошен каталог
- **THEN** в каталоге присутствуют типы `user_registered` и `user_updated`; допустимые каналы — `email` и `sms`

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

## Notes

- Каталог дефолтов (`NotificationPreferenceModel::defaults()`/`defaultFor()`): `user_updated = {enabled: true, channels: [email, sms]}`; `user_registered` — transactional. Хранение — одна строка `user_notification_preferences` на пару пользователь+аккаунт (`id`, `user_id`, `account_id`, unique `(user_id, account_id)`, `preferences JSONB`, `created_at`, `updated_at`); `preferences` — JSON-объект `{"<type>": {"enabled": bool, "channels": [...]}}`, транзакционные типы не хранятся. Снимок создаётся в той же транзакции при появлении участия: регистрация с `accountName`, создание аккаунта, добавление участника (`NotificationPreferenceLifecycleService::createDefaults($ownerId, $accountId)` → `NotificationPreferencesModel::default`). Чтение и отправка: сохранённое значение важнее дефолта, отсутствующий ключ (тип добавлен после регистрации) получает дефолт каталога, пустой снимок `{}` валиден; неизвестные (удалённые) ключи игнорируются. Каналы канонизируются: без дублей, порядок `email → sms`. Изменение дефолта существующего типа сохранённые значения не меняет. Добавление типа — без бэкфилла существующих пар; при удалении типа ключ чистится миграцией `preferences - '<type>'`. `NotificationTypeEnum`: `user_registered`, `user_updated`; `NotificationChannelEnum`: `email`, `sms`.
- Отправка (`NotificationService::notify(userId, type, ?accountId)`): transactional → `[email]` без чтения снимка; иначе для активного участника пары берётся `findByOwnerId($userId, $accountId)` (нет строки или пользователь больше не участник → `NotificationPreferencesNotFoundException`, `codeId = NOTIFICATION_PREFERENCES_NOT_FOUND`, нарушение инварианта) и `preferenceFor(type)`; soft-deleted/отсутствующий пользователь → тихий skip. Без каналов — выход; при включённом SMS без телефона SMS пропускается с warning. Шаблоны `api/templates/notification/{type}.{channel}.twig` (`user_registered.email`, `user_updated.email`, `user_updated.sms`); переменные `fname`, `lname`, `email`. Email — Symfony Mailer (`app.mailer_from`), HTML; SMS — заглушка в лог (`LoggingSmsSenderAdapter`).
- События маршрутизируются в `async` (RabbitMQ; тестах `in-memory://`), retry — общий для транспорта: 3 попытки, delay 1 с, multiplier 2, затем `failed` (см. [async](../async/spec.md)).
- `codeId`: `VALIDATION_ERROR` (400 — невалидные JSON/`type`/`channels`, 422 — transactional-тип), `NOTIFICATION_PREFERENCES_NOT_FOUND` (500 — нарушение инварианта снимка: отсутствует строка настроек у существующего пользователя; битая форма снимка — `500` без собственного кода; в prod тело `500` маскируется в `VALIDATION_ERROR` по [errors](../errors/spec.md)); `401` — нет JWT.
- Реализация: `PUT` в одной транзакции (`TransactionManagerInterface::run`) обновляет JSONB-снимок пары одной raw-SQL инструкцией `UPDATE … SET preferences = (CAST(:defaults AS jsonb) || preferences) || CAST(:updates AS jsonb), updated_at = :now WHERE user_id = :ownerId AND account_id = :accountId RETURNING id` (атомарный JSONB-мерж без read-modify-write и локов; пустые карты кодируются как `{}`), строку БД не создаёт, отсутствующие в снимке типы дозаполняет дефолтами каталога.
- Реализация: чтение/запись JSONB — `UserNotificationPreferencesEntity`/`NotificationPreferenceMapper` (`jsonb`-тип Doctrine, `preferences` без `DEFAULT`); невалидная форма снимка (не объект, неверные типы/каналы) → `LogicException` (`500`); удаление hard delete: при удалении участника — `deleteByOwnerIdAndAccountId`, аккаунта — `deleteAllForAccount`, пользователя — `deleteAllForUser` (`DoctrineNotificationPreferenceRepository`, без keyset-батчей).
- Реализация: SMS отправляется заглушкой — сообщение пишется в лог вместо вызова провайдера.
- Реализация: письма отправляются в HTML без text-альтернативы.
- Решения (из старой спеки): новые типы (задачи, дедлайны) не добавляем.
- Источники: `api/src/Presentation/Controller/Notification/NotificationPreferenceController.php`, `api/src/Application/Model/Notification/**`, `api/src/Application/UseCase/Notification/**`, `api/src/Application/Service/Notification/**`, `api/src/Application/Enum/Notification/**`, `api/src/Application/Exception/Notification/**`, `api/src/Infrastructure/Persistence/Doctrine/{Entity/UserNotificationPreferencesEntity,Mapper/NotificationPreferenceMapper,Repository/DoctrineNotificationPreferenceRepository,Query/Notification/NotificationPreferenceEntityFetcher}.php`, `api/src/Infrastructure/Messaging/User/Handler/**`, `api/migrations/Version20261227090000.php`, `api/tests/Integration/Notification/**`.
