# Proposal

**Задача**: «Разделить ошибки по слоям: маппинг request в Presentation обернуть во wrapper и возвращать `400`; ошибки валидации внутри Application (VO и другие проверки) отдавать `422`. Неверно, что любое `InvalidArgumentException` — это ошибка клиента.»

## Why

Сейчас `ApiExceptionSubscriber` переводит в `400` любое `InvalidArgumentException`: и ошибку разбора запроса, и проверку полей, и серверный сбой. Клиент не может отличить «запрос не разобрался» от «значение не прошло правило», а серверные сбои (нет Twig-шаблона, некорректный размер батча, порча данных в хранилище) маскируются под ошибку клиента. Нужны три различимые категории: запрос не разбирается, запрос разобран но нарушает правило, обработка упала.

## What Changes

- **`400` — запрос не разбирается.** `BaseController::parse` оборачивает вызовы `fromArray`/`requestPayload` и переводит `InvalidArgumentException` в `MalformedRequestException` (роль `MalformedPayload`). Касается JSON, типов полей, обязательности, enum, UUID-формата в теле, `page`/`perPage`/`sort`/`filter`, multipart.
- **`422` — запрос разобран, но нарушает правило.** `ValidationException` (роль `UnprocessablePayload`) бросают инварианты Application: `StringAssertUtils`, `NumberAssertUtils`, VO, Policy, инварианты моделей, `*NotFoundException::forPayload` (ссылка из тела на несуществующую сущность), а path-id, не разбираемый как UUID, классифицируется здесь же.
- **`500` — сбой сервера.** Fallback `InvalidArgumentException → 400` удаляется; прочие `InvalidArgumentException`/`LogicException` остаются серверными.
- `codeId` не меняется: `VALIDATION_ERROR` у `400` и `422`, доменные коды — свои. Wire-контракт меняется в статусах: семантическая валидация и ссылки из тела переходят с `400` на `422`.
- Обновляются дельты `errors`, `auth`, `users/update`, `tasks/create`, `tasks/status`, `assets/create`, `files/upload`, `notifications/preferences`, `task-groups/create`, архитектурные документы и тесты.

**Вне scope**: замена `codeId` именами классов; перенос VO в поля request-моделей; trusted-конструкторы persistence-моделей; статусы `403/404/409/401` и `codeId` доменов; пагинация/сортировка/фильтры остаются `400`.

## Capabilities

### New Capabilities

Нет.

### Modified Capabilities

- `errors`: fallback-маппинг и статус отказа — вводятся `400` (не разбирается) и `422` (нарушает правило); ссылка из тела — `422`.
- `auth`: политика пароля — `422`.
- `users/update`: валидация полей профиля, пустой пароль, несуществующий `avatarFileId` — `422`.
- `tasks/create`: несуществующий `parentId`, длинное имя, отрицательный `estimateTime` — `422`.
- `tasks/status`: self-transition, отсутствие `estimateTime`/`cancelReason`, несуществующий `userId` — `422`.
- `assets/create`: невалидные `name`/`price` и ссылки `taskIds`/`imageFileIds` — `422`.
- `files/upload`: пустой файл, размер, MIME — `422`.
- `notifications/preferences`: транзакционный тип — `422`.
- `task-groups/create`: несуществующий `taskId` из тела — `422`.

## Impact

- **Application**: `Exception/` (два типа, роли), `Utils/Wire` (`StringAssertUtils`, `NumberAssertUtils`), `ValueObject/*`, `Policy/*`, `Model/*`, `Service/Task/*`.
- **Presentation**: `Http/ApiExceptionSubscriber`, `Controller/BaseController`, `Controller/File/FileController`.
- **Infrastructure**: `Persistence/Doctrine/Mapper/{User,Asset}Mapper` (`VO::fromStorage`).
- **Тесты**: unit `Wire`/`VO`/`Model`/`Policy`, `ApiExceptionSubscriberTest` (три категории), ~15 интеграционных ассертов `400 → 422`.
- **Миграции БД**, **async**, **безопасность** — не затрагиваются; `500` по-прежнему маскируется в prod.
