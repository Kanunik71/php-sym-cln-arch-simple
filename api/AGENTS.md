# Архитектура `api/src` — соглашения

Короткий документ: **где что лежит, как называется, как течёт данные**.
Детали по слоям — в вложенных файлах:

| Файл | Про что |
|------|---------|
| [`src/Application/AGENTS.md`](src/Application/AGENTS.md) | правила слоя Application: роли UseCase и Service, три роли Model, VO, Port, оркестрация, delete, масштаб, `Utils` |
| [`src/Infrastructure/AGENTS.md`](src/Infrastructure/AGENTS.md) | Doctrine, кэш, очереди, security, storage, роутинг, notification |
| [`src/Presentation/AGENTS.md`](src/Presentation/AGENTS.md) | правила слоя Presentation: тонкий вход, границы импортов, маршруты и доступ, маппинг исключений → HTTP, формы команд |
| [`src/Shared/AGENTS.md`](src/Shared/AGENTS.md) | Shared: какие хелперы имеют право быть общими, что уехало в `Application/Utils` и `Presentation/Http` |
| [`tests/AGENTS.md`](tests/AGENTS.md) | базы тестов, фикстуры, правила интеграционных проверок |

---

## Слои

```
api/src/
├── Application/     # use case'ы: UseCase, Service, Model, Policy, Port, Mapper, Cache, Event, Exception, Enum, ValueObject, Utils
├── Infrastructure/  # Doctrine, Redis, RabbitMQ, JWT, storage, адаптеры
├── Presentation/    # HTTP-контроллеры, консольные команды, HTTP-край (Http/)
└── Shared/Utils/    # кросс-слойная техника: UidUtils, DateUtils, ArrayUtils, CacheKeyUtils, ContainerUtils
```

Внутри `Application/` персистентная модель, Value Object, enum, события и
исключения живут рядом с use case'ами, отделённые папками; зависимости от
внешнего мира идут только через `Port/`.

### Правило зависимостей

```
Presentation  ──►  Application  ──►  Port  ◄──  Infrastructure
                                  └──►  Shared/Utils
```

- `Application` **не импортирует** `Infrastructure` — только `Port/`.
- `Infrastructure` реализует `Port/`, наружу отдаёт `Application/Model`.
- `Presentation/Controller` вызывает `*UseCase::execute`; `Console` и
  `MessageHandler` входят в use case (`UseCase/{Entity}/Action|Query`) или
  технический `Application/Service`.
- `Shared/Utils` — техника без привязки к слою (`UidUtils`, `DateUtils`,
  `ArrayUtils`, `CacheKeyUtils`, `ContainerUtils`); про домен и про wire-форматы не знает,
  `Application` не импортирует. Разбор wire-значений живёт в
  `Application/Utils/Wire`.

Проверка: `grep -rn "use App\\Infrastructure" api/src/Application` — пусто;
граница входа — `tests/Application/ArchitectureTest.php`.

---

## Аккаунты и контекст

- **Account** — домен `accounts`/`account_users`: владелец (`owner`), роли
  `owner|admin|member`; `owner` управляет аккаунтом, `owner`/`admin` —
  участниками. Пользователь может не состоять ни в одном аккаунте
  (accountless-режим).
- Account-scoped сущности (`tasks`, `task_groups`, `assets`, `file_uploads`,
  `refresh_tokens`, `user_notification_preferences`) несут `accountId`; UseCase
  и порты получают явный `string $accountId`. `files` — owner-scoped
  S3-объект без `accountId` и `status`; область задаёт сущность-цель привязки.
  Lookup/мутации/локи — по `(id, accountId)`: чужой или soft-deleted ресурс —
  `404`, ссылка из тела на ресурс другого аккаунта — `422` с доменным
  `NOT_FOUND`. Список/поиск/получение пользователей — только участники
  текущего аккаунта.
- JWT содержит nullable `accountId` и роли: `ROLE_USER` без аккаунта и
  `ROLE_USER` + `ROLE_ACCOUNT` с выбранным аккаунтом. Account-scoped маршруты
  требуют `ROLE_ACCOUNT` (accountless-токен получает `403 ACCOUNT_REQUIRED`);
  без аккаунта доступны публичный auth, подписанные download/PUT upload,
  `GET/POST /api/accounts` и `POST /api/auth/switch-account`.
- **Файлы**: `files` хранит `owner_id`, метаданные и `storage_key` (без
  `account_id`/`status`); привязки — отдельные типизированные таблицы/колонки
  (`asset_file`, `users.avatar_file_id`). Привязать можно только свой активный
  файл; один файл MAY быть привязан к нескольким сущностям (аватар и ассеты).
  Account-scoped область — у сущности-цели, не у файла. Временный кандидат —
  `Completed` upload-сессия до TTL; отдельной `Temporary`-очистки файлов нет.
- **Soft delete и retention**: `accounts`, `users`, `tasks`, `task_groups`,
  `assets`, `files` помечаются `deleted_at`; технические строки (`refresh_tokens`,
  `account_users`, `user_notification_preferences`, join-таблицы, не-`Completed`
  `file_uploads`) чистятся сразу явными операциями. Физическая чистка soft-deleted выполняется
  командой `app:data:cleanup-deleted` по истечении `DELETED_RETENTION_DAYS`
  (отложенный `storage.purge`); `FileDetachedEvent` несёт только `fileId`.

---

## Таблица суффиксов

Каждый класс **в `Application/` и `Presentation/`** имеет ровно один суффикс,
однозначно определяющий его роль.

### Application

| Суффикс | Назначение | Пример |
|---------|-----------|--------|
| **Model** | Wire-структура: persistence, request, response, criteria, pagination, page | `UserModel`, `UserUpdateModel`, `UserPageModel`, `PaginationModel` |
| **Enum** | Закрытое множество значений | `TaskStatusEnum`, `FilterOperatorEnum` |
| **Vo** | Value Object: инвариант поля | `EmailVo`, `PhoneVo`, `MoneyVo` |
| **Exception** | Исключение use case с `codeId` | `TaskNotFoundException` |
| **Event** | Факт для Messenger | `UserUpdatedEvent` |
| **RepositoryInterface** | Контракт репозитория (Port) | `UserRepositoryInterface` |
| **Interface** | Прочий контракт | `CacheInterface`, `ArrayableModelInterface` |
| **UseCase** | Use case: `UseCase/{Entity}/Action` — запись, `UseCase/{Entity}/Query` — чтение; оркестрация | `UserUpdateUseCase`, `UserListQueryUseCase` |
| **Service** | Переиспользуемый шаг (`Service/{Entity}/Lifecycle`, `Service/Auth`, `Service/Common`) | `UserLifecycleService`, `RefreshTokenService` |
| **Policy** | Предикаты предусловий (auth, uniqueness, exists) без I/O и без исключений — факты передаёт вызывающий | `TaskAccessPolicy`, `PasswordPolicy` |
| **Cache** | Политика ключей и TTL | `TaskGroupSummaryCache` |
| **Mapper** | Application `*Model` → response `*Model` | `UserViewModelMapper`, `FileItemModelMapper` |
| **Utils** | Чистые функции: `Utils/Wire` — разбор wire-значений и whitelist, `Utils/Collection` — массивы, батчи, enum | `InputAssertUtils`, `CollectionUtils` |

### Infrastructure

| Суффикс | Назначение | Пример |
|---------|-----------|--------|
| **Entity** | Модель таблицы БД (Doctrine) | `UserEntity` |
| **Mapper** | `*Model` ↔ Entity | `UserMapper` |
| **Repository** | Реализация `*RepositoryInterface` | `DoctrineUserRepository` |
| **Adapter** | Обёртка над библиотекой | `LocalFileStorageAdapter`, `SymfonyMailerAdapter` |
| **Mutex** | Межпроцессный мьютекс на `symfony/lock` (Application-порт `*MutexInterface`) | `TaskGroupMutex` |
| **Provider** | Внешний ресурс | `LexikTokenProvider`, `LocalFileDownloadUrlProvider` |
| **MessageHandler** | Асинхронный обработчик Event | `UserUpdatedMessageHandler` |
| **Subscriber** | Слушатель событий библиотеки/фреймворка | `JwtAuthenticationFailureSubscriber` |
| **Service** | Техническая реализация | `RedisCacheService` |

### Presentation / Shared

| Суффикс | Назначение | Пример |
|---------|-----------|--------|
| **Controller** | HTTP | `UserController` |
| **Console** | CLI | `RecalculateTaskGroupsConsole` |
| **Subscriber** | Слушатель ядра: HTTP-край (`Presentation/Http`) и CLI-край (`Presentation/Console`) | `ApiExceptionSubscriber`, `ConsoleRunSubscriber` |
| **Utils** | Статические хелперы (живут только в `Shared`) | `UidUtils`, `DateUtils` |

### Без суффикса

| Слой | Что | Пример |
|------|-----|--------|
| Infrastructure | Framework-coupled имена | `SymfonyPasswordHasher`, `SymfonyMutexHandle`, `TwigEnvironmentFactory`, `SecurityUser` |
| Infrastructure | Вспомогательные семейства Doctrine | `*EntityFetcher`, `*Applier`, `*DoctrineMap`, `Doctrine*Utils` |
| Infrastructure | Загрузка read-связей (Relations) | `DoctrineRelations`, `DoctrineRelationsFactory`, `EntityRelationMap`, `ListRelationMap`, `*RelationsLoader`, `*Row` (`TaskUserRow`) |

**Отклонения от правила в текущем коде** (не чинить здесь — фиксируются как
change, если понадобится):

- `SymfonyPasswordHasher` — обёртка над библиотекой без суффикса `Adapter`.

---

## Application: вход / выход / внутри

```
HTTP         → *Model::fromArray  → *UseCase::execute($model, …context) → response Model | void
CLI / worker → аргументы/handler  → UseCase / Service-метод(...)         → Model | скаляр | void
```

| Слой | Роль | Выход наружу |
|------|------|--------------|
| **Model** | request + response (JSON) | да, response Model |
| **Enum** | закрытое множество | только как поле Model |
| **UseCase** (`Action` / `Query`) | use case (вход из Controller или другого use case) | **только** response Model \| void |
| **Service** | переиспользуемый шаг (вход из use case, Console, MessageHandler) | Model \| скаляр \| void |
| **Policy** | предикаты предусловий по переданным фактам (auth, uniqueness, exists) | решение (`bool`, `?string`, значение) — без исключений |
| **Port** | контракт к Infrastructure | — |

**Use case живёт в `Application/UseCase/{Entity}/Action|Query`.** Имя класса —
`*UseCase`, у `Query` — `*QueryUseCase`. Других ролей входа нет;
`Application/Service/**` — только переиспользуемый Service, имена подпапок
(`Lifecycle`, `Auth`, `Common`, новые) роли не задают. Граница входа:

| Роль | Вход | Вход из | Выход |
|------|------|---------|-------|
| **Action** (`UseCase/{Entity}/Action/*UseCase`) | `execute(*Model?, …context)` | Controller, UseCase | `*ViewModel` \| void |
| **Query** (`UseCase/{Entity}/Query/*QueryUseCase`) | `execute(…)` | Controller, UseCase | `*ViewModel`, list, page |
| **Service** (`Service/**`) | свой метод (`after*Persisted`, `recalculate*`) или `execute` для job | UseCase, Console, `*MessageHandler` | void \| факты для вызывающего |

Service не вызывает use case, Controller не вызывает Service. Job входит в use
case или технический Service. Транзакцию открывает use case, Service — только
участвует; batch use case открывает по одной короткой транзакции на батч. Проверяется тестом `tests/Application/ArchitectureTest.php`.

Подробности — в [`src/Application/AGENTS.md`](src/Application/AGENTS.md).

---

## Model

Три роли в одном суффиксе `Model`, различаются папкой:

| Размещение | Роль | Пример |
|-----------|------|--------|
| `Model/{Entity}/` | Persistence — зеркало колонок, вход репозитория | `UserModel`, `TaskModel` |
| `Model/{Entity}/Action/` | Request (запись) | `UserUpdateModel`, `TaskCreateModel` |
| `Model/{Entity}/Read/` | Response (чтение) | `UserViewModel`, `TaskPageModel` |
| `Model/Common/` | Общее: пагинация, сортировка, фильтры, meta | `PaginationModel`, `SearchQueryMetaModel` |
| `Model/Http/` | Формат ошибки | `ErrorResponseModel` |

`Action/` и `Read/` — база; другие подпапки `Model/{Entity}/` — логическая
группировка, роль модели определяется назначением.

- Persistence `*Model` наружу не сериализуется — только `Read/*ViewModel`.
- Entity не покидают Infrastructure; в поле Model — typed enum, не `string`.
- Роли различаются именами: `*ResponseModel` — один из вариантов, не шаблон.

Правила Model, Enum и VO — в [`src/Application/AGENTS.md`](src/Application/AGENTS.md#model).

---

## Mapper

| Слой | Суффикс | Направление | Пример |
|------|---------|-------------|--------|
| Application | `*Mapper` | persistence `*Model` → response `*Model` | `UserViewModelMapper` |
| Infrastructure | `*Mapper` | `*Model` ↔ Entity | `UserMapper` |

Слой различается папкой, а не суффиксом: `Application/Mapper/` против
Infrastructure `Persistence/Doctrine/Mapper/`. Инфикс `Model` в имени — часть
имени маппируемого типа (`UserViewModel`, `FileItemModel`), а не обязательная
часть суффикса.

`FileItemModelMapper` — особый случай: `fileId` / `fileIds` → `FileItemModel`
(собирает подписанный URL). `OutboxPayloadMapper` (`Infrastructure/Outbox/`) —
особый случай Infrastructure Mapper: проверка соответствия `OutboxTypeEnum`
(словарь контракта живёт в `Application/Enum/Outbox/`) и класса payload-объекта,
сериализация payload'ов outbox (событие/эффект ↔ `type` + JSON-объект полей), а
не `*Model` ↔ Entity (см. абзац Outbox в
[`src/Infrastructure/AGENTS.md`](src/Infrastructure/AGENTS.md)).

---

## Детали Application

Карта тем; правила — в [`src/Application/AGENTS.md`](src/Application/AGENTS.md).

| Тема | Раздел |
|------|--------|
| UseCase и Service: Action / Query / Lifecycle, `list` ≠ `query` | [UseCase и Service](src/Application/AGENTS.md#usecase-и-service) |
| Model, Enum, ValueObject | [Model](src/Application/AGENTS.md#model) |
| Port: что и когда возвращает | [Port](src/Application/AGENTS.md#port) |
| Аккаунты, accountless-режим, файлы | [Аккаунты и accountless-режим](src/Application/AGENTS.md#аккаунты-и-accountless-режим) |
| Mapper, Cache, Policy, Event, Exception | [Оркестрация](src/Application/AGENTS.md#оркестрация) |
| Удаление, soft delete и retention | [Delete orchestration](src/Application/AGENTS.md#delete-orchestration) |
| Масштаб, keyset, стриминг | [Масштаб и batch-переборы](src/Application/AGENTS.md#масштаб-и-batch-переборы) |
| `array`/`mixed` только на wire | [Границы типизации](src/Application/AGENTS.md#границы-типизации) |

---

## Чеклист

1. Слой и **один** суффикс (кроме framework-coupled имён Infrastructure)
2. `Presentation → Application → Port ← Infrastructure`: Application не импортирует Infrastructure
3. Use case — `Application/UseCase/{Entity}/Action|Query/*UseCase` (`*QueryUseCase` для Query); `execute` наружу — **только** response Model \| void
4. Граница входа: Controller → `*UseCase`, job → `*UseCase` или технический `Service`; Service не зовёт use case; транзакция — у use case (batch use case — по одной на батч), `flush` — один в конце `TransactionManagerInterface::run`
5. Persistence `*Model` отдельно от request (`Action/`) и response (`Read/`); Entity не выходит из Infrastructure
6. Enum — `Application/Enum/`, в поле Model — typed enum
7. `*RepositoryInterface` — только в `Application/Port/`; наружу Model или скаляр
8. `CacheInterface` — только в `*Cache`; кеш владеет ключом и TTL; async: побочные эффекты (события, удаление storage) пишутся продюсерами в outbox (`Port\Outbox\OutboxWriterInterface`: `OutboxTypeEnum` + объект payload) внутри транзакции; адаптер `DoctrineOutboxRepository` (`OutboxWriterInterface`) кодирует payload через `OutboxPayloadMapper` (весь батч до записи) и пишет raw-INSERT; доставляет только воркер `app:outbox:relay` (`OutboxRelayUseCase` → `OutboxDispatcherInterface::deliver`, claim по lease с токеном `claim_token`, backoff, терминальный `failed_at`); worker-порт `OutboxRelayRepositoryInterface` видит только relay; `MessageBusInterface::dispatch` вызывает только handler в `Infrastructure/Outbox` (id интента — idempotency key)
9. Внешних ключей и каскадных удалений в БД и ORM (`cascade remove`/`orphanRemoval`) нет: ссылки и owned-строки удаляются явно, временных сирот чинит `app:orphans:cleanup` (`Application/UseCase/Integrity`), soft-deleted чистятся `app:data:cleanup-deleted` (`Application/UseCase/Retention`)
10. Account-scoped UseCase/порт получает `$accountId`; accountless-токен не проходит `ROLE_ACCOUNT` (`403 ACCOUNT_REQUIRED`); пользовательские read-модели не содержат данных аккаунтов
11. Перебор больших коллекций — только в фоне, keyset + `BatchUtils::stream`; в HTTP — пагинация или `listByIds`
12. Детальные правила Application — в [`src/Application/AGENTS.md`](src/Application/AGENTS.md#чеклист)

---

## Чего в этом документе нет

- **`Command` / `Query` / `*CommandHandler` / `*QueryHandler`** — вход use case'а
  это `*Model` + контекст, обёртка в отдельный класс не используется.
- **`*RepositoryInterface` в Domain** — репозитории только в `Application/Port/`.
- **Presentation/Request** — отдельного слоя нет; payload = `*Model`.
- **Списка файлов и классов** — это состояние кода, а не архитектура.
