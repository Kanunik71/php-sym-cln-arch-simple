# Design

## Context

См. `proposal.md` — Why. Текущее состояние: таблица `user_notification_preferences` хранит строку на `(user_id, type)` с колонками `enabled`, `email_enabled`, `sms_enabled`; каталог дефолтов и резолв — в `NotificationPreferenceModel` (`defaults()`/`defaultFor()`/`resolve()`); регистрация строк не создаёт; отправка ищет строку по `(owner_id, type)` с фолбэком на дефолт; удаление пользователя стримит строки keyset-батчами.

Согласованные правила (см. proposal.md):
- Регистрация создаёт снимок настроек со всеми настраиваемыми типами каталога.
- Чтение/отправка: сохранённое значение важнее дефолта; ключ, отсутствующий в снимке, получает дефолт каталога (новый тип, добавленный после регистрации).
- `PUT` обновляет только присланные типы и дозаполняет отсутствующие в снимке типы дефолтами; строку БД не создаёт.
- Изменение дефолта существующего типа данные пользователей не меняет; удалённый тип игнорируется на чтении (чистится отдельной миграцией при удалении типа).
- Пустой снимок `preferences = {}` валиден: все типы получают дефолт каталога. Нарушение инварианта — только физическое отсутствие строки у существующего пользователя или снимок, не соответствующий формату (оба → `500`).

## Goals / Non-Goals

**Goals:**
- Одна строка `user_notification_preferences` на пользователя: `id`, `user_id UNIQUE`, `preferences JSONB`, `created_at`, `updated_at`.
- Типизированная модель в Application; JSON-формат — только деталь Infrastructure-маппера.
- Атомарный `PUT` без read-modify-write и пессимистичных локов.
- Упрощение удаления настроек и чтения/отправки.

**Non-Goals:**
- Изменение HTTP-контракта `GET`/`PUT` (`preferences[]` из `{type, enabled, channels}`).
- Автоматический бэкфилл при смене дефолта в коде; миграция-бэкфилл как обязательный шаг добавления типа.
- Новые типы/каналы уведомлений и изменение шаблонов/доставки.

## Decisions

### Хранение: JSONB-объект, ключ — тип

`preferences` — `jsonb NOT NULL` (без `DEFAULT`: колонка всегда заполняется явно), форма:
```json
{"user_updated": {"enabled": true, "channels": ["email", "sms"]}}
```
Ключ — `NotificationTypeEnum::value`, значение — те же поля, что в wire (`enabled`, `channels`), чтобы не держать второй «диалект». Объект исключает дубликаты типа по построению (в отличие от списка). Хранятся только настраиваемые (`optInCases()`), транзакционные типы — нет.

**Кодирование карты как JSON-объекта.** Пустая карта обязана стать `{}`, а не `[]`: `json_encode([])` даёт `[]`, и `jsonb ||`/валидация формата сломаются. Правила:
- Entity: свойство и геттер `mixed` (сырое декодированное значение, чтобы не-объектный JSONB отклонял маппер `LogicException`, а не `TypeError` при гидратации); сеттер `setPreferences()` хранит пустую карту как `(object) []`; `#[ORM\Column(name: 'preferences', type: 'jsonb')]` без `options['default']` — схема совпадает с миграцией без `DEFAULT`.
- Raw SQL (`merge`): параметры `:defaults`/`:updates` кодируются `json_encode($map === [] ? new stdClass() : $map)`.
- Декодирование: Doctrine `jsonb` возвращает `{}` как `[]` — это валидная пустая карта; непустой список (числовые ключи) или неверные значения — `LogicException` (неверная форма).

Doctrine: Entity `UserNotificationPreferencesEntity` (переименование из `UserNotificationPreferenceEntity`), `#[ORM\Column(name: 'preferences', type: 'jsonb')]`; уникальность `user_id` — `#[ORM\UniqueConstraint(name: 'UNIQ_USER_NOTIFICATION_PREFERENCES_USER_ID', columns: ['user_id'])]`; FK на `users` без cascade. Поля `FIELD_*`/`COLUMN_*` — по `Infrastructure/AGENTS.md`.

### Application-модели

- `NotificationPreferencesModel` (`Application/Model/Notification/`) — persistence-агрегат: `id`, `ownerId`, `preferences` (карта `array<string, NotificationPreferenceModel>` по `type->value`), `createdAt`, `updatedAt`.
  - `default(string $ownerId): self` — снимок каталога: `NotificationPreferenceModel::defaults()`, `id = UidUtils::generateString()`, `now` в оба времени.
  - `resolved(): list<NotificationPreferenceModel>` — каталог в порядке `defaults()`: `$this->preferences[type] ?? default`; неизвестные ключи (удалённые типы) игнорируются.
  - `preferenceFor(NotificationTypeEnum $type): NotificationPreferenceModel` — `$this->preferences[$type->value] ?? NotificationPreferenceModel::defaultFor($type)`.
  - `withPreference(NotificationPreferenceModel $preference): self` — неизменяемая замена пункта в карте (seed/тесты).
- `NotificationPreferenceModel` — пункт настройки (persistence-элемент): `type`, `enabled`, `channels: list<NotificationChannelEnum>`; без `id`/`ownerId`/булевых `emailEnabled`/`smsEnabled`. Каналы канонизируются в конструкторе: без дублей, в порядке `NotificationChannelEnum::cases()` (`email → sms`) — это сохраняет прежний HTTP-вывод (раньше его давали булевы колонки, а `InputAssertUtils::enumList()` порядок и дубли сохраняет). Методы `defaults()` (каталог дефолтов: сейчас `user_updated = enabled, [email, sms]`), `defaultFor()` (для транзакционного — `ValidationException`, как сейчас). Проверка transactional остаётся в конструкторе для входного пути (после Policy), но маппер на чтении пропускает transactional/unknown ключи.
- `ArrayUtils::keyBy(array $items, callable $keyOf): array` — обобщённый `keyById`; используется для сборки карт по типу (`keyById` выражается через `keyBy`). Тест в `ArrayUtilsTest`.
- `NotificationPreferenceViewModelMapper` — без изменения формы: `NotificationPreferenceModel` (новый состав) → `NotificationPreferenceViewModel` (`type`, `enabled`, `channels`).

### Регистрация

`UserRegisterUseCase` в существующей транзакции после `userRepository->save()` вызывает `NotificationPreferenceLifecycleService::createDefaults($saved->getId())`, который сохраняет `NotificationPreferencesModel::default($ownerId)`. Service не открывает транзакцию; замыкание `run()` остаётся повторяемым (после отката создаётся новый снимок с новым `id`). `NotificationPreferenceLifecycleService` остаётся ролью `Service/Lifecycle` и получает также `deleteByOwnerId(string $ownerId)`.

### Чтение и `PUT`

- `NotificationQueryUseCase`: `findByOwnerId($currentUserId) ?? throw NotificationPreferencesNotFoundException::afterGet(...)` → `resolved()` → mapper. Нет строки у существующего пользователя — нарушение инварианта (`500`, `InternalError`).
- `NotificationUpdateUseCase`: Policy (без изменений) → собрать из `model->preferences` список `NotificationPreferenceModel` (повтор типа — последнее вхождение, через map по `type->value`) → в `transactionManager->run()` вызвать `preferenceRepository->merge($currentUserId, NotificationPreferenceModel::defaults(), $updates)` → `resolved()` → mapper. Строка не создаётся; если `merge()` вернул `null` (строки нет) — `NotificationPreferencesNotFoundException::afterGet()`.
- `NotificationService::resolveChannels`: для транзакционного типа — `[Email]`; иначе `findByOwnerId($user->getId()) ?? throw NotificationPreferencesNotFoundException::afterGet(...)`, затем `preferenceFor($type)`. Логика `enabled`/SMS без телефона — без изменений.

### Атомарный `PUT` без локов

Порт `NotificationPreferenceRepositoryInterface`:
```php
public function save(NotificationPreferencesModel $preferences): NotificationPreferencesModel;
public function findByOwnerId(string $ownerId): ?NotificationPreferencesModel;
/**
 * @param list<NotificationPreferenceModel> $defaults
 * @param list<NotificationPreferenceModel> $updates
 */
public function merge(string $ownerId, array $defaults, array $updates): ?NotificationPreferencesModel;
public function deleteByOwnerId(string $ownerId): void;
```
Старые `findByOwnerIdAndType`, `listByOwnerId`, `listByOwnerIdBatch`, `delete` удаляются.

`DoctrineNotificationPreferenceRepository::merge` — одна raw-SQL инструкция через `EntityManagerInterface::getConnection()` (как `DoctrineAssetTaskLink`, см. `Infrastructure/AGENTS.md`), имена таблицы/колонок — из констант Entity:
```sql
UPDATE {table}
SET {preferences} = (CAST(:defaults AS jsonb) || {preferences}) || CAST(:updates AS jsonb),
    {updated_at} = :now
WHERE {user_id} = :ownerId
RETURNING {id}
```
- `:defaults`/`:updates` — JSON-объекты (пустой — `{}`), собранные маппером из типизированных списков; `:now` — `Types::DATETIME_IMMUTABLE`.
- `:defaults` слева заполняет только отсутствующие ключи, `{preferences}` перекрывает их сохранёнными значениями, `:updates` — присланными. Порядок операндов важен.
- Нет чтения перед записью → конкурентные частичные `PUT` не теряют изменения друг друга, пессимистичный лок не нужен (альтернативы: load-merge-save теряет обновления; `SELECT … FOR UPDATE` требует отдельного lock-порта и сериализует запись — отклонены).
- После raw-записи `DoctrineIdentityMap::forget(UserNotificationPreferencesEntity::class, $id)` и повторное чтение через fetcher + `mapper->toModel` (свежая Entity в том же unit of work). Альтернатива `RETURNING` всех колонок отклонена: дублирует разбор timestamps/uuid в маппере.
- `save` — обычный ORM persist через Entity/Mapper (регистрация и seed в тестах; пустая карта кодируется как `{}` сеттером Entity). `deleteByOwnerId` — raw `DELETE … WHERE user_id = :ownerId RETURNING id`; для возвращённого id — `DoctrineIdentityMap::forget(UserNotificationPreferencesEntity::class, $id)` (правило Infrastructure о raw-записи).

### Удаление при удалении пользователя

`NotificationPreferenceDeleteOwnedByUserUseCase::execute($userId)` → одна транзакция → `NotificationPreferenceLifecycleService::deleteByOwnerId($userId)` (Service делегирует `preferenceRepository->deleteByOwnerId($userId)`; use case не зависит от репозитория напрямую). Keyset-стрим, `BatchUtils`, `JitterUtils`, `batchSize`/`batchJitterMs` и соответствующие аргументы в `api/config/services.yaml` удаляются. `UserDeletionCleanupUseCase` по-прежнему вызывает use case на пользователя.

### Исключение инварианта

`Application/Exception/Notification/NotificationPreferencesNotFoundException` с `afterGet(string $ownerId)` (`FailureRoleEnum::InternalError`) и новым `ErrorCodeEnum::NotificationPreferencesNotFound = 'NOTIFICATION_PREFERENCES_NOT_FOUND'`. Бросается use case'ами `NotificationQueryUseCase`, `NotificationUpdateUseCase` (когда `merge()` вернул `null`) и `NotificationService` при отсутствии строки у существующего пользователя. Пустой снимок `{}` ошибкой не является. Некорректная форма снимка (не объект, неверные типы/каналы) — `LogicException` из маппера (`500` по `openspec/specs/errors/spec.md`). Неизвестные ключи типов и transactional-ключи на чтении пропускаются.

### Миграция

Новая миграция (после `Version20261223090000`), up:
1. Создать `user_notification_preferences_new` с новой схемой (`preferences JSONB NOT NULL` без `DEFAULT`, `created_at`, `updated_at`, PK `id`, unique `user_id`, FK на users).
2. Перенести данные одним запросом: для каждого пользователя из `users` — снимок `'{"user_updated": {"enabled": true, "channels": ["email", "sms"]}}'::jsonb || COALESCE(overrides, '{}'::jsonb)`, где `overrides` — `jsonb_object_agg(type, jsonb_build_object('enabled', enabled, 'channels', to_jsonb(array_remove(ARRAY[CASE WHEN email_enabled THEN 'email' END, CASE WHEN sms_enabled THEN 'sms' END], NULL))))` по старым строкам; старые строки фильтруются `WHERE type = 'user_updated'` (единственный настраиваемый тип на момент релиза; transactional/неизвестные типы отбрасываются). Выражение каналов даёт порядок `email → sms` без дублей. `id` — существующий id строки пользователя (`min(id)`) или `gen_random_uuid()` (PostgreSQL 16); `created_at`/`updated_at` — `NOW()`.
3. Удалить старую таблицу, переименовать новую, переименовать индекс/constraint.
Down: обратная таблица со старыми колонками, развёртка `jsonb_each(preferences)` в строки (`id = gen_random_uuid()` на каждую строку, channels → `email_enabled`/`sms_enabled`), удаление новой таблицы. `doctrine:schema:validate` проверяется после up (после down схема соответствует старой Entity).

Дефолт `user_updated` в SQL совпадает с каталогом кода на момент релиза; новые типы после релиза попадают в снимок только через `PUT`/регистрацию/фолбэк на чтении.

### Изменяемые файлы

Application:
- `Application/Utils/Collection/ArrayUtils.php` — `keyBy`.
- `Application/Enum/Notification/NotificationTypeEnum.php` — убрать `MAX_LENGTH` (колонки `type` больше нет).
- `Application/Model/Notification/NotificationPreferencesModel.php` — новый агрегат.
- `Application/Model/Notification/NotificationPreferenceModel.php` — новая форма пункта, `defaults`/`defaultFor`.
- `Application/Port/Notification/NotificationPreferenceRepositoryInterface.php` — новые методы.
- `Application/Service/Notification/Lifecycle/NotificationPreferenceLifecycleService.php` — `createDefaults`, `deleteByOwnerId`.
- `Application/Service/Notification/Lifecycle/NotificationService.php` — `findByOwnerId` + `preferenceFor`.
- `Application/UseCase/Notification/Action/NotificationUpdateUseCase.php` — merge вместо списка/строк.
- `Application/UseCase/Notification/Action/NotificationPreferenceDeleteOwnedByUserUseCase.php` — один delete.
- `Application/UseCase/Notification/Query/NotificationQueryUseCase.php` — агрегат + `resolved()`.
- `Application/UseCase/User/Action/UserRegisterUseCase.php` — создание снимка в транзакции.
- `Application/Exception/Notification/NotificationPreferencesNotFoundException.php`, `Application/Exception/ErrorCodeEnum.php`.
- `Application/Policy/Notification/UpdateNotificationPreferencesPolicy.php` — без изменений (транзакционный тип).

Infrastructure:
- `Entity/UserNotificationPreferencesEntity.php` (заменяет `UserNotificationPreferenceEntity.php`); ссылки в `api/src/Infrastructure/AGENTS.md` (список Entity) обновить на новое имя.
- `Mapper/NotificationPreferenceMapper.php` — JSON ↔ типизированные модели, валидация формы.
- `Query/Notification/NotificationPreferenceEntityFetcher.php` — только `findByOwnerId`.
- `Repository/DoctrineNotificationPreferenceRepository.php` — `findByOwnerId`, `save`, `merge`, `deleteByOwnerId`.
- `api/config/services.yaml` — убрать `$batchSize`/`$batchJitterMs` у delete use case.
- `api/migrations/Version20261224120000.php`.

Тесты:
- `tests/Application/Utils/Collection/ArrayUtilsTest.php` — `keyBy`.
- `tests/Support/Trait/TestBed/UserTestBedTrait.php` — `createUser` всегда сеет снимок (как регистрация), параметр `withDefaultNotificationPreferences` удаляется; `findNotificationPreference()` заменяется на `findNotificationPreferences(string $ownerId): ?NotificationPreferencesModel`; обновить все вызовы в тестах.
- `tests/Application/UseCase/Notification/Action/NotificationUpdateUseCaseTest.php` — обновление, отсутствующий тип в снимке (дозаполнение), повтор типа, неприсланные типы, нормализация каналов, transactional, отсутствие строки → `afterGet`.
- `tests/Application/UseCase/Notification/Query/NotificationQueryUseCaseTest.php` — чтение сохранённого, фолбэк при отсутствии ключа/пустом снимке, неизвестные ключи игнорируются, некорректная форма → `LogicException`, отсутствие строки → `afterGet`.
- `tests/Application/Service/Notification/Lifecycle/NotificationServiceTest.php`, `tests/Infrastructure/Messaging/User/Handler/UserMessageHandlerTest.php` — seed через снимок, тест фолбэка без ключа, отключённый тип, отсутствие строки → `afterGet`.
- `tests/Application/UseCase/User/Action/UserRegisterUseCaseTest.php` — снимок создаётся при регистрации.
- `tests/Application/UseCase/User/Action/UserDeleteUseCaseTest.php`, `UserDeletionCleanupUseCaseTest.php` — проверка через `findNotificationPreferences`.
- `tests/Integration/Notification/NotificationPreferenceControllerTest.php` — существующие сценарии + `500`/`codeId = NOTIFICATION_PREFERENCES_NOT_FOUND` при отсутствующей строке (нарушение инварианта).

Async-сообщения, кэш, ключи локов — не меняются.

## Risks / Trade-offs

- [Потеря обновлений при `PUT`] → мерж `jsonb ||` одной инструкцией; тест на последовательные/частичные обновления разных типов.
- [Забыли добавить тип/сменить дефолт] → отсутствующий ключ читается как дефолт каталога; смена дефолта не трогает сохранённые значения; удалённый тип игнорируется; чистка ключа — отдельная миграция при удалении типа (правило в Notes спеки).
- [Ошибка в миграции данных] → up-миграция одним SQL с `jsonb_object_agg`; проверить на существующих строках (включая пользователей без настроек и soft-deleted).
- [Raw SQL обходит identity map] → `DoctrineIdentityMap::forget` после `merge`; чтение через fetcher.
- [Изменение формы `channels`] → канонизация в `NotificationPreferenceModel` (без дублей, `email → sms`) сохраняет прежний HTTP-вывод; тест на повтор/порядок каналов.
- [Отсутствие строки у старого пользователя] → миграция создаёт строку всем `users`; регистрация создаёт в той же транзакции; отсутствие строки — явный `InternalError` (`NOTIFICATION_PREFERENCES_NOT_FOUND`).
- [`jsonb` вместо колонок] → нельзя фильтровать/сортировать по настройкам в SQL; сейчас не требуется (настройки читаются только по `user_id`).

## Migration Plan

1. Задеплоить миграцию (схема + перенос данных) до кода: старый код после миграции несовместим — деплой одним релизом (миграция + код).
2. Откат: down-миграция разворачивает JSON в старые строки; код откатывается вместе с релизом.
