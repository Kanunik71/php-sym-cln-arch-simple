# Application: архитектура слоя

Слой `Application` — место, где живёт use case. Документ отвечает на вопрос
«как устроен слой и как принимать решения в новом коде», а не «что где сейчас
лежит».

| Здесь | Не здесь |
|-------|----------|
| роли классов и их ответственность | HTTP-методы, поля JSON, статусы, `codeId` → [`openspec/specs/`](../../../openspec/specs/) |
| правила зависимостей и границ | карта слоёв и таблица суффиксов → [`api/AGENTS.md`](../../AGENTS.md) |
| инварианты, которые нельзя нарушать | Doctrine, Redis, Messenger, storage → [`src/Infrastructure/AGENTS.md`](../Infrastructure/AGENTS.md) |

Примеры построены на плейсхолдерах (`{Entity}`, `Foo`, `Bar`): документ
описывает правило, а не текущий набор классов. Конкретные имена появляются
только там, где имя и есть правило (суффиксы `Mapper`, роли Model).

---

## Форма слоя

Первый уровень — **роль**, второй — сущность (`{Entity}/`). Персистентная
модель, VO, enum, события и исключения — такие же артефакты слоя, как UseCase,
Service и Port; роль артефакта задают папка и суффикс.

```
Application/
├── UseCase/        # {Entity}/Action | Query — use case; имя *UseCase (*QueryUseCase для Query)
├── Service/        # {Entity}/Lifecycle, Auth, Common — переиспользуемый шаг
├── Model/          # persistence + request + response
├── ValueObject/    # инвариант поля
├── Enum/           # закрытое множество
├── Mapper/         # persistence Model → response Model
├── Cache/          # {Entity}/*Cache — ключ, TTL, инвалидация
├── Policy/         # предусловия use case
├── Port/           # контракт к Infrastructure
├── Event/          # факт для очереди
├── Exception/      # coded-исключение
└── Utils/          # чистые функции: Wire (разбор wire-значений), Collection (массивы, батчи)
```

- **Зависимости:** `Presentation → Application → Port ← Infrastructure`.
- `Application` не импортирует `Infrastructure`; внешний мир — только через `Port/`.
- `Application` может использовать `Shared/Utils` — кросс-слойную технику
  (`UidUtils`, `DateUtils`); хелперы, обслуживающие use case'ы, живут в
  `Application/Utils`.

✅ `Application/UseCase/{Entity}/Action/FooUseCase.php` — роль → сущность.
✅ `Application/UseCase/{Entity}/Query/FooQueryUseCase.php` — Query-имя с суффиксом `QueryUseCase`.

❌ `Application/{Entity}/UseCase/FooUseCase.php` — сущность на первом уровне ломает
навигацию «что за класс» и размывает границу роли.

---

## UseCase и Service

**Use case** — входная роль слоя: `Application/UseCase/{Entity}/Action` (запись)
и `Application/UseCase/{Entity}/Query` (чтение). Имя класса — `*UseCase`, у
Query — `*QueryUseCase`. `Application/Service/**` — **Service**,
переиспользуемый шаг; имена подпапок (`Lifecycle`, `Auth`, `Common`, любые
новые) роли не задают — это навигация по сущности или теме, список открыт.

| Роль | Когда | Вход | Выход |
|------|-------|------|--------|
| **Use case** — `Action` | создание, изменение, удаление, аутентификация | request Model + контекст | response Model \| void |
| **Use case** — `Query` | чтение: одна сущность, список, поиск, meta | Model/контекст | response Model, list, page |
| **Service** | шаг: side effects после persist, batch-обход, техническая операция | свой метод (`after*Persisted`, `recalculate*`) или `execute` для job | void \| факты для вызывающего |

Правила входа:

- Use case вызывается из `Presentation/Controller`, из другого `*UseCase` или
  из job (`Console`, `*MessageHandler`). Service — из use case или job для
  технического шага. Controller в Service не входит.
- Use case может вызывать use case — это межагрегатная оркестрация
  (`UserDeleteUseCase → TaskDeleteUseCase`). Service use case не вызывает:
  иначе кирпич обрастает сценарием.
- `Policy`, `Mapper`, `Cache` use case не вызывают.
- Транзакцию открывает use case; Service участвует в чужой транзакции и
  `TransactionManagerInterface` не использует. Batch use case, запускаемый job'ом,
  открывает по одной короткой транзакции на батч. Side effects
  (messenger, object storage) — durable-интенты в outbox **внутри** транзакции
  (`Port/Outbox/OutboxWriterInterface`); доставляет их только воркер-джоб
  `app:outbox:relay` (`OutboxRelayUseCase::relay()`, планировщик — раз в
  секунду) фазами: claim по lease с fencing-токеном `claim_token` → доставка
  вне транзакции через `OutboxDispatcherInterface::deliver()` → отметка
  результата по токену. Неудачные попытки
  повторяются с экспоненциальным backoff и jitter, исчерпавшие попытки получают
  терминальный `failed_at` и чистятся по retention. Use case и Service доставку
  не вызывают; внешний мир (storage/messenger) видит изменение после доставки
  воркером. Cache (`CacheInterface`) — best-effort после commit, в outbox не идёт.
- **Строковые локи БД — только в UseCase.** Порты `*LockInterface`
  (`UserLockInterface` и т.д.) инжектятся только в `UseCase`; `*RepositoryInterface`
  методов локов не содержит (порты разделены, адаптер реализует оба). `Service`
  не зависит от `*LockInterface` и получает уже залоченные модели/факты;
  механическая проверка — `ArchitectureTest::testOnlyUseCasesDependOnRowLocks`.
- `TransactionManagerInterface::run` — единственное место flush и commit:
  внешний вызов выполняет операцию, затем один `flush` и `commit`; вложенный
  вызов присоединяется к активной транзакции и не открывает новую. Репозитории
  и link-адаптеры только `persist`/`remove` и не флашат никогда — вне `run`
  запись не сохраняется. `isActive()` отличает вложенный вызов: `relay()` внутри
  активной транзакции — no-op.
- **Повторяемость `run()`**: внешний вызов может быть повторён целиком после
  отката при retryable-конфликте БД (дедлок, serialization failure, lock wait
  timeout; лимит и задержки — `app.db.retry_*`). Конфликт оптимистичной версии
  менеджер транзакций не повторяет: транзакция откатывается, порт бросает
  `TransactionConflictException`; повтор всего сценария — политика UseCase
  (`ConflictRetryUtils::run()` перезапускает PREPARE + транзакцию после
  отката, по умолчанию до 3 повторов; `AssetUpdateUseCase` после исчерпания
  маппит конфликт в `AssetUpdateConflictException`, `409`). Вложенные вызовы
  повторяются только в составе внешнего. Поэтому замыкание `run()` обязано быть
  повторяемым: только БД-мутации и outbox-интенты; никаких внешних эффектов
  (storage, messenger, cache, HTTP) и `PRESENT` — вне `run()`. Статическая
  подготовка запроса (разбор, VO, проверки по одним id, Policy, проверка
  привязываемых файлов, сборка persistence Model) остаётся в `PREPARE`; в
  `run()` остаются мутации и те чтения, от которых зависит повторяемый план
  (в `AssetUpdateUseCase` — `FileAssignmentService::apply()` вызывает
  `FileLinkInterface::replaceFiles()`, который сам пересчитывает состав ссылок
  и возвращает отвязанные file ids).
  Состояние, захваченное замыканием и изменяемое внутри, не должно переживать
  откат (не мутировать внешние переменные по ссылке; возвращать итог из
  `run()`). Исчерпание попыток пробрасывает исходное исключение (`500`/retry
  Messenger), контракт ошибок не меняется.
- Длинная транзакция на весь батч-обход запрещена: batch use case открывает
  отдельную короткую транзакцию на батч и делает jitter через `JitterUtils`.
- У метода Service один класс входов: если его зовут из use case, его не
  зовёт Console/MessageHandler, и наоборот — иначе Policy проверяется через
  раз.

Правила use case:

- `execute` — единственный вход use case. Обёрток `*Command` / `*Query` /
  `*Handler` нет: вход — request Model плюс контекст (`userId`, `currentUserId`,
  для account-scoped операций — `accountId`).
- Наружу из Action/Query — **только response Model \| void**. Persistence
  `*Model` — внутренний факт, вход репозитория, а не JSON ответа.
- Action: Policy → собрать/изменить Model → persist → Service → response Model.
  Форма write-UseCase — паттерн фаз ниже.
- Query не имеет side effects; чтение и маппинг — вся его работа.
- Service не вызывается контроллером напрямую: его зовёт use case или
  job для технического шага.
- Presentation не содержит use-case логики: разобрать вход → `execute`.
  Console разбирает CLI-аргументы и вызывает use case (`Action`/`Query`) или
  технический Service.
- Чтение/удаление без body не заводит request Model: контекст передаётся
  именованными аргументами.

```php
// ✅ Presentation только разбирает вход
$useCase->execute(FooRequestModel::fromArray($payload), id: $id, currentUserId: $actor);

// ✅ без body — контекст, а не пустая Model
$useCase->execute(id: $id, currentUserId: $actor);

// ❌ Controller решает задачу use case
if ($repo->exists($id)) { ... }
$repo->save($model);
```

**list ≠ query.** `list` — простой список без критериев; фильтры, сортировка и
пагинация — отдельный use case поиска. Расширять `list` фильтрами нельзя:
иначе появляются два места, где живёт выборка.

### Паттерн write-UseCase: PREPARE → LOCK → CHECK → MUTATE → PRESENT

Тело write-UseCase читается сверху вниз как плоский сценарий: шаги не прячут
в себе лок другого агрегата и не смешивают фазы. Эталон —
`AssetCreateUseCase`, `AssetUpdateUseCase`, `UserUpdateUseCase`.

1. **PREPARE** — до `transactionManager->run()`, без локов и без чтения
   залоченного состояния: разбор/проверки полей запроса (`PasswordPolicy`),
   value objects, `id`, время, дорогие вычисления (хеширование пароля), проверки
   по одним id (`UserAccessPolicy::isSelf`) и проверки прав/существования ресурсов, если
   они не входят в строгую гарантию (см. политику ниже). Всё, что не зависит от
   залоченного/версионируемого состояния, живёт здесь; state-dependent часть
   use case с оптимистичной версией — в повторяемом `run()` (см. «Повторяемость
   `run()`»).
2. **TRANSACTION** — ровно один `transactionManager->run()` на write-UseCase:
   - **LOCK** — только когда без лока ломается бизнес-результат: конкурентная
     запись может нарушить инвариант, потерять данные, дать неверный ответ или
     бизнес **явно** требует, чтобы гонка (в том числе отзыв прав) ни при каких
     условиях не пропустила операцию. По возможности локов избегаем: идемпотентные
     мутации, порядок которых не важен (например, soft delete пользователя и
     удаление его refresh-токенов), выполняются без пессимистичной блокировки.
     Гонка, в которой права отозвали после проверки или ссылка исчезла, по
     умолчанию допустима: проверки прав/существования делаются без локов в PREPARE.
     Внешних ключей в БД нет: целостность ссылок обеспечивают явные удаления в
     lifecycle/use case и фоновая сверка сирот (`app:orphans:cleanup`); редкая
     временная сирота при гонке допустима и чинится job'ом. Новых локов «ради
     ссылок» не добавляем. Локи «на всякий случай» не ставим. Если лок нужен — все блокировки
     одним блоком в начале, через `*LockInterface`-порты (не через репозитории),
     в порядке типов строк из `openspec/specs/transactions/spec.md`
     («Единый порядок типов строк»): `users → refresh_tokens →
     user_notification_preferences → file_uploads → accounts → account_users →
     tasks → task_users → task_groups → task_group_task → assets → asset_task →
     files → asset_file` (внутри типа явные локи — по возрастанию id, репозиторий
     сортирует сам). Корень сущности блокируется раньше её подсущностей: явным
     локом или первой мутацией существующей строки корня (raw `UPDATE`/`DELETE`);
     изменение/удаление существующих подсущностей до лока корня недопустимо.
     Owned-подсущности идут после своего корня, связь двух корней — после обоих
     (в блоке более позднего); `INSERT` новых строк порядок не нарушает.
     Фоновые чистки (`app:data:cleanup-deleted`, `app:orphans:cleanup`) вне
     порядка. Режим лока по назначению: строку меняем/
     удаляем — `lockForUpdateByIds` (`FOR UPDATE`); только ссылаемся (не дать
     удалить) — `lockForKeyShareByIds` (`FOR KEY SHARE`), который блокирует
     `DELETE`/смену PK и конфликтует с `FOR UPDATE` писателей. Привязка файлов
     к ассету/аватару локи не берёт: владение и активность добавляемых файлов
     проверяются без локов (`FileAssignmentService::prepare` → `listByIds` +
     `assertAttachable`), редкая гонка с удалением файла даёт временную сироту
     до `app:orphans:cleanup`. Когда лок взят, существование проверяется
     сразу после лока (`forResource` / `forPayload`), никаких проверок «до
     лока» как источника истины. Вместо пессимистичного лока корень агрегата
     может иметь оптимистичную версию (`#[ORM\Version]` на Entity): конфликт
     обнаруживается на `flush`, менеджер транзакций его не повторяет и отдаёт
     наружу как `TransactionConflictException` порта; UseCase может повторить
     попытку целиком через `ConflictRetryUtils` (свежий PREPARE + транзакция)
     и после исчерпания маппит конфликт в coded-исключение с ролью `StateConflict`
     (`409`, `AssetUpdateConflictException`). Версия не
     выносится в Application Model; любой писатель корня, включая raw
     soft-delete, обязан её инкрементировать. Эталон — `AssetUpdateUseCase`.
   - **CHECK** — Policy по фактам состояния (под локом, если он взят), до первой
     мутации; Policy не делает I/O, UseCase передаёт ей факты (например,
     `existsByEmail`, `isReferenced`).
   - **MUTATE** — только `persist`/`remove`, link-адаптеры, outbox-интенты;
     без I/O наружу, кеша и хеширования. `flush`/`commit` — в конце `run()`.
     Замыкание `run()` должно быть повторяемым (см. «Повторяемость `run()`»):
     транзакция может перезапуститься после отката при дедлоке/конфликте БД,
     поэтому не мутируй захваченные снаружи переменные и возвращай итог из `run()`.
3. **PRESENT** — после commit: `findView` + mapper, best-effort кеш.

Между шагами в `run()` — только локальные вычисления; новые локи после первой
мутации запрещены. Переиспользуемый шаг с локом не прячется в Service: UseCase
берёт залоченную модель через `*LockInterface`, проверяет её и передаёт в Service
как факт; Service работает только с залоченными фактами.

---

## Model

Один суффикс `Model` — три роли:

| Роль | Где | Кто потребитель |
|------|-----|-----------------|
| **persistence** | `Model/{Entity}/` | репозиторий, Lifecycle |
| **request** | `Model/{Entity}/Action/` | `UseCase::execute` |
| **response** | `Model/{Entity}/Read/` | Presentation, Infrastructure (facts) |

`Action/` и `Read/` — базовая раскладка, а не закрытый список папок. Внутри
`Model/{Entity}/` допустимы и другие подпапки для логической группировки
(`Search/`, `Meta/`, `Filter/`, любые новые): имя папки отвечает на вопрос
«о чём эти модели», а роль модели определяется тем, куда она течёт — на вход
записи, на выход чтения или как зеркало состояния. Ограничение одно: у класса
одна роль, и она читается из его назначения.

Правила:

- Роли не смешиваются. Request Model не отдаётся наружу; persistence Model не
  сериализуется в ответ; response Model не принимается на вход записи.
- Роли различаются именами: если request и response — разные модели (разный
  состав полей, разное назначение), разные и имена. Суффикс `ResponseModel` —
  один из равноправных вариантов (`UserLoginSuccessModel`), а не обязательный
  шаблон: `UserViewModel`, `TaskPageModel`, `TaskLightModel` — такие же имена
  роли. Общей Model «на все роли» не бывает.
- Persistence Model — зеркало состояния, а не форма запроса и не DTO.
- Закрытое множество в поле — **typed enum**, не `string`. Enum живёт в
  `Application/Enum/` — и доменный статус, и application-контракт (операторы
  фильтра, направления сортировки).
- Нетипизированный `array` в полях Model допустим только на wire-границе
  (см. «Границы типизации»).
- `uuid[]`-поля нормализуются в конструкторе модели (`ArrayUtils::uniquePreservingOrder`):
  дубликаты тихо отбрасываются, порядок первых вхождений сохраняется; ошибка
  `400` только за формат элемента. Application дубликаты не обрабатывает.
- Модели с файлами реализуют `Common\HasFilesInterface::getFileIds()` — модель
  сама собирает все свои file-поля (`avatarFileId`, `someFileId`, списки id).
  Старый набор файлов сущности даёт владелец набора: file-поля строки — модель
  (`HasFilesInterface::getFileIds()`), link-таблица — её link-порт
  (`FileLinkInterface::replaceFiles()`/`deleteByEntityIds()`, для `asset_file` это
  `AssetImageLinkInterface`; возвращают file ids отвязанных ссылок). UseCase не
  объединяет поля вручную: в PREPARE
  `FileAssignmentService::prepare(storedFileIds, requestedFileIds, userId)`
  считает `FileChangesModel` (`newFileIds`/`addedFileIds`/`removedFileIds`) и
  через `FileRepositoryInterface::listByIds` + `assertAttachable` с
  `AttachFilePolicy` проверяет только `addedFileIds` — владелец и активность
  файла (один файл MAY иметь несколько ссылок), без локов; уже привязанные файлы
  не перепроверяются (их мог загрузить другой пользователь). Для создания
  хранимое множество пустое, поэтому проверяются все переданные файлы.
  В MUTATE UseCase не вызывает мутирующие методы link-порта напрямую: он
  передаёт порт в `FileAssignmentService::apply($link, $entityId, $changes->newFileIds)`
  (или `applyDelete($link, $entityIds)` при удалении агрегата). Сервис вызывает
  `replaceFiles()`/`deleteByEntityIds()`, которые удаляют/добавляют/переставляют
  ссылки и возвращает отвязанные file ids, и сразу пишет на них
  `FileDetachedEvent` (`detach($fileIds)`; promote/status у файла отсутствуют).
  `detach($fileIds)` остаётся публичным для отвязанных id, известных вне
  link-порта: diff колонки-аватара (`prepare`), удаление агрегата с известным
  набором файлов, orphan-очистка. Сам `FileAssignmentService` локи не берёт.
  `FileDetachedEvent` несёт только `fileId`; `FileDeleteUnreferencedUseCase`
  мягко удаляет файл, физическая чистка и `storage.purge` — по retention.
- Поле с инвариантом в Model — **VO** (`EmailVo`, `PhoneVo`), без инварианта —
  скаляр. Union «VO|string» в сигнатуре запрещён: у входа один контракт.
- Model — wire-структура: данные и минимальные инварианты формы. Бизнес-правила —
  в Policy (факты передаёт use case), инварианты поля — в VO/persistence Model, а
  не в `fromArray`.
- Criteria-модели поиска (`*FilterCriterionModel`) описывают только собственные
  поля агрегата; поля связей в них не заводятся — связь задаёт отдельный query
  shape (см. «Port»).

```php
// ✅ разные роли — разные классы
final class FooModel { /* persistence */ }
final class FooRequestModel { /* Action: wire → typed */ }
final class FooViewModel { /* Read: typed → wire */ }

// ❌ одна Model на всё: request, persistence и ответ клиенту
final class FooModel { public array $payload; }
```

---

## ValueObject

- VO заводится под **инвариант** (формат, диапазон, нормализация), а не под
  каждое поле. Поле без инварианта остаётся скаляром в Model.
- Имя VO = ubiquitous language + суффикс `Vo`: `EmailVo`, `PhoneVo`, `MoneyVo`.
  Суффикс отделяет VO от прочих классов и снимает коллизии с внешними типами
  (`Symfony\Component\Mime\Email`). Имена вроде `*ValueObject` или `UserEmail`
  вводят второй словарь и запрещены.
- Короткое имя уникально в пределах `ValueObject/`. Общие — `Common/`,
  контекстные — `{Entity}/`.
- Инвариант проверяется в конструкторе VO; наружу VO не сериализуется — на
  границе отдаётся скаляр.
- Константа формы колонки живёт в VO, а не в Entity: `EmailVo::MAX_LENGTH` и
  `MoneyVo::PRECISION` / `SCALE` используются в `#[ORM\Column]`
  Infrastructure — иначе длина и разрядность расходятся между схемой и
  валидацией. Сумма — `MoneyVo`, а не скаляр со статической нормализацией в
  `Shared`.

```php
// ✅ инвариант в одном месте
$email = new EmailVo($raw);          // бросает на невалидном входе

// ❌ проверка формата продублирована в сервисах
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { ... }
```

---

## Port

- Контракт к внешнему миру — только `Application/Port/`, реализация — Infrastructure.
- Один `*RepositoryInterface` на агрегат: persist, lookup, search.
- Межагрегатные M2M-связи — отдельный порт (`AssetImageLinkInterface`,
  `AssetTaskLinkInterface`, `TaskGroupTaskLinkInterface`), а не `save` агрегата:
  `replace(ids)` задаёт полный набор связей, `attach`/`detach` — идемпотентные
  операции над одной связью. Link-порт, меняющий file-связи, реализует
  `FileLinkInterface`: `replaceFiles()`/`deleteByEntityIds()` возвращают отвязанные
  file ids как факт для `FileDetachedEvent`, а UseCase вызывает их только через
  `FileAssignmentService::apply()`/`applyDelete()` (прямой вызов мутатора —
  нарушение, проверяется `ArchitectureTest`). Остальные связи в UseCase — явный
  шаг `link->replace`.
- Lookup по id — `findById(): ?Model`; read-модели — `findView()` / `findDetail()`
  тоже nullable: «не найдено» — это `null`, а смысл отказа (404 для ресурса
  маршрута, 400 для ссылки из тела, 500 для инварианта после записи) выбирает
  use case, не порт.
- Наружу из порта — Application Model или скаляр. Doctrine Entity и ORM-объекты
  границу не пересекают.
- Возврат — по роли метода:

| Возврат | Когда |
|---------|-------|
| persistence `*Model` | write / load для изменения |
| response / facts Model | чтение, результат которого не равен строке таблицы |
| скаляр / void | факт (`exists`), мутация связи (`attach`) |

- Search с criteria / pagination / sort принимает Application Model в
  сигнатуре. Сборка критериев из `array` — забота Infrastructure, не Service.
- **Поиск: критерии — только root-поля.** `*FilterFieldEnum` / `*SortFieldEnum`
  перечисляют только собственные поля агрегата (поле = колонка корневой таблицы);
  связь не является полем фильтра. Выборка по связи — отдельный Query use case +
  метод `*RepositoryInterface` (scope в сигнатуре, внутри явный `EXISTS`
  semi-join), не расширение generic criteria. Комбинированный поиск по связи и
  root-полям — отдельная read-модель (проекция/ES), не join в criteria applier.
- Не заводить новый тип «под одну колонку», если хватает скаляра или уже
  существующей Model.
- `Port/Outbox/OutboxWriterInterface` — запись интентов продюсерами
  (`addMessage(OutboxTypeEnum $type, object $payload)` / `addMessages(list<OutboxMessageModel>)`),
  без worker-методов; `OutboxTypeEnum` и `OutboxMessageModel` живут в Application
  (`Enum/Outbox`, `Model/Outbox`). Реализация writer-порта —
  `DoctrineOutboxRepository` (raw-INSERT строк `type`/`payload`): маппинг `type` +
  объект payload → JSON-строка — через `Infrastructure/Outbox/OutboxPayloadMapper`
  (`encode`), весь батч кодируется до записи.
  `Port/Outbox/OutboxRelayRepositoryInterface` — worker-методы (`claimBatch` с
  токеном владения, `markUnsupportedDead`, `markExhaustedDead`,
  `markProcessed`/`markFailed`/`markDead`, `deleteFinishedBefore`), его видит
  только relay.
  `Port/Outbox/OutboxDispatcherInterface::deliver()` отдаёт интент по `type` в
  `Infrastructure/Outbox` (`OutboxDispatcher` + handlers `DispatchMessageOutboxHandler`,
  `StoragePurgeOutboxHandler`), поэтому `MessageBusInterface::dispatch($message, $idempotencyKey)`
  вызывает только `DispatchMessageOutboxHandler` (id интента — ключ
  идемпотентности сообщения). Application не знает о Symfony Messenger и
  конкретных каналах доставки; `OutboxIntentModel::$type` — typed `OutboxTypeEnum`
  (закрытое множество контракта), payload — opaque JSON.
  Адаптеры — в Infrastructure.

```php
// ✅ порт говорит на языке Application
public function search(FooSearchModel $query): FooPageModel;
public function existsByCode(string $code): bool;

// ❌ из порта утекает ORM
public function findBy(array $criteria): array;   // и внутри Entity
```

---

## Оркестрация

Каждая роль — одна ответственность. Смешение ролей и есть источник
«сервисов на 800 строк».

| Роль | Ответственность | Не делает |
|------|-----------------|-----------|
| `*Mapper` (App) | persistence Model → response Model; собирает URL | не ходит в БД |
| `*Policy` | предусловия use case: auth, uniqueness, exists, контракт | не читает данные, не персистит, не возвращает response Model, не бросает исключения |
| `*Cache` | ключ, TTL и инвалидация кеша | не ходит в БД, не вызывает use case |
| `*MessageHandler` (Infra) | реакция на Event | не use case |

**Имя Mapper** — по тому, что маппится (`UserViewModelMapper`, `FileItemModelMapper`,
`TaskLightModelMapper`), а не по роли. Обязательного инфикса `Model` нет:
`EmailMapper`, `SearchCriteriaMapper` — нормальные имена. Слой задаёт папка, а
не суффикс: `Application/Mapper/` против Infrastructure `Mapper/`.

**Policy.** Именование: per use case — `{Operation}{Entity}Policy`,
общее правило доступа — `{Entity}AccessPolicy`. Политика — **чистый предикат**
над переданными фактами: возвращает решение (`bool`, `?string` с текстом
нарушения, значение или `null`) и никогда не бросает исключения, не знает про
`FailureRoleEnum`, `ErrorCodeEnum` и `Exception/*` — `assert*`-методов в
политиках нет. Отказ с ролью и кодом оформляет вызывающий: use case (или
переиспользуемый Service), который знает контекст запроса и источник id.

Политика не запрашивает данные: ни Repository, ни link-порт, ни cache, ни
filesystem, ни HTTP. Всё, что нужно для проверки, загружает use case и передаёт
фактом (модель, список, `bool`); в конструкторе допустим только конфиг
(`UploadFilePolicy`). Поэтому политику можно звать и внутри транзакции, и в
чистой проверке — суффикса `Io` в политиках нет.

```php
// ✅ данные загружены вызывающим, Policy — предикат; отказ бросает use case
if (!$this->assetAccessPolicy->canAccess($asset->ownerId, $userId)) {
    throw UnauthorizedAssetAccessException::create();
}
if (($error = $this->passwordPolicy->validate($model->password)) !== null) {
    throw new ValidationException($error);
}

// ❌ Policy сама читает данные
$policy->assertCodeAvailable($code);   // внутри репозиторий

// ❌ Policy выбирает роль и бросает исключение
$policy->assertEmailAvailable($email, $exists);
```

**Event / Exception.**

- Event пишут Lifecycle или use case в outbox (`OutboxWriterInterface`:
  `OutboxTypeEnum` + объект payload) внутри транзакции; доставляет воркер
  `app:outbox:relay`. События-эффекты (`Application/Event/**`, включая
  `StoragePurgeEvent`) несут `fromArray`/`toArray` своего wire-контракта.
  Обработчик очереди — Infrastructure `*MessageHandler`, не UseCase.
- Wire-контракты событий: `TaskCreatedEvent`,
  `TaskGroupRecalculationByTaskRequestedEvent`,
  `TaskGroupRecalculationByGroupIdsRequestedEvent`, `UserUpdatedEvent` несут
  `accountId` (uuid); `UserRegisteredEvent` — `accountId` nullable (uuid|null);
  `FileDetachedEvent` — только `fileId`; `StoragePurgeEvent` — только `storageKey`.
  Батч-события пересчёта групп группируются по `accountId`.
- Нормализация payload — в конструкторе Event: одинаковый набор значений даёт
  одинаковое сообщение (`ArrayUtils::uniqueSorted`).
- Исключение use case — `Exception/{Entity}/`, наследник `CodedException`
  (`DomainException` + `codeId` из `ErrorCodeEnum` + `FailureRoleEnum`). Наружу это
  контракт: он описан в спеках.
- **Роль отказа — часть контракта use case.** `FailureRoleEnum` называет
  характер отказа: `MalformedPayload` — запрос не разбирается (`400`),
  `UnprocessablePayload` — запрос разобран, но нарушает правило (`422`),
  `TargetResourceMissing` — ресурс, на который направлен запрос (id из маршрута
  или параметр `execute`, `404`), а не ссылка из тела: та — `UnprocessablePayload`
  (`422`), `InternalError` — нарушение инварианта после записи (`500`). Фабрики
  `forResource()` / `forPayload()` выбирает тот, кто знает значение: use case
  (параметр `execute` vs поле request-Model), а не репозиторий и не Policy.
  Исключение создаёт только use case или Service; Policy возвращает решение.
  Границу `403`/`422` задаёт место ссылки: `AccessDenied` (`403`) — только
  запрошенный ресурс (id маршрута или параметр `execute`) существует, но
  недоступен; отсутствующая или недоступная вложенная ссылка из тела (`taskIds`,
  `imageFileIds`, `avatarFileId`) — `UnprocessablePayload` (`422`) с доменным
  `codeId` через `forPayload()`. Проверка существования входного id — там же,
  одной строкой:
  `$repo->findById($id) ?? throw XNotFoundException::forPayload($id)`.
  HTTP-статус в Application не живёт: роль переводит в статус
  `Presentation/Http/ApiExceptionSubscriber`.
- Значение, которого нет **после записи** (reload после `save`/`attach`), — не
  клиентская ошибка: use case бросает coded-исключение с ролью `InternalError`,
  subscriber отдаёт `500` (текст в prod маскируется). Поэтому
  read-методы портов (`findView`, `findDetail`) возвращают `?Model`, а не бросают
  `*NotFoundException`: смысл отказа выбирает вызывающий.
- Значение из запроса, не прошедшее контракт поля (формат, диапазон, длина,
  cross-field), — `ValidationException` (`422`). Разбор wire (тип, обязательность,
  whitelist, UUID-формат из тела) остаётся `InvalidArgumentException` и
  нормализуется в `MalformedRequestException` (`400`) на HTTP-границе
  (`BaseController::parse`).

---

## Аккаунты и accountless-режим

- **Account** (`UseCase/Account`, `Model/Account`, `Port/Account/AccountRepositoryInterface`,
  `Service/Account/Lifecycle/AccountLifecycleService`) — аккаунт и участия
  (`owner|admin|member`); роли проверяет `AccountAccessPolicy` (owner управляет,
  owner/admin управляют участниками; owner удалить нельзя). Создание/list
  доступны accountless-пользователю, управление требует выбранного аккаунта.
- **Account-scoped контекст** передаётся явно `string $accountId` в UseCase и
  порты (`Task`, `TaskGroup`, `Asset`, `File` кроме публичных подписанных
  download/PUT и общесистемного `FileDeleteUnreferencedUseCase`, `FileUpload`,
  `Notification`, `User` query/update/delete). Lookup/мутации/локи — по
  `(id, accountId)`: чужой или soft-deleted ресурс — `*NotFoundException::forResource`
  (`404`); ссылка из тела на ресурс другого аккаунта — `forPayload` (`422`).
  `UserList/Search/Query` возвращают только участников текущего аккаунта.
- **JWT и accountless**: токен содержит nullable `accountId`; с аккаунтом —
  `ROLE_ACCOUNT`, без — только `ROLE_USER` (доступны публичный auth,
  `GET/POST /api/accounts`, `POST /api/auth/switch-account`, подписанные
  download/PUT upload). `DoctrineUserProvider` на каждом запросе проверяет
  активность аккаунта, участие и `lastAccountId === accountId`; нарушение — `401`.
  `UserLoginUseCase` выбирает явный `accountId` → валидный `lastAccountId` →
  `null`; `UserRefreshUseCase` в одной транзакции проверяет контекст и отзывает
  семейство при ошибке; `UserSwitchAccountUseCase` меняет `lastAccountId` и
  выдаёт новую пару.
- **Файлы**: `files` хранит `owner_id` и метаданные S3-объекта без `accountId`
  и `status`; привязки живут в отдельных таблицах/колонках (`asset_file`,
  `users.avatar_file_id`). Привязка проверяет только владельца активного файла;
  один файл MAY быть привязан к нескольким сущностям (аватар и ассеты). Account
  определяется сущностью-целью. `UserUpdateUseCase` передаёт в PREPARE
  `FileAssignmentService::prepare($user->getFileIds(), $model->getFileIds(), $userId)`:
  проверяются только добавляемые файлы (при смене аватара; совпадающий с текущим
  аватар не перепроверяется), без локов; строку файла не меняет; гонка с
  удалением файла даёт временную сироту до `app:orphans:cleanup`.
- **Удаление и retention**: `AccountLifecycleService::softDeleteAndDetachAccess`
  в порядке блокировок строк чистит `users.last_account_id` → `refresh_tokens` →
  `user_notification_preferences` → не-`Completed` upload-сессии
  (+ `storage.purge`) → мягко удаляет аккаунт (raw immediate `UPDATE accounts`)
  → участия `account_users`, не трогая бизнес-данные и файлы-аватары.
  `UserDeleteUseCase` одной транзакцией сначала лочит `users` (`FOR UPDATE`) и
  только потом читает owned-аккаунты, затем стадиями по типам (`users →
  refresh_tokens → user_notification_preferences → file_uploads → accounts →
  account_users → task_users`, см. `transactions` spec) мягко удаляет профиль,
  чистит его технические строки и owned-аккаунты; данные в общих аккаунтах
  сохраняются. `AccountCreateUseCase` и `AccountMemberAddUseCase` проверяют
  активного пользователя в PREPARE без локов: гонка с удалением профиля (креды
  отозваны в момент транзакции) допустима, новых локов ради ссылок не берём.
  `UseCase/Retention/Action/DeletedCleanupUseCase` (`app:data:cleanup-deleted`)
  батчами физически чистит soft-deleted (`accounts`, `files`, `tasks`,
  `task_groups`, `assets`, `users`) по `app.retention.deleted_days` и пишет
  `storage.purge`. `OrphanCleanupUseCase` чистит только технические сироты
  (`task_users`, upload-сессии, prefs, `account_users`), не считая бизнес-сущности
  с `ownerId` удалённого пользователя сиротами.

---

## Delete orchestration

Удаление агрегата — **явный сценарий в UseCase**, а не побочный эффект ORM.

Порядок:

1. Policy — доступ и предусловия.
2. Удалить / отвязать / переназначить дочерние агрегаты и owned-коллекции.
3. Side effects вне БД (object storage, события) — интенты outbox внутри транзакции, доставка воркером `app:outbox:relay`; cache — best-effort после commit.

Правила:

- Внешних ключей и каскадов БД (`ON DELETE CASCADE/SET NULL`) нет; ORM
  `cascade remove` / `orphanRemoval` запрещены (допустим только `cascade persist`
  для вставки owned-детей). Application удаляет/обнуляет ссылки и owned-строки
  **явно** в той же транзакции, что и изменение агрегата; повторное удаление
  идемпотентно по состоянию.
- Связи, удаление которых меняет вычисляемое состояние другого агрегата
  (статус группы, прогресс ассета), Application отвязывает **явно, до `delete()`**
  и пишет пересчёт в outbox — иначе связь пропадёт молча.
- Если ссылка создана в гонке с удалением родителя, допускается временная сирота
  до ближайшего запуска `app:orphans:cleanup` (`UseCase/Integrity/Action/OrphanCleanupUseCase`):
  job только находит отсутствующих владельцев (`OrphanCleanupRepositoryInterface`)
  и вызывает доменные use case'ы; очистка link-строк, nullable-ссылок и
  outbox-эффекты принадлежат use case'ам сущностей (`AssetCleanupOrphansUseCase`,
  `TaskCleanupOrphansUseCase`, `TaskGroupCleanupOrphansUseCase`,
  `UserCleanupOrphansUseCase`). Новых локов ради этого не добавляем.
- **Soft delete**: `accounts`, `users`, `tasks`, `task_groups`, `assets`,
  `files` помечаются `deleted_at` (`SoftDeletableInterface`; чтения скрывают
  удалённые). HTTP/доменные удаления и `UserDeleteUseCase`/`AccountLifecycleService`
  сразу снимают технические строки (участия, prefs, refresh-токены, join-таблицы,
  upload-сессии + `storage.purge`, `task_users`), но не удаляют бизнес-данные
  физически. Физическая чистка — `app:data:cleanup-deleted`
  (`UseCase/Retention/Action/DeletedCleanupUseCase`, `RetentionRepositoryInterface`)
  по `app.retention.deleted_days`; удаление аккаунта сохраняет файлы-аватары,
  на которые ссылаются пользователи.
- Ссылки на файлы: `FileDetachedEvent` (только `fileId`) ставит
  `FileAssignmentService::apply`/`applyDelete`/`detach`; `FileDeleteUnreferencedUseCase` после доставки
  outbox лочит файл по id и мягко удаляет строку при отсутствии ссылок;
  `storage.purge` и физическое удаление — по retention. Файл-аватар — обычная
  ссылка `users.avatar_file_id`; удаление аккаунта его не затрагивает, пока на
  файл есть ссылка.
- Несколько записей в одном use case — в `TransactionManagerInterface::run`.
  Object storage и messenger — интенты outbox внутри той же транзакции; cache —
  после commit. Замыкание `run()` должно быть повторяемым: при retryable-ошибке
  БД весь юнит работы выполняется заново после отката.
- Нарушение unique/not-null — сигнал, что use case неполный, а не повод включить
  скрытый ORM-каскад.

```php
// ✅ БД в транзакции, storage-интенты в outbox — доставка воркером
$this->transactionManager->run(
    function () use ($id): void {
        $this->lifecycle->delete($id);
    },
);

// ❌ удаление ребёнка другого агрегата делегировано БД/ORM
#[ORM\ManyToOne(targetEntity: Bar::class, onDelete: 'CASCADE')]
```

---

## Масштаб и batch-переборы

Прод рассчитан на большие коллекции (порядка 10⁶ строк на агрегат). Метода
«прочитать всё» нет.

| Контекст | Правило |
|----------|---------|
| **HTTP-эндпоинт** | полный перебор запрещён: пагинация (`search` + page Model) или работа по известным id (`listByIds`) |
| **Фоновая задача** (Console / worker / scheduler) | перебор разрешён, но только keyset-обходом и стримингом |

- **Keyset, не OFFSET.** `OFFSET` заставляет БД перечитывать и выбрасывать
  пропущенные строки — суммарно ≈ N²/2 на полном обходе. Курсор по монотонному
  ключу (`id`, растущий со временем) держит обход линейным.
- **Streaming, не накопление.** Батч обрабатывается сразу; память —
  O(размер батча), не O(число строк).
- **Сортировка — в SQL.** Не сортировать собранный массив.
- **Jitter между батчами.** После каждого батча в цикле — `JitterUtils::pause($batchJitterMs)`
  (случайная пауза `0..app.batch_jitter_ms`, величина из конфига, не литерал), чтобы
  параллельные воркеры не шли синфазно; пустой батч завершает цикл без паузы.
- **Исключение по контракту** (эндпоинт обязан вернуть все строки) —
  осознанная плата, фиксируется в спеке этого эндпоинта и не тиражируется на
  другие.
- Batch-оркестрация — в use case (`UseCase/{Entity}/Action|Query`); Console только парсит CLI.

```php
// ✅ обход всех строк: keyset + потоковая обработка
BatchUtils::stream(
    fetch: fn (?string $cursor): array => $repo->listBatch($cursor, $size),
    cursorOf: fn (array $batch): string => end($batch)->getId(),
    handle: function (array $batch): void { /* обработать и забыть */ },
    startCursor: BatchUtils::FIRST_CURSOR,
);

// ✅ работа по известным id — батчами
BatchUtils::each($ids, fn (array $chunk) => $service->recalculate($repo->listByIds($chunk)));
```

---

## Utils

Чистые функции слоя: `final`, `public static`, без состояния и без I/O —
сигнатура принимает данные и возвращает данные. Первый уровень внутри `Utils/` —
назначение:

| Папка | Что | Примеры |
|-------|-----|---------|
| `Wire/` | разбор и whitelist wire-значений (`array` → скаляр/enum), форма `filter` / `sort` | `InputAssertUtils`, `StringAssertUtils`, `FilterFieldUtils` |
| `Collection/` | структуры данных: доменные срезы коллекций, батчи и keyset, значения enum | `CollectionUtils`, `BatchUtils`, `EnumUtils` |
| `Retry/` | повтор повторяемой операции при конфликте оптимистичной версии | `ConflictRetryUtils` |

`Utils` — не пятая роль входа и не место для логики:

- Чистые операции над массивами (`valuesMap`, `keyBy`, `uniquePreservingOrder`,
  `uniqueSorted`) живут в `Shared/Utils/ArrayUtils`; слойный
  `Application\Utils\Collection\CollectionUtils` — только доменные срезы (`ids`,
  `keyById`).
- Дедупликация списков id — именованный хелпер `ArrayUtils::uniquePreservingOrder`
  / `uniqueSorted` (`Shared/Utils`), не сырой `array_values(array_unique(...))`.
  Место дедупа — там, где список получает смысл множества: wire `uuid[]` —
  конструктор request Model; операция/событие — Service/UseCase/конструктор Event;
  параметры SQL и локи — Infrastructure; fingerprint — `CacheKeyUtils`.
- Инвариант **поля** — VO, а не функция проверки: ✅ `new EmailVo($raw)`,
  ❌ `EmailAssertUtils::assertValid($raw)`.
- Предусловие над фактами — `Policy` (предикат без исключений, данные приносит вызывающий); шаг с
  репозиторием, шиной или файлами — `Service`. В `Utils` их быть не может: нет
  зависимостей.
- Вызывается одним классом — приватный метод в этом классе, ❌ `Utils`.
- Знает имена полей конкретного домена — в request Model домена; `Wire/`
  получает whitelist аргументом
  (`FilterFieldUtils::isAllowed($name, UserFilterFieldEnum::class)`), чтобы не
  перечислять ресурсы: иначе общий хелпер становится точкой сборки всех
  фильтров, а whitelist заводится во втором месте рядом с `Application/Enum`.
- presentation-вход (`BaseController::requestPayload`, разбор CLI-аргументов)
  зовёт `Wire/` — направление `Presentation → Application` этим не расширяется:
  это тот же слой, что и request Model.

Тексты `InvalidArgumentException`/`ValidationException` из `Wire/` доезжают до
клиента (`400`/`422`): менять их можно только вместе со спекой эндпоинта и
интеграционным тестом.

---

## Границы типизации

`array` и `mixed` — **только на wire-границе**: HTTP body, JSON decode, serde.

- Внутри Application, Policy, Lifecycle и тестов — Model, VO, enum.
- `array $payload` / `array $overrides` в сигнатурах Service и Policy —
  запрещены: они теряют контракт и протаскивают «магические» ключи.
- `fromArray` — только на границе (wire → typed). Внутри — `new *Model(...)`.
- `toArray` — для wire и сериализации, не для передачи данных между классами.

```php
// ✅ wire → typed один раз, дальше — типы
$service->execute(FooRequestModel::fromArray($request->getPayload()));

// ❌ нетипизированное передаётся вглубь слоя
$service->execute($request->getPayload());
```

---

## Чеклист

1. Use case — `Application/UseCase/{Entity}/Action|Query/*UseCase` (`*QueryUseCase` для Query); вход — `execute`, выход — response Model \| void
2. Граница входа: Controller → `*UseCase`, job (Console/MessageHandler) → `*UseCase` или `Service`; Service не зовёт use case
3. Транзакцию открывает use case; Service участвует, но не открывает; batch use case — по одной транзакции на батч; `flush` — один раз в конце `run`; outbox-интенты пишутся внутри `run` через `OutboxWriterInterface`, доставляет воркер `app:outbox:relay`; строковые локи — только через `*LockInterface` в UseCase, не в Service
4. `array`/`mixed` — только wire-граница; внутри — Model/VO/enum
5. Роли Model разделены; persistence Model не уходит клиенту
6. Закрытое множество — typed enum; VO — только под инвариант
7. Port — контракт; наружу Model или скаляр, Entity не выходит
8. Policy — предикат: не читает данные (Repository/Port/cache/filesystem/HTTP) и не бросает исключения; факты передаёт вызывающий, а отказ с ролью бросает use case (или Service); Policy не персистит
9. Delete — явные дети, ссылки и side effects; FK/каскадов БД и ORM `cascade remove`/`orphanRemoval` нет, временные сироты чинит `app:orphans:cleanup`, soft-deleted — `app:data:cleanup-deleted`; пользовательские read-модели не содержат данных аккаунтов
10. Account-scoped UseCase/порт получает `$accountId`; ответы и ошибки account-scope (404 для чужого ресурса, 422 для чужой ссылки из тела)
11. Перебор — пагинация/keyset; OFFSET и полный scan запрещены
12. Async: событие пишется в outbox (`Port\Outbox\OutboxWriterInterface`) внутри транзакции; доставляет только воркер-джоб `app:outbox:relay` (`OutboxRelayUseCase` → `OutboxDispatcherInterface::deliver`), обработчик эффекта — handler в `Infrastructure/Outbox`, обработчик очереди — Service или `*MessageHandler`
13. `CacheInterface` — только в `*Cache`; `*Cache` владеет ключом и TTL, загрузчик получает от вызывающего
14. `Application/Utils` — чистые функции (`Wire` / `Collection`): инвариант поля — VO, предусловие над фактами — Policy, шаг с репозиторием — Service

