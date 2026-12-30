# Тесты (`api/tests`)

```
tests/
├── Application/    # UseCase / Service / Model / ValueObject / Utils — зеркало src/Application/
├── Presentation/   # зеркало src/Presentation/: Http (subscriber, ошибки) и Console (ConsoleRunSubscriber, команды)
├── Infrastructure/ # зеркало src/Infrastructure/ (mutex, messaging, security, routing)
├── Utils/          # зеркало src/Shared/Utils/
├── Integration/    # HTTP-контроллеры (Presentation; KernelBrowser + БД)
├── Support/        # TestBed, traits
│   ├── TestBed.php
│   └── Trait/
│       ├── TestBed/   — *TestBedTrait (seed через репозиторий)
│       ├── Model/     — Asserts*ModelTrait
│       └── Common/    — AssertMessengerTrait
├── DatabaseTestCase.php          # Kernel + TestBed, схема на setUp
├── DatabaseWebTestCase.php       # HTTP без заранее залогиненного пользователя
└── AuthenticatedWebTestCase.php  # демо-пользователь + логин
```

**Не создавать `tests/Unit/`** — слои лежат в корне `tests/`, как в `src/`; тесты персистентной модели — в `tests/Application/Model`, VO — в `tests/Application/ValueObject`.

---

## Слои

| Слой | Базовый класс | Что проверять |
|------|----------------|---------------|
| **`Application/UseCase/{Entity}/{Action,Query}`** | `DatabaseTestCase`, если есть БД / cache / messenger; иначе `PHPUnit\Framework\TestCase` | один `*UseCase` через `$this->bed->get(…)`; ответ `*ViewModel` vs персистентная `*Model` (`Asserts*ModelTrait`); search filter/sort; `clear()` + `find*` |
| **`Application/Service/{Entity}/Lifecycle` и `Application/Service/{Auth,Common}`** | то же | один `*Service` через `$this->bed->get(…)`: side effects после persist, пересчёт, cleanup |
| **`Application/{Model,ValueObject,Utils}` и `Utils/` (Shared)** | `TestCase` | `fromArray` / whitelist, инварианты VO и утилит — без БД; рендер ошибок проверяем в `Presentation/Http/ApiExceptionSubscriberTest` и `Infrastructure/Security/JwtAuthenticationFailureSubscriberTest`, форма конверта — в `Model/Http/ErrorResponseModelTest`, ответ — в Integration |
| **`Application/Cache/{Entity}`** | `TestCase` | ключ и TTL, попадание / промах / инвалидация — порт подменяется double'ом |
| **`Presentation/Console/**`** | `TestCase` (подписчик), `DatabaseTestCase` (команды с БД) | подписчик — события `ConsoleEvents` и записи `TestHandler`; команды — `CommandTester`: stdout, exit code, `INFO`/`WARNING`-записи через локальный `Logger`+`TestHandler` |
| **Integration `{Name}ControllerTest`** | `AuthenticatedWebTestCase` или `DatabaseWebTestCase` | HTTP status + error `codeId` |
| **`Application/Mapper` отдельно** | — | не тестируем |

```
Application/
├── ArchitectureTest.php                     # граница входа (сканирует src/, не зеркало)
├── Cache/{TaskGroup}/                       # *Cache: ключ, TTL, инвалидация
├── Event/{TaskGroup}/                       # *Event: контракт payload
├── UseCase/{Account,Asset,File,Notification,Outbox,Retention,Task,TaskGroup,User}/
│   ├── Action/      # write use case, *UseCase, execute()
│   └── Query/       # read use case, *QueryUseCase, execute()
├── Service/{Auth,Common}/                     # Service: технические шаги
├── Service/{Account,Asset,File,Notification,Task,User}/Lifecycle/  # Service: side effects после persist, пересчёт, cleanup
├── Model/{Account,Asset,File,Task,TaskGroup,User}/   # + SortModelTest в корне Model/
├── Policy/{Account,Asset,File,Task,User}/     # чистые предикаты
└── ValueObject/{Account,Common}/              # AccountNameVo, EmailVo, PhoneVo, MoneyVo

Utils/                # ArrayUtils, CacheKeyUtils, DateUtils
├── Asserts/
└── Http/

Integration/          # один тест на контроллер, зеркало Presentation/Controller/
├── Account/AccountControllerTest.php
├── Asset/AssetControllerTest.php
├── Auth/AuthControllerTest.php
├── File/FileControllerTest.php
├── Notification/NotificationPreferenceControllerTest.php
├── Task/TaskControllerTest.php
├── Task/TaskAssetControllerTest.php
├── Task/TaskTaskGroupControllerTest.php
├── TaskGroup/TaskGroupControllerTest.php
└── User/UserControllerTest.php
```

| Папка | Роль | Вход |
|-------|------|------|
| **UseCase/{Entity}/Action** | use case, изменение; имя `*UseCase` | `execute(*Model?, …context) → *ViewModel \| void` |
| **UseCase/{Entity}/Query** | use case, чтение (`list` / `get` / `search`); имя `*QueryUseCase` | `execute(…) → *ViewModel \| list \| page` |
| **Service/** (`Lifecycle`, `Auth`, `Common`) | Service: переиспользуемый шаг | свой публичный метод (`after*Persisted`, `recalculate*`, иногда `execute`) |

## Окружение тестов

- Транспорты `async` и `failed` — `in-memory://`; кэш — array (см. `config/packages/messenger.yaml`, `when@test`).
- Канал `command` в test исключён из `main`: логи команд перехватываются локальным `Logger`+`TestHandler`; для контейнерных сервисов с логгером (`OutboxRelayUseCase`) — `CommandLogCaptureTrait` (`withCommandLogger`: `pushHandler(new TestHandler())` на `monolog.logger.command` с `popHandler()` в `finally`). Канал `db` устроен так же (`!db` в `main` test/prod и dev console), для его перехвата — `DbLogCaptureTrait` (`withDbLogger` на `monolog.logger.db`).
- Password cost 4; схема БД пересоздаётся на `setUp` в `DatabaseTestCase`/`DatabaseWebTestCase`.
- Suites: `Unit` (`tests/Application`, `tests/Presentation`, `tests/Infrastructure`, `tests/Utils`) и `Integration` (`tests/Integration`); интеграционные проверки — HTTP-статус **и** `codeId`.
- Миграции: единая начальная `api/migrations/Version20261227090000.php` (без legacy-миграций); схема тестовой БД пересоздаётся `SchemaTool` на `setUp`.
- Retention/окружение: `DELETED_RETENTION_DAYS`, `SCHEDULER_DELETED_CLEANUP_CRON` (`app:data:cleanup-deleted`), `app.retention.batch_size`; команда пишет `Purged N record(s).` и `INFO`-сводку (`purged`) только при работе.
- `tests/Application/ArchitectureTest.php` — единственное исключение из «зеркало `src/Application`»: сканирует `src/` целиком и проверяет границу входа (Controller → `*UseCase`, job → `*UseCase` или `Service`, Service не зовёт use case, Service не открывает транзакцию), границу слоёв (Presentation не импортирует Infrastructure, идентичность — через `UserInterface`) и что от `*LockInterface` (строковые локи) зависит только `UseCase`, не `Service`; file-связи мутируются только через `FileAssignmentService::apply()`/`applyDelete()` — прямой вызов `replaceFiles()`/`deleteByEntityIds()` link-порта в Application запрещён (`testFileLinkMutationsGoThroughFileAssignmentService`). Роль класса определяется по namespace: `Application/UseCase/**` — use case (в `Action`/`Query`, имя `*UseCase` / `*QueryUseCase`), `Application/Service/**` — Service.
- `DoctrineLockUtils`/lock-порты требуют активной транзакции: вне `TransactionManagerInterface::run()` бросается `LogicException` (`DoctrineLockUtilsTest`). Строковые локи (`*LockInterface`) инжектятся только в UseCase; сервисы получают уже залоченные модели и не зависят от lock-портов (`ArchitectureTest::testOnlyUseCasesDependOnRowLocks`).
- `tests/Infrastructure/Logging/MonologConfigTest.php` — проверка `config/packages/monolog.yaml` (исключение из зеркала `src/Infrastructure/`, аналог конфигурационного теста, а не теста класса). Аналогичные конфигурационные тесты — `tests/Infrastructure/Scheduler/AppScheduleProviderTest.php` (расписание, включая `app:data:cleanup-deleted`) и `tests/Infrastructure/Persistence/Doctrine/SchemaConstraintsTest.php`; для outbox также есть unit-тесты `tests/Infrastructure/Outbox/OutboxPayloadMapperTest.php` и `OutboxDispatcherTest.php`; запись через `OutboxWriterInterface` проверяется в `DoctrineOutboxRepositoryTest`. Миграции схлопнуты в единую `api/migrations/Version20261227090000.php`, legacy-тест миграции удалён.
- Тесты целостности без FK: `tests/Infrastructure/Persistence/Doctrine/SchemaConstraintsTest.php` (в тестовой схеме нет FK, в метаданных нет `onDelete`/`cascade remove`/`orphanRemoval`), `tests/Application/UseCase/Integrity/Action/OrphanCleanupUseCaseTest.php`, доменные cleanup-тесты `tests/Application/UseCase/{Asset,Task,TaskGroup,User}/Action/*CleanupOrphansUseCaseTest.php`, `tests/Presentation/Console/Orphan/CleanupOrphansConsoleTest.php`; soft delete и физическая чистка — `tests/Application/UseCase/Retention/Action/DeletedCleanupUseCaseTest.php` и `tests/Presentation/Console/Retention/CleanupDeletedConsoleTest.php`.
- Аккаунты и accountless: `tests/Infrastructure/Security/SecurityUserTest.php` и `DoctrineUserProviderTest.php` (payload-aware контекст, роли, `lastAccountId`), `tests/Application/UseCase/Account/**`, `tests/Application/Policy/Account/AccountAccessPolicyTest.php`; интеграционный `tests/Integration/Account/AccountControllerTest.php`. `AuthenticatedWebTestCase` создаёт демо-пользователя с owned-аккаунтом и логинит с выбранным аккаунтом (`demoAccountId()`), `createAccountlessAuthenticatedClient()` — токен без `ROLE_ACCOUNT`; TestBed — `createOwnedAccount`, `createAccountFor`, `addAccountMember`, `uploadTmpImage(accountId, ownerId)`, `uploadGlobalTmpImage(ownerId)`, `accountRepository()`.
- Outbox-тесты: контейнерный relay — `OutboxRelayUseCaseTest` (через `$this->bed->get(OutboxRelayUseCase::class)`; ручная сборка relay из портов TestBed + стаб-диспетчер допускается для сценариев с нестандартным конфигом, например `cleanupBatchSize`), репозиторий — `DoctrineOutboxRepositoryTest`, setup-хелперы строк outbox — `OutboxTestBedTrait` (`outboxIds`, `outboxRow`, `updateOutboxRow`, `insertRawOutboxIntent`).
- Ретраи транзакции: классификация ошибок — unit `DoctrineRetryUtilsTest` (без БД, `PHPUnit\Framework\TestCase`); цикл ретраев, исчерпание, non-retryable constraint, восстановление `EntityManager` после сбоя `flush` и детерминированные дедлоки (`SELECT … FOR UPDATE` и `flush`) — `tests/Infrastructure/Persistence/Doctrine/DoctrineTransactionManagerTest.php` на реальном PostgreSQL. Второй процесс для дедлока — helper `tests/Support/Tool/deadlock_blocker.php` через `DeadlockBlockerProcess` (`proc_open`, `PHP_BINARY`, соединение из `Connection::getParams()`); блокер держит один лок и после сигнала `GO` запрашивает второй, `deadlock_timeout` блокера больше, чтобы жертвой был процесс приложения; вход — pipe, stdout/stderr пишутся во временные файлы (Windows не поддерживает non-blocking pipes); процесс, pipe и файлы закрываются/удаляются в `finally`. Репозитории в тестах ретраев не мокаются (мокаются только `EntityManagerInterface`/`Connection`/`LoggerInterface` в unit-проверке ошибки `commit()`).
- Порядок SQL-операторов (порядок блокировок строк): трейт `tests/Support/Trait/Tool/SqlQueryCaptureTrait` поверх `doctrine.debug_data_holder` (DoctrineBundle debug middleware в test) — `captureSql(callable)` возвращает SQL соединения `default`, `assertSqlOrder($statements, $needles)` проверяет порядок фрагментов. Применяется в тестах порядка удаления/обновления (`AssetLifecycleServiceTest`, `AssetUpdateUseCaseTest`, `AccountDeleteUseCaseTest`, `AccountMemberRemoveUseCaseTest`, `UserDeleteUseCaseTest`, `TaskDeleteUseCaseTest`), а также для проверки фиксированного числа SQL-запросов загрузки read-связей (`DoctrineRelationsTest`, `DoctrineAssetRepositoryTest`, `DoctrineTaskRepositoryTest`).

### Application UseCase и Service
1. С БД, cache или messenger — `extends DatabaseTestCase`. Репозитории, MessageBus и Cache **не** мокать; seed через `$this->bed->…`. Чистая логика без IO (`statusFromMembership`, search meta, `TaskUserListService`) — `PHPUnit\Framework\TestCase`, сервис собирается через `new`. Для account-scoped use case передавай `accountId` из `createOwnedAccount`/`createAccountFor`; accountless — пользователь без участия и `lastAccountId = null`.
2. В тесте вызывается класс под проверкой: `$this->bed->get(*UseCase::class)` для use case, `$this->bed->get(*Service::class)` для Service. У `*UseCase` (`Action`/`Query`) точка входа — `execute(…)`. У Lifecycle Service — его публичный метод. Чужой use case/Service — только чтобы увидеть последствие (list после create, login после смены пароля), не для подготовки состояния.
3. Прямой доступ к репозиторию — `$this->bed->*Repository()` (`userRepository`, `taskRepository`, `assetRepository`, `fileRepository`, `taskGroupRepository`, `notificationPreferenceRepository`), не `$this->bed->get(*RepositoryInterface::class)`.
4. Setup состояния — snapshot-хелперы TestBed (`createUser`, `createActiveTask`, `createFinishedTask`, `createTaskGroup`, `uploadTmpImage`, …). Не менять модель в тесте методами перехода, если тест не про этот переход. Seed-хелперы пишут через `$this->bed->run(...)`; прямой `save`/`delete` в тесте тоже оборачивается в `run` — репозитории не флашат, запись вне транзакции не сохраняется.
5. Выход `*UseCase` (`Action`/`Query`) — `*ViewModel` против персистентной `*Model` (`AssertsUserModelTrait`, `AssertsTaskModelTrait`, `AssertsTaskGroupModelTrait`, `AssertsAssetModelTrait`, `AssertsAssetDetailModelTrait`). Persist: `$this->bed->clear()` + `find*ById`.
6. User `/query` (filter/sort/pagination) — `UserSearchQueryUseCaseTest`. Whitelist meta без БД — `UserSearchMetaQueryUseCaseTest`.
7. Async side effects: `AssertMessengerTrait::assertDispatched($eventClass, times:, predicate:)` по `messenger.transport.async`. По умолчанию транспорт после assert сбрасывается (`resetTransport: true`). События и `storage.purge` пишутся в outbox внутри транзакции и доставляются воркером: в тесте перед проверкой вызови `$this->bed->relayOutbox()`.
8. **Typed fixtures:** вход use case — `new *Model(...)`. **Не** `*Model::fromArray`, **не** хелперы с `array $overrides`. `fromArray` / `fromArrayList` — только в `Application/Model` (парсинг wire).

### Integration
1. Один `{Name}ControllerTest` на контроллер из `Presentation/Controller/` (у Task их несколько: `Task`, `TaskAsset`, `TaskTaskGroup`).
2. Защищённые маршруты — `AuthenticatedWebTestCase` (`createAuthenticatedClient`,
`demoAuthorizedServer`, `demoAccountId`, `createAccountlessAuthenticatedClient`).
   Публичный Auth — `DatabaseWebTestCase`.
3. Success — status (+ smoke вроде register → login).
4. Errors — status **и** `ErrorResponseModel.codeId` (`decodeErrorModel`, `ErrorCodeEnum`); для accountless-токена на account-scoped маршрутах — `403 ACCOUNT_REQUIRED`.
5. Не дублировать field-map Model и use-case / Infra-эффекты из Application.
6. Request body — `(new *Model(...))->toArray()`; не собирать payload руками как `array`.
7. Изоляция данных: чужие ресурсы/аккаунты — `404` (или `422` для ссылок из тела), списки/поиск/получение пользователей — только участники текущего аккаунта; файл-аватар (ссылка `avatar_file_id`) доступен из любого аккаунта и переживает удаление исходного аккаунта.
8. Файловые сценарии: `uploadTmpImage($accountId, $ownerId)` / `uploadGlobalTmpImage($ownerId)` создают owner-scoped файл (аккаунт не хранится в файле); `createCompletedUploadCandidate($accountId, $ownerId)` — файл с `Completed` upload-сессией; после `PUT /api/users/{id}` аватар — ссылка `users.avatar_file_id`, файл MAY одновременно быть привязан к ассетам и доступен из других аккаунтов.
