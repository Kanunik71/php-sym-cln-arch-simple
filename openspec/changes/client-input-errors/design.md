# Design

## Context

`ApiExceptionSubscriber` переводит в `400` любое `InvalidArgumentException`. SPL-тип бросают и разбор wire (`InputAssertUtils`, `Model::fromArray`), и валидация полей (VO, Policy, persistence-модели), и серверные операции (`TwigNotificationTemplateRenderer`, `BatchUtils`, `DoctrineFilterApplier`, `*EntityFetcher`, `RefreshTokenModel`). Клиент не различает «не разобралось» и «нарушает правило», а серверный сбой получает статус ошибки клиента.

Разбор уже разложен по разным хелперам:

- `InputAssertUtils`, `SortFieldUtils`, `FilterFieldUtils`, `FilterCriteriaUtils`, `PaginationModel`/`SortModel`/`Filter/*Model` — только wire (`fromArray`, query, `requestPayload`), домен их не зовёт;
- `StringAssertUtils`, `NumberAssertUtils` — только домен (VO и persistence-модели), wire их не зовёт.

Опорные правила: `Application/AGENTS.md` → «Оркестрация → Event / Exception», «Границы типизации»; `Presentation/AGENTS.md` → «Ошибки → HTTP».

## Goals / Non-Goals

**Goals:**

- Три различимые категории: запрос не разбирается (`400`), запрос разобран но нарушает правило (`422`), сбой сервера (`500`).
- Presentation владеет границей разбора запроса; Application не знает, что такое `400`.
- Убрать из `ApiExceptionSubscriber` перехват SPL-типа `InvalidArgumentException`.

**Non-Goals:**

- Замена `codeId`/`ErrorCodeEnum` именами классов.
- Перенос VO в поля request-моделей; trusted-конструкторы persistence-моделей.
- Изменение доменных статусов `403/404/409/401`; пагинация/сортировка/фильтры остаются `400`.

## Decisions

### 1. Роли вместо «происхождения идентификатора»

`FailureRoleEnum` описывает **характер отказа**:

| Роль | Статус |
|---|---|
| `MalformedPayload` (новая) | `400` |
| `UnprocessablePayload` (переименование `PayloadInvalid`) | `422` |
| `TargetResourceMissing` (переименование `ResourceMissing`) | `404` |
| `AccessDenied` | `403` |
| `StateConflict` | `409` |
| `Unauthenticated` | `401` |
| `InternalError` | `500` |

`PayloadInvalid` переименовывается в `UnprocessablePayload`: прежнее имя означало «ссылка из тела», теперь это «значение разобрано, но нарушает правило». `ResourceMissing` переименовывается в `TargetResourceMissing`: роль называет целевой ресурс запроса, а не любой упомянутый. Фабрики `forResource()`/`forPayload()` сохраняют имена; `forPayload` даёт `422`. Docblock `FailureRoleEnum` и таблица в `Presentation/AGENTS.md` переписываются.

### 2. Два исключения

```php
final class MalformedRequestException extends CodedException   // роль MalformedPayload, codeId ValidationError
final class ValidationException extends CodedException          // роль UnprocessablePayload, codeId ValidationError
```

Оба с публичным конструктором (роль зафиксирована классом), текст ошибки — прежний, поэтому сообщения на проводе не меняются. Живут в `Application/Exception/` рядом с `CodedException`.

### 3. Граница разбора: `BaseController::parse`

`try/catch` живёт прямо в `BaseController::parse(callable $factory)`: он ловит `InvalidArgumentException` от `fromArray`/`requestPayload` и бросает `MalformedRequestException`. Отдельного класса `Presentation/Http/RequestParser` нет.

- Правило «нет `catch` в контроллерах» и тест `ArchitectureTest::testControllersDoNotTranslateExceptions` удалены: контроллер не должен строить конверт ошибки и выбирать статус, но нормализация типа исключения допустима. Инвариант записан словами в `Presentation/AGENTS.md`.
- Оборачивается **только** вызов `fromArray`/`requestPayload`: `$this->parse(fn () => AssetCreateModel::fromArray($this->requestPayload($request)))`. `toArray` и `execute` не оборачиваются.
- `fromArray` продолжает бросать `InvalidArgumentException`: других вызывающих в `api/src` нет (вложенные `fromArray` идут через `InputAssertUtils`), тесты используют типизированные фикстуры.

### 4. Классификация точек броска

| Что | Тип | Почему |
|---|---|---|
| `Utils/Wire/{Input,SortField,FilterField,FilterCriteria}*Utils`, `PaginationModel`, `SortModel`, `Filter/*Model`, `BaseController::requestPayload` | остаётся `InvalidArgumentException` | покрываются `BaseController::parse` → `400` |
| `Utils/Wire/StringAssertUtils`, `Utils/Wire/NumberAssertUtils` | `ValidationException` | инвариант поля (VO/persistence-модель) |
| `ValueObject/Common/{Email,Phone,Money}Vo` | `ValidationException` в конструкторе | формат/диапазон значения |
| `Policy/{User/PasswordPolicy,File/UploadFilePolicy,Task/ChangeTaskStatusPolicy,Notification/UpdateNotificationPreferencesPolicy}` | `ValidationException` | проверка полей request-Model |
| `Model/{Task/TaskModel,Task/TaskUserModel,Notification/NotificationPreferenceModel,File/FileModel}` | `ValidationException` | инварианты, достижимые из payload |
| `Service/Task/Action/TaskChangeStatusService`, `Service/Task/Lifecycle/TaskUserListService` | `ValidationException` | значение из тела |
| `*NotFoundException::forPayload` и прочие coded-исключения | без изменения класса | роль `UnprocessablePayload` → `422` |
| `Infrastructure/**`, `BatchUtils`, `RefreshTokenModel`, `ErrorResponseModel::fromArray` | остаётся `InvalidArgumentException`/`LogicException` | серверная ошибка → `500` |

### 5. Невалидный UUID

Два уровня:

- UUID в теле (`avatarFileId`, `taskIds`) проверяется в `fromArray` (`InputAssertUtils::requiredUuid`, форма + `Uuid::isValid`): ошибка разбора → `400`.
- UUID в path не проходит через `fromArray`: 36-символьная строка, прошедшая route-требование, но не разбираемая как UUID, падает в `Uuid::fromString` уже внутри use case. По контракту это бизнес-валидация (`422`), а не разбор: подписчик сохраняет **точечную** проверку `Symfony\Component\Uid\Exception\InvalidArgumentException` → `422` с текстом `Invalid UUID.`; всё остальное — `500`.

### 6. VO: доверенный вход

`EmailVo`, `PhoneVo`, `MoneyVo` получают `fromStorage()`: вызывает конструктор, ловит `ValidationException` и бросает `LogicException` (порча данных → `500`). Пользователи — `Persistence/Doctrine/Mapper/{User,Asset}Mapper`. `MoneyVo::fromString` переименовывается в `fromStorage`.

### 7. Документация

- `Application/AGENTS.md`: «Границы типизации», «Оркестрация → Event / Exception» — правило «клиентское значение → `ValidationException` (422); разбор запроса → `MalformedRequestException` (400); серверный сбой → `LogicException`/SPL (500)».
- `Presentation/AGENTS.md`: таблица «Ошибки → HTTP» — `400`/`422` строки, `BaseController::parse`, точечная проверка UUID; «прочее `InvalidArgumentException` → `500`».
- `openspec/specs/errors/spec.md` и `## Notes` доменов: статусы `400 → 422` для семантики и ссылок из тела; `Notes` обновляются по месту после реализации.

## Risks / Trade-offs

- **Ломающее изменение статусов.** Клиенты, ожидавшие `400` на семантику, получат `422`. Осознанно: это и есть ценность разделения.
- **Инварианты persistence-моделей проверяются и для данных из БД.** Невалидная строка в хранилище даст `422` (для VO снимается `fromStorage`, для моделей — нет). Принято: запись валидируется на входе; trusted-конструкторы всех моделей — отдельный change.
- **`BaseController::parse` ловит всё внутри лямбды.** Оборачивается только `fromArray`/`requestPayload`; имя и docblock — единственная защита от оборачивания `execute`.
- **Точечная проверка UUID в подписчике** — единственная оставшаяся зависимость Presentation от SPL/вендорного типа; она узкая и задокументирована.
- **Юнит-тесты `Wire`/`Model`/`VO`/`Policy`** меняют ожидаемый класс исключения (`InvalidArgumentException` → `ValidationException`), интеграционные — статус (`400 → 422`).
