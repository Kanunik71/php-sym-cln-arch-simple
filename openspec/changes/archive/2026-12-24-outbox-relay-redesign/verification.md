# Verification

**Задача**: Паттерн outbox. «Надо переосмыслить это. Думаешь хорошо мы архитектурно организовали работу с outbox?» Классический outbox — для ACID-атомарности внешних действий (RabbitMQ, 3rd-party интеграции, AWS); воркеры могут жить на других кластерах и обрабатывать тысячи сообщений по типу. Договорено: делать сразу всё — generic-контракт `type + payload`, стабильные типы и JSON без PHP-классов, dispatcher + handlers, разделение портов, `claim_token`, продление lease, failed/dead, экспоненциальный backoff + jitter, миграция, спеки/AGENTS/тесты; воркер по типам — на будущее.
**Трекер**: не использовался
**BASE**: 96dbb07c926fef9593a8660d37f6210c783a45e1
**Ветка**: feat/outbox-relay-redesign
**Роли**: субагенты (`analyst` — 3 захода, `test-runner` — 5 прогонов, `reviewer`, `critic` — 2 раунда); `openspec-verify-change` — inline
**Итог**: PASS

## Трассировка AC

### Критерии из текста задачи

| AC | Источник | Код | Тест | Статус |
|----|----------|-----|------|--------|
| T1 | generic-контракт `type + payload`, JSON без PHP-классов | `api/src/Infrastructure/Outbox/OutboxPayloadMapper.php:24-102`, `api/src/Infrastructure/Outbox/OutboxTypeEnum.php:11-19` | `OutboxPayloadMapperTest::testRoundTripsAllMessageTypesWithStableContractLiterals`, `DoctrineOutboxRepositoryTest::testWriterPersistsContractTypeAndPayload` | ✅ |
| T2 | стабильные 7 типов и миграция legacy | `api/migrations/Version20261224130000.php:32-75` | `OutboxMigrationTest::testUpConvertsLegacyRowsAndBuildsNewSchemaThenDownRestores` | ✅ |
| T3 | dispatcher + handlers | `api/src/Infrastructure/Outbox/OutboxDispatcher.php:24-45`, `Handler/DispatchMessageOutboxHandler.php:31`, `Handler/StoragePurgeOutboxHandler.php:29` | `OutboxDispatcherTest::testDeliversIntentToHandlerRegisteredForItsType` | ✅ |
| T4 | разделение портов | `api/src/Application/Port/Outbox/OutboxWriterInterface.php`, `OutboxRelayRepositoryInterface.php`, `OutboxDispatcherInterface.php` | `DoctrineOutboxRepositoryTest` (оба порта), `grep` старых `OutboxRepositoryInterface`/`OutboxKindEnum` по `api/` пуст | ✅ |
| T5 | `claim_token` fencing | `api/src/Infrastructure/Persistence/Doctrine/Repository/DoctrineOutboxRepository.php:81-151`, `:195-331` | `DoctrineOutboxRepositoryTest::testOutcomeMarksAreScopedByClaimTokenAndClearClaim`, `OutboxRelayUseCaseTest::testLeaseLossAbortsRemainingIntentsAndKeepsForeignClaims` | ✅ |
| T6 | продление lease | `api/src/Application/UseCase/Outbox/Action/OutboxRelayUseCase.php:93-117,261-269` | `OutboxRelayUseCaseTest::testLeaseIsRenewedDuringLongBatch`, `testPartialLeaseLossAbortsRemainingBatchAndKeepsOwnProcessedRows` | ✅ |
| T7 | failed/dead + очистка | `OutboxRelayUseCase.php:62-66,167-213`, `DoctrineOutboxRepository.php:153-193,298-375` | `OutboxRelayUseCaseTest::testExhaustedIntentBecomesDeadAndIsNotClaimed`, `testExhaustedPendingRowsAreMarkedDeadOnRelayStart`, `testDeadAndProcessedRowsAreCleanedUpByRetentionInBatches` | ✅ |
| T8 | экспоненциальный backoff + jitter | `OutboxRelayUseCase.php:248-258`, `api/src/Shared/Utils/JitterUtils.php:27-36` | `OutboxRelayUseCaseTest::testRetryUsesExponentialBackoffWithCap`, `testRetryDelayAppliesJitter`, `JitterUtilsTest` | ✅ |
| T9 | миграция `Version20261224130000` | `api/migrations/Version20261224130000.php:27-130` | `OutboxMigrationTest::testUpConvertsLegacyRowsAndBuildsNewSchemaThenDownRestores` | ✅ |
| T10 | спеки/AGENTS/тесты, зелёный прогон | `openspec/changes/outbox-relay-redesign/**`, `api/AGENTS.md`, `api/src/Application/AGENTS.md`, `api/src/Infrastructure/AGENTS.md`, `api/tests/AGENTS.md`, `openspec/specs/**` | прогон №5 (см. «Проверки»), `openspec validate outbox-relay-redesign --strict` | ✅ |
| T11 | воркер по типам — на будущее | `proposal.md` (Non-goals); колонка `type` в миграции | вне scope; claim-фильтра `type IN (...)` и type-leading индекса нет | ✅ N/A |

### Сценарии дельт

| AC | Источник | Код | Тест | Статус |
|----|----------|-----|------|--------|
| AS-1 | `specs/async/spec.md` → Transactional outbox / Сбой доставки после commit | `OutboxRelayUseCase.php:61-138,167-180` | `OutboxRelayUseCaseTest::testFailedIntentIsRetriedLater` | ✅ |
| AS-2 | Transactional outbox / Откат транзакции | `DoctrineOutboxRepository.php:37-79` (запись в общей транзакции) | `OutboxRelayUseCaseTest::testIntentIsDiscardedOnRollback` | ✅ |
| AS-3 | Контракт записи / Событие записано с типом контракта | `OutboxPayloadMapper.php:24-92` | `OutboxPayloadMapperTest::testRoundTripsAllMessageTypesWithStableContractLiterals`, `OutboxRelayUseCaseTest::testRelayDeliversIntentRecordedInTransaction` | ✅ |
| AS-4 | Контракт записи / Очистка storage записана с типом контракта | `OutboxPayloadMapper.php:94-102`, `DoctrineOutboxRepository.php:57-79` | `DoctrineOutboxRepositoryTest::testWriterPersistsContractTypeAndPayload`, `OutboxPayloadMapperTest::testRoundTripsStoragePurge` | ✅ |
| AS-5 | Контракт записи / Legacy-строки конвертированы миграцией | `Version20261224130000.php:32-82` | `OutboxMigrationTest::testUpConvertsLegacyRowsAndBuildsNewSchemaThenDownRestores` | ✅ |
| AS-6 | Контракт записи / Битый legacy payload при миграции | `Version20261224130000.php:55-74` | `OutboxMigrationTest::testUpConvertsLegacyRowsAndBuildsNewSchemaThenDownRestores` | ✅ |
| AS-7 | Задержка повтора / Растущая задержка | `OutboxRelayUseCase.php:248-258`, `JitterUtils.php:27-36` | `OutboxRelayUseCaseTest::testRetryUsesExponentialBackoffWithCap`, `testRetryDelayAppliesJitter` | ✅ |
| AS-8 | Задержка повтора / Потолок задержки | `OutboxRelayUseCase.php:248-258` | `OutboxRelayUseCaseTest::testRetryUsesExponentialBackoffWithCap` | ✅ |
| AS-9 | Терминальное состояние / Исчерпание попыток | `OutboxRelayUseCase.php:167-180`, `DoctrineOutboxRepository.php:298-331` | `OutboxRelayUseCaseTest::testExhaustedIntentBecomesDeadAndIsNotClaimed`, `testExhaustedDeliveryLogsError` | ✅ |
| AS-10 | Терминальное состояние / Очистка терминальных строк | `OutboxRelayUseCase.php:197-212`, `DoctrineOutboxRepository.php:333-375` | `OutboxRelayUseCaseTest::testDeadAndProcessedRowsAreCleanedUpByRetentionInBatches`, `DoctrineOutboxRepositoryTest::testDeleteFinishedBeforeRespectsLimitAndBothRetentions` | ✅ |
| AS-11 | Терминальное состояние / Неизвестный тип | `OutboxDispatcher.php:39-45`, `OutboxRelayUseCase.php:140-180` | `OutboxRelayUseCaseTest::testUnknownTypeIsRetriedThenBecomesDead`, `OutboxDispatcherTest::testRejectsUnknownType` | ✅ |
| AS-12 | Терминальное состояние / Оставшиеся исчерпанные строки | `DoctrineOutboxRepository.php:153-193` | `OutboxRelayUseCaseTest::testExhaustedPendingRowsAreMarkedDeadOnRelayStart`, `DoctrineOutboxRepositoryTest::testMarkExhaustedDeadSkipsActivelyLeasedRows` | ✅ |
| AS-13 | Аренда с токеном / Продление аренды на долгом батче | `OutboxRelayUseCase.php:93-117`, `DoctrineOutboxRepository.php:195-224` | `OutboxRelayUseCaseTest::testLeaseIsRenewedDuringLongBatch` | ✅ |
| AS-14 | Аренда с токеном / Истёкшая аренда переподхватывается | `DoctrineOutboxRepository.php:81-151` (`claimed_until <= now`) | `OutboxRelayUseCaseTest::testExpiredLeaseIsReclaimedByNextPass` | ✅ |
| AS-15 | Аренда с токеном / Потеря аренды старым воркером | `OutboxRelayUseCase.php:104-117`, `DoctrineOutboxRepository.php:226-331` | `OutboxRelayUseCaseTest::testLeaseLossAbortsRemainingIntentsAndKeepsForeignClaims`, `testPartialLeaseLossAbortsRemainingBatchAndKeepsOwnProcessedRows` | ✅ |
| CS-1 | `specs/console-observability/spec.md` → Устойчивость к сбою записи лога / Сбой записи в лог на команде | `api/src/Infrastructure/Logging/SafeLoggerAdapter.php`, `api/src/Presentation/Console/ConsoleRunSubscriber.php` | `tests/Presentation/Console/ConsoleRunSubscriberTest.php` | ✅ |
| CS-2 | Устойчивость к сбою лога / Сбой записи в лог в outbox | `OutboxRelayUseCase.php:105,218-231` (SafeLoggerAdapter) | `OutboxRelayUseCaseTest::testLoggingFailureDoesNotBreakFailedDeliveryOutcome` | ✅ |
| CS-3 | Сбои доставки outbox в логах / Провал попытки с повтором | `OutboxRelayUseCase.php:140-180,218-238` | `OutboxRelayUseCaseTest::testFailedDeliveryLogsWarningAndContinuesBatch`, `testDeliveryLogsAreEmittedOnlyAfterCommittedOutcome`, `testDeliveryLogIsEmittedOnceWhenOutcomeTransactionRetries` | ✅ |
| CS-4 | Сбои доставки outbox в логах / Исчерпание попыток | `OutboxRelayUseCase.php:167-180,218-231` | `OutboxRelayUseCaseTest::testExhaustedDeliveryLogsError` | ✅ |
| CS-5 | Сбои доставки outbox в логах / Сбой декодирования payload | `Handler/DispatchMessageOutboxHandler.php:31-38`, `OutboxPayloadMapper.php:64-92` | `OutboxRelayUseCaseTest::testDecodeFailureIsRetriedAsDeliveryFailure` | ✅ |
| CS-6 | Лог потери аренды outbox / Аренда потеряна между доставками | `OutboxRelayUseCase.php:104-116` | `OutboxRelayUseCaseTest::testLeaseLossAbortsRemainingIntentsAndKeepsForeignClaims`, `testPartialLeaseLossAbortsRemainingBatchAndKeepsOwnProcessedRows` | ✅ |
| CS-7 | REMOVED «Сбои декодирования payload outbox в логах» | декодирование вынесено из claim в handler/`OutboxPayloadMapper`; в `DoctrineOutboxRepository` и `OutboxRelayUseCase` строки `Outbox payload decode` отсутствуют | baseline из `openspec/specs/console-observability/spec.md:147-161`; поведение удалено, подтверждено поиском по коду и удалёнными тестами claim-декодирования | ✅ removal confirmed |
| FC-1 | `specs/files/cleanup/spec.md` → Очистка upload-сессий / Просроченная сессия | `FileCleanupUploadsUseCase.php` + `OutboxWriterInterface::addStoragePurges`, `OutboxTypeEnum::StoragePurge` | `FileCleanupUploadsUseCaseTest::testDeletesExpiredSessionAndPurgesStagingObject` | ✅ |
| FC-2 | Очистка upload-сессий / Активная сессия не удаляется | `FileCleanupUploadsUseCase.php` | `FileCleanupUploadsUseCaseTest::testKeepsActiveSession` | ✅ |

## Reviewer

Вердикт: ЕСТЬ ЗАМЕЧАНИЯ (5 minor, все исправлены)

- [minor] `api/tests/.../OutboxRelayUseCaseTest.php`, `DoctrineOutboxRepositoryTest.php` — дублирующиеся хелперы строк outbox. Правило: `api/tests/AGENTS.md:87` («Setup состояния — snapshot-хелперы TestBed»), образец `FileTestBedTrait.php`. Исправлено: да — `tests/Support/Trait/TestBed/OutboxTestBedTrait.php`, подключён в `TestBed`.
- [minor] `api/src/Infrastructure/Outbox/OutboxPayloadMapper.php`, `OutboxTypeEnum.php` — исключения из чек-листов Mapper/Enum не отражены. Правило: `Infrastructure/AGENTS.md:276` (п.5) и `api/AGENTS.md:174,209`. Исправлено: да — исключения для `OutboxPayloadMapper` и `OutboxTypeEnum` дописаны в AGENTS.
- [minor] `api/tests/Infrastructure/Persistence/Doctrine/OutboxMigrationTest.php` — не зеркало `src/Infrastructure/`. Правило: `api/tests/AGENTS.md:7,80`. Исправлено: да — зафиксировано исключение и описание outbox-тестов в `api/tests/AGENTS.md`.
- [minor] `openspec/changes/outbox-relay-redesign/specs/console-observability/spec.md` — имя PHP-метода `renewLease` в сценарии. Правило: `openspec/config.yaml:78`. Исправлено: да — формулировка через наблюдаемое поведение («продление аренды обновило меньше строк…»).
- [minor] `OutboxRelayUseCaseTest::testDeliveryLogsAreEmittedOnlyAfterCommittedOutcome` — ручная сборка relay и свой логгер вместо контейнерного use case/`CommandLogCaptureTrait`. Правило: `api/tests/AGENTS.md:75,85`. Исправлено: да — контейнерный `relayOutbox()` + `TransactionProbeHandler` через `withCommandHandler`; ручная сборка осталась только для тайминг- и retry-сценариев и описана в `design.md`.

## Проверки

| # | Команда | Окружение | Дерево | Результат |
|---|---------|-----------|--------|-----------|
| 1 | `composer cs-check`, `composer phpstan`, `php bin/phpunit`, `ArchitectureTest` | host PHP 8.2 (cs/phpstan), docker PHP 8.3 (phpunit) | `96dbb07` | cs OK, phpstan OK, 599/599, ArchitectureTest OK |
| 2 | `composer cs-check`, `composer phpstan`, `php bin/phpunit`, `ArchitectureTest` | host PHP 8.2 (cs/phpstan), docker PHP 8.3 (phpunit) | `96dbb07` | cs OK, phpstan OK, 599/599, ArchitectureTest OK |
| 3 | `composer cs-check`, `composer phpstan`, `php bin/phpunit`, `ArchitectureTest` | host PHP 8.2 (cs/phpstan), docker PHP 8.3 (phpunit) | `96dbb07` | cs OK, phpstan OK, 602/602, ArchitectureTest OK; `OutboxRelayUseCaseTest` ×3 стабильно |
| 4 | `composer cs-check`, `composer phpstan` (host и docker), `php bin/phpunit`, `ArchitectureTest`, `openspec validate --strict` | host PHP 8.2 + docker PHP 8.3 | `96dbb07` | cs OK, phpstan OK (оба), 602/602, ArchitectureTest OK, validate valid |
| 5 | `composer cs-check`, `composer phpstan` (host и docker), `php bin/phpunit`, `ArchitectureTest`, `openspec validate --strict` | host PHP 8.2 + docker PHP 8.3 | `96dbb07` | cs OK (0/511), phpstan OK (оба, 0 ошибок/498 файлов), 603/603 (3731 assertion), ArchitectureTest OK (16/16, 17 assertions), validate valid |

Последний действующий прогон: **№5** на дереве `96dbb07c926fef9593a8660d37f6210c783a45e1` — все вердикты ниже относятся к нему.

Падения: нет.

Не запускалось: нет. `doctrine:schema:validate` не заявляется доказательством: на чисто мигрированной БД он ожидаемо расходится из-за partial-предикатов индексов outbox, которые по существующему паттерну проекта задаются только в миграции (аналогично partial-индексам `assets`/`files`/`users`); проверка схемы/индексов покрыта `OutboxMigrationTest`.

## Отчёт verify

| Измерение | Статус |
|-----------|--------|
| Completeness | 14/14 tasks, 9 ADDED/MODIFIED requirements (+1 REMOVED) |
| Correctness | 9/9 requirements covered, 23/23 scenarios |
| Coherence | Followed / 1 suggestion |

- [CRITICAL] нет.
- [WARNING] нет.
- [SUGGESTION] `doctrine:schema:validate` не зелёный из-за partial-индексов вне Doctrine-метаданных — существующий паттерн проекта, не регрессия change → вынесено в «Хвосты».

## Критик

### Раунд 1

Вердикт: NEEDS_WORK

- [major] `api/tests/Support/Trait/TestBed/OutboxTestBedTrait.php:22` — фикстура `insertRawOutboxIntent` писала `NOW()` в `TIMESTAMP(0)`, округление могло опережать PHP-время claim → плавающее падение `testUnknownTypeIsRetriedThenBecomesDead`.
  Сценарий: вызов в момент с фракцией ≥ .5 → `available_at` округлён вверх, claim с PHP `now` не находит строку, логов 0.
  Сделано: `created_at`/`available_at` пишутся из `new DateTimeImmutable()` с `Types::DATETIME_IMMUTABLE`, как в production-writer; тест стабилизирован (полный прогон и ×3 прогона класса).
- [minor] `OutboxRelayUseCase.php:258-261` — при `leaseSeconds = 1` порог `max(1, intdiv(1,2))` равен полному сроку, а не половине.
  Сценарий: `leaseSeconds = 1`, доставка 0.6 с → продление не происходит.
  Сделано: порог считается в микросекундах через `DateTimeImmutable::add(DateInterval)` (`renewAt`), 0.5 с для `leaseSeconds = 1`.
- [minor] `OutboxRelayUseCaseTest::testDeadAndProcessedRowsAreCleanedUpByRetention` — не доказывал батчевый цикл очистки.
  Сценарий: замена `while` на один вызов `deleteFinishedBefore` оставалась бы зелёной.
  Сделано: `testDeadAndProcessedRowsAreCleanedUpByRetentionInBatches` — 7 строк, 4 просроченных, `cleanupBatchSize = 1`, за один `relay()` удаляются все 4, свежие/future остаются.
- [minor] `OutboxRelayUseCaseTest::testLeaseLossAbortsRemainingIntentsAndKeepsForeignClaims` — не покрыта частичная потеря аренды (`0 < updated < count`).
  Сценарий: перехвачена 1 из 3 строк → остаток не доставлен, свой доставленный помечен, чужой claim сохранён.
  Сделано: `testPartialLeaseLossAbortsRemainingBatchAndKeepsOwnProcessedRows` (3 интента, `intents=3, updated=2`, processed только свой доставленный, чужой токен не перезаписан).
- [minor] `OutboxPayloadMapperTest` — контрактные литералы типов/полей закреплены не для всех 7 типов.
  Сценарий: переименование enum-case или поля payload не роняло тесты.
  Сделано: `testRoundTripsAllMessageTypesWithStableContractLiterals` пинит литеральные `type` и точный JSON для всех 6 событий (`storage.purge` — в `testRoundTripsStoragePurge` и тесте writer).
- [minor] `OutboxRelayUseCaseTest::testDeliveryLogsAreEmittedOnlyAfterCommittedOutcome` — не воспроизводил повтор транзакции результата.
  Сценарий: лог внутри повторяемого замыкания давал бы дубль.
  Сделано: `testDeliveryLogIsEmittedOnceWhenOutcomeTransactionRetries` с `RetryingOutcomeTransactionManager` и `TransactionProbeHandler`: ровно 1 запись лога, `inTransaction=false`, состояние результата применено.
- [minor] `OutboxRelayUseCaseTest::testRetryUsesExponentialBackoffWithCap` — удаление jitter из relay не роняло тест.
  Сценарий: `available_at` без jitter остаётся в заявленных диапазонах.
  Сделано: `testRetryDelayAppliesJitter` — 20 расчётов `retryDelaySeconds(1)` в `[60,66]`, `max > 60`; при удалении `addJitter` тест падает.
- [minor] `OutboxEntity`/миграция — `doctrine:schema:validate` на чисто мигрированной БД красный из-за partial-индексов.
  Сценарий: partial-предикаты заданы только в миграции (как у существующих `assets`/`files`/`users`), `schema:validate` предлагает пересоздать индексы без предикатов.
  Сделано: не заявляется доказательством; зафиксировано в «Проверках» и «Хвостах».

### Раунд 2

Вердикт: NEEDS_WORK

- [major] `api/src/Application/UseCase/Outbox/Action/OutboxRelayUseCase.php:264` — после `DateTimeImmutable::modify()` проверка `instanceof DateTimeImmutable` в PHP 8.3 (php-контейнер) всегда истинна, `composer phpstan` в контейнере падал (`instanceof.alwaysTrue`); на хосте PHP 8.2 PHPStan зелёный.
  Сценарий: `composer phpstan` в php-контейнере PHP 8.3 → 1 error, доказательство зелёного прогона отсутствует.
  Сделано: `renewAt` переписан на `DateTimeImmutable::add(DateInterval)` (дробная часть через `$interval->f`) без `modify()`/`instanceof`; `composer phpstan` зелёный на PHP 8.2 (host) и PHP 8.3 (docker); прогон №5 подтверждает.

Решение пользователя (после второго NEEDS_WORK): «ок делаем, без третьего раунда» — разрешено исправить `renewAt`, перепрогнать `test-runner` и завершить verify без третьего раунда `critic`.

## Хвосты

- `doctrine:schema:validate` на мигрированной БД расходится из-за partial-предикатов `IDX_OUTBOX_PENDING`/`IDX_OUTBOX_PROCESSED`/`IDX_OUTBOX_FAILED` вне Doctrine-метаданных — существующий паттерн проекта (`assets`, `files`, `users`); не влияет на рантайм и не блокирует archive. Ответственный: отдельный change при желании синхронизировать метаданные partial-индексов.

## Итог

Поставлено: generic transactional outbox с контрактом `type + payload` без PHP-классов в payload (7 стабильных типов), диспетчер и handlers в `Infrastructure/Outbox`, разделённые порты `OutboxWriterInterface` / `OutboxRelayRepositoryInterface` / `OutboxDispatcherInterface`, fencing-токен `claim_token` с продлением аренды между доставками (в т.ч. субсекундный порог), экспоненциальный backoff с жёстким потолком и jitter, терминальное `failed_at` с очисткой processed/dead батчами, `markExhaustedDead` с guard активной аренды, миграция `Version20261224130000` с конвертацией legacy и карантином `legacy.malformed`, обновлённые спеки/AGENTS/тесты. Воркер по типам осознанно вне scope; колонка `type` готова к будущему change.

При archive обновятся `openspec/specs/async/spec.md`, `openspec/specs/console-observability/spec.md`, `openspec/specs/files/cleanup/spec.md` (и Notes доменов `files`, `users/update`, `users/delete`, `assets/images`, `assets/update` уже актуализированы). Прогон №5 на текущем дереве зелёный, CRITICAL нет; change готов к финальному осмотру человеком и архивации после коммита.
