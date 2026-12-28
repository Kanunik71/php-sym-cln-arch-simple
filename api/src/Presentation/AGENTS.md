# Presentation: тонкий слой входа

Правила слоя, а не карта классов; примеры на `{Entity}` / `Foo`. Смежные
документы: карта слоёв и суффиксы — [`api/AGENTS.md`](../../AGENTS.md), роли
Application — [`Application/AGENTS.md`](../Application/AGENTS.md), wire-контракт
(поля JSON, статусы, `codeId`) — [`openspec/specs/`](../../../openspec/specs/),
покрытие тестами — [`tests/AGENTS.md`](../../tests/AGENTS.md).

## Форма слоя и зависимости

`Controller/{Entity}/*Controller` (HTTP), `Console/{Entity}/*Console` (CLI) и
`Http/` — HTTP-край приложения: `ApiExceptionSubscriber` превращает исключение
в конверт ошибки и статус. `Console/ConsoleRunSubscriber` — CLI-край: пишет одно
структурированное событие завершения прогона в канал `command`. Общий код —
только `Controller/BaseController`: идентичность (`getCurrentUserId`,
`getCurrentAccountId`), разбор тела (`requestPayload`). Второй общий класс означал бы, что логика уезжает из
Presentation; framework-edge subscriber'ы (`Http/`, `Console/`) — не shared-хелперы.
Первый уровень — **сущность**, роль задаёт суффикс: в тонком слое «какой ресурс»
важнее «какая роль» (в `Application` первый уровень — роль, в `Infrastructure` —
технология). Вложенный ресурс — в папке родителя:
✅ `Controller/Task/TaskAssetController`
для `/api/tasks/{taskId}/assets`, ❌ `Controller/Asset/TaskAssetController`.

Можно: `Application/UseCase/**/{Action,Query}` (вход use case из Controller и
job), технические `Application/Service/**` для job-шагов,
`Application/Model/**` (`fromArray` на входе, response Model на выходе),
`Application/Exception/**`, `Application/Utils/Wire/**` (`InputAssertUtils`:
разбор payload и CLI-аргументов), Symfony
(`HttpFoundation`, `Route`, `IsGranted`, `HttpKernel\Event\*`, `KernelEvents`,
`Console\*`, `Uid\Uuid`, `DependencyInjection\Attribute\Autowire` для сервиса
`app.logger.command` — best-effort обёртки канала `command`), `Psr\Log\LoggerInterface`. Нельзя:
`Port/` (исключение — `Port/Security/AccountAwareUserInterface` для чтения
выбранного аккаунта в `getCurrentAccountId()`), `Policy/`, `Cache/`, `TransactionManagerInterface`, Doctrine,
`Infrastructure/**`, `Application/Utils/Collection/**` (это внутренность
use case'ов). Проверки — `ArchitectureTest`
(`testControllerEntersThroughUseCase`, `testPresentationDoesNotDependOnInfrastructure`).

Идентичность приходит через контракт Symfony: `BaseController::getCurrentUserId()`
берёт `UserInterface::getUserIdentifier()`, чей инвариант «identifier — id
агрегата, а не email» держит `SecurityUser` (пин —
`tests/Infrastructure/Security/SecurityUserTest.php`). `getCurrentAccountId()`
читает `AccountAwareUserInterface::getAccountId(): ?string`; `SecurityUser`
реализует этот Application-порт. `Infrastructure` контроллерам не нужен.

## Controller

Один метод = один endpoint = ровно один `*UseCase::execute`.

- **body** — `requestPayload($request)`, он же отсекает не-объект; ❌ `json_decode`
  руками. **query** — `*Model::fromArray($request->query->all())`; ❌
  `$request->query->get('page')`. **путь** — параметр метода, **контекст**
  (`userId`, `currentUserId`, для account-scoped операций — `accountId` из
  `getCurrentAccountId()`) — именованный аргумент `execute`, пустая
  request-Model «ради одного id» не заводится:
  ✅ `$useCase->execute(FooCreateModel::fromArray($this->requestPayload($request)), id: $id, userId: $actor);`
- **Выход** — `$this->json($viewModel)`, create → 201, `void` → 204 (❌ 200 с
  `null`). Не-JSON — обёртка готового Model (`StreamedResponse` из download-Model:
  `stream`, `mimeType`, `originalName`): ❌ контроллер открывает файлы и выводит
  заголовки из предметных данных. Response Model на выходе не правится.
- `multipart`, заголовки, подписанные query-параметры — техника Presentation, она
  законна. Ветвление по домену (какой mime разрешён, что значит этот размер) —
  правило Application: request Model или use case.
  ❌ `if ($repo->exists($id)) { … }` и `$payload['ownerId'] = $actor;` в контроллере.

## Маршруты и доступ

| Что | Правило |
|-----|---------|
| путь, имя | `/api/{resource}` (множественное, kebab); вложенный — `/api/{parent}/{parentId}/{child}`; `name: '{resource}_'` на классе + действие на методе ⇒ `{resource}_{action}` (`task_assets_attach`) |
| методы, параметры | `methods` явно; `GET`/`DELETE` без body; UUID — `requirements: ['id' => '[0-9a-fA-F-]{36}']`, параметр из префикса — на классе |
| доступ | `#[IsGranted('ROLE_USER')]` на классе ресурса; account-scoped ресурсы — дополнительно `#[IsGranted('ROLE_ACCOUNT')]`; на методе — если метод отличается от класса. Без аккаунта доступны только публичный auth (`register`/`login`/`refresh`/`logout`), подписанные download/PUT upload, `GET/POST /api/accounts` и `POST /api/auth/switch-account`. Без атрибута — публичные контракты: `Auth` и скачивание по подписанному URL |

Права не проверяются в теле метода: `getCurrentUserId()` — идентичность,
`getCurrentAccountId()` — выбранный аккаунт токена, решение о доступе к
ресурсу — Policy use case (scope по `accountId`). Accountless-токен на
account-scoped маршруте получает `403 ACCOUNT_REQUIRED` от
`ApiExceptionSubscriber` (по ролям токена при `AccessDenied`), а не от use case.

## Console

Имя `app:{domain}:{action}`, `description` — одно предложение; `#[AsCommand]` +
`extends Command`, в конструкторе `parent::__construct()`. Job входит в use case
(`Application/UseCase/**/{Action,Query}`) или в технический `Service`: у job нет
актора, Policy и response Model. Аргументы — в `configure()`, разбор через
`InputAssertUtils::requiredString`; размер батча и retention — параметр
конфигурации, не литерал. Итог — одна строка `writeln` и `Command::SUCCESS`,
`FAILURE` — когда задача не выполнена по данным, а не по исключению. Оркестрация,
keyset и `BatchUtils::stream` — в use case (❌ `while` с батчами в команде);
расписание задаёт `Infrastructure/Scheduler` через `RunCommandMessage`.

Логи команд идут в канал `command` (`LoggerInterface` через
`#[Autowire(service: 'app.logger.command')]` — best-effort адаптер, сбой записи
лога не меняет исход команды): команда пишет `INFO`-сводку
только при выполненной работе (`purged`/`deleted`/`processed`/`repaired`, поле `command`),
пустой прогон оставляет только `DEBUG`-событие завершения от
`ConsoleRunSubscriber`; ручной пересчёт пишет `INFO`/`WARNING` с
`task_group_id`. `ConsoleRunSubscriber` пишет `DEBUG`-событие завершения каждой
консольной команды (`command`, `run_id`, `outcome`, `exit_code`, `duration_ms`)
или `ERROR` с `exception` при необработанном исключении. В контекст не
попадают сырые CLI-аргументы и секреты. `writeln` и коды возврата остаются
пользовательским контрактом команды.

## Ошибки → HTTP

Статус задаёт **роль отказа**, а не класс исключения и не эндпоинт. Контроллер
исключения не ловит: `ApiExceptionSubscriber` превращает `CodedExceptionInterface`
в ответ по роли; тело собирает `ErrorResponseModel::fromThrowable` (Application).

| Роль (`FailureRoleEnum`) | Когда | Статус |
|--------------------------|-------|--------|
| `MalformedPayload` | запрос не разбирается: битый JSON, тип/обязательность поля, UUID-формат, `page`/`perPage`/`sort`/`filter`, multipart | 400 |
| `UnprocessablePayload` | значение поля или ссылка из тела нарушает правило (`ValidationException`, `*NotFoundException::forPayload`, `Unauthorized*AccessException::forPayload`) | 422 |
| `TargetResourceMissing` | не найден ресурс, на который направлен запрос (id из маршрута) | 404 |
| `AccessDenied` | запрошенный ресурс (цель операции, не вложенная ссылка из тела) существует, но недоступен (`Unauthorized*AccessException::create`/`forUser`) | 403 |
| `StateConflict` | `*AlreadyExistsException`, `InvalidTaskStatusTransitionException` | 409 |
| `Unauthenticated` | `InvalidCredentialsException`, `InvalidRefreshTokenException` | 401 |
| `InternalError` | нарушение инварианта после записи/чтения (`*NotFoundException::afterGet`) | 500 |
| path-id, не разбираемый как UUID | `Symfony\Uid` при обработке `{id}` | 422 |
| `AccessDenied` у токена без `ROLE_ACCOUNT` | account-scoped маршрут с accountless-токеном (`ApiExceptionSubscriber` явно собирает `ErrorResponseModel` с `codeId = ACCOUNT_REQUIRED`) | 403 |
| дошло до ядра | `HttpExceptionInterface`, `AccessDeniedException`, прочее `InvalidArgumentException`/`LogicException` | из исключения / 403 / 500 (в prod текст маскируется) |

- Роль — свойство **характера отказа**, а не имени класса: фабрики
  `forResource()` / `forPayload()`. Значение называет тот, кто его знает: use case
  (параметр `execute` vs поле request-Model).
- Разбор request — `BaseController::parse`:
  `InvalidArgumentException` из `fromArray`/`requestPayload` нормализуется в
  `MalformedRequestException` (`400`). Контроллер пишет
  `$this->parse(fn () => Model::fromArray($this->requestPayload($request)))`;
  `execute` и `toArray` не оборачиваются.
- UUID из тела (`avatarFileId`, `taskIds`) проверяется на разбираемость в
  `fromArray` (`InputAssertUtils::requiredUuid`) → `400`. UUID в path в `fromArray`
  не попадает: строка формата маршрута, но не UUID, падает в use case и даёт `422`.
- `codeId` берётся из исключения (`ErrorCodeEnum`), статус — из роли: это две
  независимые оси контракта. Один `codeId` может прийти с разным статусом
  (`TASK_NOT_FOUND` — 404 для маршрута, 422 для тела) — их различает роль.
- Контроллер не строит конверт ошибки и не выбирает статус: рендер — в
  `Http/ApiExceptionSubscriber`. `catch` допустим для нормализации типа
  исключения (как `BaseController::parse`); ❌ собирать конверт в контроллере
  вручную, ❌ `catch (Throwable)`. Исключение — проверка ролей токена в
  `ApiExceptionSubscriber` для `403 ACCOUNT_REQUIRED`.
- **401 от security рендерит не подписчик исключений**, а
  `Infrastructure/Security/JwtAuthenticationFailureSubscriber`: он подписан на
  события Lexik (`on_jwt_not_found`, `on_jwt_expired`, `on_authentication_failure`)
  и отдаёт тот же конверт с `INVALID_CREDENTIALS`. Поэтому в `ApiExceptionSubscriber`
  нет ни `RESPONSE`-листенера, ни разбора чужих JSON.
- Новое исключение ⇒ спека эндпоинта + интеграционный тест (status + `codeId`).
  Карту статусов вести не нужно: `match` по роли exhaustive (PHPStan), значения
  закреплены `ApiExceptionSubscriberTest`.

## Чеклист

1. Контроллер — только `*UseCase`, один `execute` на метод; Console — `*UseCase` или технический `*Service`.
2. Вход: `requestPayload` / `*Model::fromArray($request->query->all())` / именованный контекст.
3. Выход: `$this->json($viewModel)` | 201 | 204 | StreamedResponse из готового Model; response Model не правится.
4. Нет репозиториев, Policy, Cache, транзакций, Doctrine, `Infrastructure/**` — идентичность только через `UserInterface` (+ `AccountAwareUserInterface` для `getCurrentAccountId()`).
5. Маршрут: `/api/{resource}`, `{resource}_{action}`, явные `methods`, UUID в `requirements`, `IsGranted` на классе; account-scoped — `ROLE_ACCOUNT`.
6. Команда: `app:{domain}:{action}`, `configure()` + `InputAssertUtils`, `SUCCESS`/`FAILURE`, без обходов; лог — канал `command`, `INFO` только при работе, без сырых аргументов; `--account-id` у пересчёта групп обязателен.
7. Ошибки: контроллер не строит конверт и не выбирает статус; статус — из `FailureRoleEnum`, `codeId` — из исключения.
8. Каждый контракт ошибки покрыт интеграционным тестом (status + `codeId`).
