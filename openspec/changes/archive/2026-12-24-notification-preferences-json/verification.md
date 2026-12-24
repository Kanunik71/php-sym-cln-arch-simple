# Verification

**Задача**: Упростить схему хранения настроек уведомлений: одна строка на пользователя (`id`, `user_id`, `preferences` JSONB, `created_at`, `updated_at`) вместо строки на тип. На регистрации сохранять все существующие уведомления; БД хранит текущее состояние пользователя. Настройки используются только в момент отправки: по `user_id` достали, распарсили, решили. Нотификаций будет более 50, типы будут добавляться и удаляться. При добавлении нового типа не обходить всех пользователей; при изменении дефолта существующего типа настройки людей не менять; удалённые типы игнорируются и чистятся миграцией.
**Трекер**: не использовался
**BASE**: `53d15228c24fff6f436e98018d03d29af35335cb`
**Ветка**: `feat/notification-preferences-json`
**Роли**: субагенты (`analyst` ×2, `test-runner` ×3, `reviewer` ×2, `critic` ×2) — независимый контекст
**Итог**: PASS

## Трассировка AC

Критерии из текста `**Задачи**`:

| AC | Источник | Код | Тест | Статус |
|----|----------|-----|------|--------|
| AC-T1 | `**Задача**`: одна строка на пользователя вместо строки на тип | `api/migrations/Version20261224120000.php:17-61`, `api/src/Infrastructure/Persistence/Doctrine/Entity/UserNotificationPreferencesEntity.php:13-58` | проверка миграции up/down на временной БД; `UserRegisterUseCaseTest::testRegistersNewUser` | ✅ |
| AC-T2 | `**Задача**`: на регистрации сохранять все существующие уведомления | `api/src/Application/UseCase/User/Action/UserRegisterUseCase.php:58`, `api/src/Application/Service/Notification/Lifecycle/NotificationPreferenceLifecycleService.php:17-20`, `api/src/Application/Model/Notification/NotificationPreferencesModel.php:30-44` | `api/tests/Application/UseCase/User/Action/UserRegisterUseCaseTest.php::testRegistersNewUser` | ✅ |
| AC-T3 | `**Задача**`: при отправке настройки берутся по `user_id` | `api/src/Application/Service/Notification/Lifecycle/NotificationService.php:71-102` | `NotificationServiceTest::testUserUpdatedSendsSmsWhenPhonePresent`, `UserMessageHandlerTest::testUpdatedHandlerSendsNotification` | ✅ |
| AC-T4 | `**Задача**`: добавление типа без обхода пользователей; удалённый тип игнорируется/чистится миграцией | `NotificationPreferenceMapper.php:84-142` (пропуск неизвестных/transactional ключей), `NotificationPreferencesModel.php:52-66` (фолбэк на дефолт) | `NotificationQueryUseCaseTest::testReturnsCatalogDefaultWhenTypeMissingFromSnapshot`, `testIgnoresUnknownStoredTypes` | ✅ |
| AC-T5 | `**Задача**`: изменение дефолта существующего типа не меняет сохранённые значения | `NotificationPreferencesModel.php:52-66`, `NotificationPreferenceMapper.php:120-140` | `NotificationQueryUseCaseTest::testReturnsPreferences`, `NotificationServiceTest::testUserUpdatedSkipsWhenDisabled` | ✅ |
| AC-T6 | согласованные правила: пустой снимок `{}` валиден, отсутствие строки — `500 NOTIFICATION_PREFERENCES_NOT_FOUND`, битая форма — `500` | `NotificationPreferencesNotFoundException.php:11-23`, `NotificationPreferenceMapper.php:84-142`, `ApiExceptionSubscriber.php:72-104` | `NotificationQueryUseCaseTest::testThrowsWhenSnapshotMissing`, `NotificationUpdateUseCaseTest::testThrowsWhenSnapshotMissing`, `NotificationServiceTest::testThrowsWhenSnapshotMissing`, `NotificationPreferenceControllerTest::testGetPreferencesReturnsInternalErrorWhenSnapshotMissing`, DataProvider `NotificationQueryUseCaseTest::testThrowsOnMalformedSnapshot` | ✅ |
| AC-T7 | согласованные правила: `PUT` одной атомарной `UPDATE` без локов, каналы нормализуются `email → sms`, повтор типа — последнее вхождение | `api/src/Application/UseCase/Notification/Action/NotificationUpdateUseCase.php:35-54`, `DoctrineNotificationPreferenceRepository.php:53-104`, `NotificationPreferenceModel.php:23-43` | `NotificationUpdateUseCaseTest::testUpdatesPreferences`, `testKeepsUnsentPreferences`, `testAppliesLastEntryWhenTypeRepeats`, `testNormalizesChannels` | ✅ |
| AC-T8 | согласованные правила: удаление настроек при удалении пользователя — один `DELETE` по `user_id` | `NotificationPreferenceDeleteOwnedByUserUseCase.php:18-23`, `DoctrineNotificationPreferenceRepository.php:106-133` | `UserDeletionCleanupUseCaseTest::testPurgesSoftDeletedUserAndKeepsForeignData`, `UserDeleteUseCaseTest::testKeepsUserEntitiesForBackgroundCleanup` | ✅ |

Сценарии дельт:

| AC | Источник (`specs/...`) | Код | Тест | Статус |
|----|------------------------|-----|------|--------|
| N1 | notifications → Каталог настроек по умолчанию / Дефолт без переопределения | `NotificationPreferencesModel.php:30-66` | `NotificationPreferenceControllerTest::testGetPreferencesReturnsOk`, `NotificationQueryUseCaseTest::testReturnsCatalogDefaultWhenTypeMissingFromSnapshot` | ✅ |
| N2 | notifications → Каталог настроек по умолчанию / Снимок настроек при регистрации | `UserRegisterUseCase.php:58`, `NotificationPreferenceLifecycleService.php:17-20` | `UserRegisterUseCaseTest::testRegistersNewUser` | ✅ |
| N3 | notifications → Каталог настроек по умолчанию / Тип отсутствует в сохранённом снимке | `NotificationPreferencesModel.php:52-66` | `NotificationQueryUseCaseTest::testReturnsCatalogDefaultWhenTypeMissingFromSnapshot` | ✅ |
| N4 | notifications → Каталог настроек по умолчанию / Неизвестный тип в снимке игнорируется | `NotificationPreferenceMapper.php:103-107` | `NotificationQueryUseCaseTest::testIgnoresUnknownStoredTypes` | ✅ |
| N5 | notifications → Каталог настроек по умолчанию / Сохранённое значение важнее дефолта | `NotificationPreferencesModel.php:52-66` | `NotificationQueryUseCaseTest::testReturnsPreferences`, `NotificationUpdateUseCaseTest::testUpdatesPreferences` | ✅ |
| P1 | notifications/preferences → Чтение настроек / Чтение настроек | `NotificationQueryUseCase.php:22-25` | `NotificationPreferenceControllerTest::testGetPreferencesReturnsOk`, `NotificationQueryUseCaseTest::testReturnsPreferences` | ✅ |
| P2 | notifications/preferences → Обновление переопределений / Обновление переопределения | `NotificationUpdateUseCase.php:35-54`, `DoctrineNotificationPreferenceRepository.php:53-104` | `NotificationPreferenceControllerTest::testUpdatePreferencesReturnsOk`, `NotificationUpdateUseCaseTest::testUpdatesPreferences` | ✅ |
| P3 | notifications/preferences → Обновление переопределений / Создание строки при отсутствии | `DoctrineNotificationPreferenceRepository.php:53-104` | `NotificationUpdateUseCaseTest::testFillsMissingTypesWithCatalogDefaults`, `testFillsMissingTypesWithCatalogDefaultsOnEmptySnapshot` | ✅ |
| P4 | notifications/preferences → Обновление переопределений / Неприсланные типы не меняются | `DoctrineNotificationPreferenceRepository.php:58` | `NotificationUpdateUseCaseTest::testKeepsUnsentPreferences` | ✅ |
| P5 | notifications/preferences → Обновление переопределений / Повтор типа в запросе | `NotificationUpdateUseCase.php:39-46` | `NotificationUpdateUseCaseTest::testAppliesLastEntryWhenTypeRepeats` | ✅ |
| P6 | notifications/preferences → Нормализация каналов настроек / Повтор и порядок каналов | `NotificationPreferenceModel.php:23-43` | `NotificationUpdateUseCaseTest::testNormalizesChannels` | ✅ |
| P7 | notifications/preferences → Нарушение инварианта снимка / Отсутствует строка при чтении | `NotificationQueryUseCase.php:22-23`, `NotificationPreferencesNotFoundException.php:11-23` | `NotificationQueryUseCaseTest::testThrowsWhenSnapshotMissing`, `NotificationPreferenceControllerTest::testGetPreferencesReturnsInternalErrorWhenSnapshotMissing` | ✅ |
| P8 | notifications/preferences → Нарушение инварианта снимка / Отсутствует строка при обновлении | `NotificationUpdateUseCase.php:48-53` | `NotificationUpdateUseCaseTest::testThrowsWhenSnapshotMissing` | ✅ |
| P9 | notifications/preferences → Нарушение инварианта снимка / Некорректная форма снимка | `NotificationPreferenceMapper.php:84-142` | `NotificationQueryUseCaseTest::testThrowsOnMalformedSnapshot` (DataProvider) | ✅ |
| P10 | notifications/preferences → Нарушение инварианта снимка / Пустой снимок валиден | `NotificationPreferenceMapper.php:90-92`, `NotificationPreferencesModel.php:52-66` | `NotificationQueryUseCaseTest::testReturnsCatalogDefaultWhenTypeMissingFromSnapshot` | ✅ |
| D1 | notifications/delivery → Оп-ин отправка / Отправка с телефоном | `NotificationService.php:71-102` | `NotificationServiceTest::testUserUpdatedSendsSmsWhenPhonePresent`, `UserMessageHandlerTest::testUpdatedHandlerSendsNotification` | ✅ |
| D2 | notifications/delivery → Оп-ин отправка / Тип отключён | `NotificationService.php:83-86` | `NotificationServiceTest::testUserUpdatedSkipsWhenDisabled`, `UserMessageHandlerTest::testUpdatedHandlerSkipsNotificationWhenTypeDisabled` | ✅ |
| D3 | notifications/delivery → Оп-ин отправка / Без телефона | `NotificationService.php:90-102` | `NotificationServiceTest::testUserUpdatedRespectsPreferencesAndSkipsSmsWithoutPhone` | ✅ |
| D4 | notifications/delivery → Оп-ин отправка / Тип отсутствует в снимке | `NotificationPreferencesModel.php:62-65` | `NotificationServiceTest::testUserUpdatedUsesCatalogDefaultWhenKeyMissing` | ✅ |
| D5 | notifications/delivery → Оп-ин отправка / Тип отключён (legacy duplicate from main spec) | `NotificationService.php:83-86` | `NotificationServiceTest::testUserUpdatedSkipsWhenDisabled` | ✅ |
| D6 | notifications/delivery → Нарушение инварианта снимка / Снимок отсутствует | `NotificationService.php:77-79` | `NotificationServiceTest::testThrowsWhenSnapshotMissing` | ✅ |
| D7 | notifications/delivery → Нарушение инварианта снимка / Транзакционная отправка без снимка | `NotificationService.php:73-75` | `NotificationServiceTest::testUserRegisteredAlwaysSendsEmail` | ✅ |

## Reviewer

Вердикт: ЕСТЬ ЗАМЕЧАНИЯ

- [minor] `DoctrineNotificationPreferenceRepository.php:77-84,115-116` — UUID `ownerId` биндился строкой. Правило: переиспользовать `DoctrineUuidUtils`, образец `DoctrineAssetRepository.php:136-145`. Исправлено: да.
- [minor] `NotificationQueryUseCaseTest.php:59-66,90-97` — raw SQL seed с литералами таблицы/колонок. Правило: `Infrastructure/AGENTS.md` (константы Entity), образец `FileTestBedTrait.php`. Исправлено: да.
- [minor] `NotificationPreferenceModel.php:71-78` — неиспользуемый `update()`. Правило: роль reviewer, мёртвый код. Исправлено: да (метод удалён, упоминания убраны из `design.md`/`tasks.md`).
- [minor] `UserNotificationPreferencesEntity.php:16`, `NotificationPreferencesModel.php:18` — множественное число в имени при соседях в единственном (`TaskGroupEntity`, `OutboxMessageEntity`). Правило: `Application/AGENTS.md:346`. Исправлено: нет → в «Хвосты».
- [minor] `specs/notifications/delivery/spec.md:14-18,32-36` — дубль сценария «Тип отключён» из основной спеки. Правило: сценарии внутри требования не дублируются. Исправлено: нет → в «Хвосты» (strict-валидатор OpenSpec требует сохранять оба вхождения при `MODIFIED`).
- [minor] `specs/notifications/preferences/spec.md:23-27` — имя сценария «Создание строки при отсутствии» противоречит THEN «строка не создаётся». Правило: имя отражает наблюдаемое поведение. Исправлено: нет → в «Хвосты» (строгий валидатор требует сохранить legacy-имя сценария при `MODIFIED`).

Повторное ревью после исправлений critic: новых major нет; прежние замечания (кроме осознанных хвостов) закрыты. Замечание об имени сценария осталось minor-хвостом (см. выше).

## Проверки

| # | Команда | Окружение | Дерево | Результат |
|---|---------|-----------|--------|-----------|
| 1 | `composer cs-check` | host (`api/`) | `53d15228…` + рабочее дерево | OK |
| 1 | `composer phpstan` | host | тот же | OK |
| 1 | `php bin/phpunit` (исключены 2 deadlock-теста) | host, PostgreSQL `127.0.0.1:5432/app_test` | тот же | 571/573, failed: 0 |
| 1 | `php bin/phpunit --filter ArchitectureTest` | host | тот же | OK (16 тестов) |
| 2 | `composer cs-check`, `composer phpstan`, `php bin/phpunit`, `ArchitectureTest` | host | тот же (после правок reviewer) | cs/phpstan/Architecture OK; 571/573, failed: 0 |
| 3 | `docker compose -f ../docker/docker-compose.yml exec -T php composer cs-check` | Docker, PHP 8.3 | тот же (после исправлений critic) | OK |
| 3 | `… exec -T php composer phpstan` | Docker | тот же | OK (0 ошибок) |
| 3 | `… exec -T php php bin/phpunit` | Docker, PostgreSQL | тот же | **578/578**, failed: 0, skipped: 0 |
| 3 | `… exec -T php php bin/phpunit --filter ArchitectureTest` | Docker | тот же | OK (16 тестов, 17 проверок) |

Последний действующий прогон: **№3** на дереве `53d15228c24fff6f436e98018d03d29af35335cb` (рабочее дерево с незакоммиченными изменениями change; после №3 правок кода не было, менялись только `design.md`/`tasks.md`/`specs`-Notes).

Дополнительно: миграция `Version20261224120000` проверена вручную на временной БД `app_migration_test`: up после 9 предыдущих миграций на данных с пользователями без настроек, soft-deleted, `user_updated` (disabled/email-only/sms-only) и transactional-строкой — снимки корректны, `user_registered` отфильтрован; down развернул данные обратно; `doctrine:schema:update --dump-sql` не содержит изменений по `user_notification_preferences` (общий `doctrine:schema:validate` показывает только существовавшие до change расхождения по другим таблицам).

Падения: нет.

Не запускалось: нет (в Docker №3 выполнены все 578 тестов, включая оба deadlock-теста).

## Отчёт verify

| Измерение | Статус |
|-----------|--------|
| Completeness | 12/12 tasks, 7 требований (3 ADDED, 4 MODIFIED) |
| Correctness | 7/7 требований реализованы, 22 сценария (21 уникальный + legacy-дубль) покрыты тестами |
| Coherence | design-решения соблюдены; расхождения только в legacy-имени/дубле сценариев (хвосты) |

- [CRITICAL] нет.
- [WARNING] нет.
- [SUGGESTION] дубль сценария «Тип отключён» и legacy-имя «Создание строки при отсутствии» → в «Хвосты».

## Критик

### Раунд 1

Вердикт: NEEDS_WORK

- [major] `UserNotificationPreferencesEntity.php:53`, `NotificationPreferenceMapper.php:86` — скалярный JSONB (`true`/`null`/строка) давал `TypeError` при гидратации и ломал UnitOfWork. Сделано: свойство и геттер Entity стали `mixed`; `decodePreferences(mixed)` отклоняет не-массивную форму `LogicException`; добавлен DataProvider на `true`/`null`/строку/непустой список/вложенную форму.
- [major] `UserRegisterUseCaseTest.php:44-50` — тест не доказывал сохранённый снимок (проверял только `resolved()`). Сделано: тест проверяет `$preferences->preferences['user_updated']` (enabled/channels).
- [major] `NotificationUpdateUseCaseTest.php:48-82` — тест не падал при удалении `:defaults` из merge. Сделано: добавлен `testFillsMissingTypesWithCatalogDefaultsOnEmptySnapshot` (снимок `{}` → `PUT preferences: []` → сохранённая карта содержит дефолт `user_updated`).
- [major] `NotificationQueryUseCaseTest.php:21-31` — чтение не отличало сохранённое значение от дефолта. Сделано: `testReturnsPreferences` сохраняет не-дефолтный снимок (`enabled=false, channels=[email]`) и проверяет его при чтении.
- [minor] `NotificationPreferenceModel.php:15-67` — `update()` заявлен в `design.md`/`tasks.md`, но удалён. Сделано: упоминания убраны из артефактов.

### Раунд 2

Вердикт: PASS

Действующий прогон: №3 на дереве `53d15228c24fff6f436e98018d03d29af35335cb`; все 5 претензий раунда 1 закрыты, AC 1–11 подтверждены кодом и тестами; новых blocker/major нет. Осталось minor-замечание об устаревших формулировках в `design.md`/`tasks.md` — исправлено после раунда (документация, не код).

## Хвосты

- Именование `UserNotificationPreferencesEntity` / `NotificationPreferencesModel` во множественном числе при `NotificationPreferenceMapper` / fetcher / порт / репозиторий в единственном — выровнять в отдельном рефакторинге по образцу `TaskGroupEntity` / `OutboxMessageEntity`. Ответственный: следующий change.
- Legacy-имя сценария `notifications/preferences` «Создание строки при отсутствии» и дубль «Тип отключён» в `notifications/delivery` унаследованы из основных спек и сохранены из-за strict-валидатора OpenSpec при `MODIFIED`; почистить при синхронизации/архивации основной спеки. Ответственный: архивация/следующий change.

## Итог

Поставлено: хранение настроек уведомлений одной JSONB-строкой на пользователя (`user_notification_preferences`), снимок каталога при регистрации, атомарный `PUT` с `jsonb`-мержем и дозаполнением дефолтов, чтение/отправка с фолбэком на дефолт каталога, инвариант `NOTIFICATION_PREFERENCES_NOT_FOUND` (500), один `DELETE` настроек при удалении пользователя, миграция `Version20261224120000`, тесты и Notes спек.

При архивации дельты применятся к `openspec/specs/notifications/spec.md`, `openspec/specs/notifications/preferences/spec.md`, `openspec/specs/notifications/delivery/spec.md` (Notes в них уже актуализированы). Изменение готово к архивации после беглого осмотра пользователем; коммиты делает пользователь.
