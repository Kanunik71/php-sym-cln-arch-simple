# Tasks

## 1. Application: роли и два типа исключений

- [x] 1.1 `Application/Exception/FailureRoleEnum.php`: переименовать `PayloadInvalid` → `UnprocessablePayload` (статус `422`), добавить `MalformedPayload` (статус `400`); переписать docblock на «характер отказа». Обновить все использования роли (`*NotFoundException::forPayload`, `TaskNotFoundException`, `UserNotFoundException`, `FileNotFoundException`, `AssetNotFoundException`, `TaskGroupNotFoundException`). Следовать `Application/AGENTS.md` → «Оркестрация → Event / Exception». Проверка: `composer phpstan`.
- [x] 1.2 Завести `Application/Exception/MalformedRequestException.php` и `Application/Exception/ValidationException.php` (`extends CodedException`, публичный конструктор, роли `MalformedPayload`/`UnprocessablePayload`, `codeId = ValidationError`). Тексты прежние. Проверка: `composer phpstan`.
- [x] 1.3 `Application/Utils/Wire/StringAssertUtils.php`, `NumberAssertUtils.php` → бросать `ValidationException`. Проверка: `tests/Application/Utils/Wire/StringAssertUtilsTest`, `NumberAssertUtilsTest` ожидают `ValidationException`.
- [x] 1.4 VO `ValueObject/Common/{Email,Phone,Money}Vo`: конструктор → `ValidationException`; добавить `fromStorage()` (ловит `ValidationException`, бросает `LogicException`); `MoneyVo::fromString` → `fromStorage`. Следовать `Application/AGENTS.md` → «ValueObject». Проверка: `tests/Application/ValueObject/Common/*`.
- [x] 1.5 Policy → `ValidationException`: `Policy/User/PasswordPolicy`, `Policy/File/UploadFilePolicy`, `Policy/Task/ChangeTaskStatusPolicy`, `Policy/Notification/UpdateNotificationPreferencesPolicy`. Проверка: `tests/Application/Policy/User/PasswordPolicyTest`, `tests/Application/Service/Notification/Action/NotificationUpdateServiceTest`.
- [x] 1.6 Инварианты из payload → `ValidationException`: `Model/Task/TaskModel` (self-parent), `Model/Task/TaskUserModel` (переход статуса), `Model/Notification/NotificationPreferenceModel`, `Model/File/FileModel` (размер), `Service/Task/Action/TaskChangeStatusService`, `Service/Task/Lifecycle/TaskUserListService`.
- [x] 1.7 Обновить `Application/AGENTS.md` («Границы типизации», «Оркестрация → Event / Exception»): клиентское значение → `ValidationException` (`422`), разбор запроса → `MalformedRequestException` (`400`), серверный сбой → `LogicException`/SPL (`500`).

## 2. Infrastructure: доверенный вход VO

- [x] 2.1 `Persistence/Doctrine/Mapper/UserMapper` — `EmailVo::fromStorage`, `PhoneVo::fromStorage`; `Persistence/Doctrine/Mapper/AssetMapper` — `MoneyVo::fromStorage` (3 вызова). Следовать `Infrastructure/AGENTS.md` → «Persistence». Проверка: интеграционные чтения user/asset без изменения контракта.
- [x] 2.2 Убедиться, что серверные `InvalidArgumentException`/`LogicException` не переведены: `Infrastructure/Notification/Template/TwigNotificationTemplateRenderer`, `Persistence/Doctrine/Query/{Common/DoctrineFilterApplier,User/UserTaskIdFilterApplier,TaskGroup/TaskGroupEntityFetcher}`, `Application/Utils/Collection/BatchUtils`, `Application/Model/Auth/RefreshTokenModel`. Проверка: `tests/Application/Utils/Collection/BatchUtilsTest` остаётся на `InvalidArgumentException`.

## 3. Presentation: граница разбора и маппинг

- [x] 3.1 `Controller/BaseController::parse(callable)` ловит `InvalidArgumentException` и бросает `MalformedRequestException`; удалить правило/тест `ArchitectureTest::testControllersDoNotTranslateExceptions`. Обернуть вызовы `*Model::fromArray($request->query->all())` и `*Model::fromArray($this->requestPayload($request))` во всех контроллерах (`Asset`, `Auth`, `Task`, `TaskGroup`, `User`, `Notification`); `toArray`/`execute` не оборачивать. Следовать `Presentation/AGENTS.md` → «Controller».
- [x] 3.2 `Controller/File/FileController`: транспортные проверки (нет поля `file`, файл не читается, MIME не определяется) — `MalformedRequestException` (`400`); содержательные (пустой файл, размер, недопустимый MIME) остаются в `UploadFilePolicy` → `422`; убрать дублирующую проверку «empty» в контроллере.
- [x] 3.3 `Http/ApiExceptionSubscriber`: удалить ветку `InvalidArgumentException`; роли `MalformedPayload` → `400`, `UnprocessablePayload` → `422` в `match`; добавить точечную проверку `Symfony\Component\Uid\Exception\InvalidArgumentException` → `400` (сообщение `Invalid UUID.`). Проверка: `tests/Presentation/Http/ApiExceptionSubscriberTest` — `MalformedRequestException` → `400`, `ValidationException` → `422`, «голый» `InvalidArgumentException` → `500` с маскировкой; `tests/Integration/Platform/PathIdentifierTest` — `400` сохраняется.
- [x] 3.4 Обновить `Presentation/AGENTS.md` → «Ошибки → HTTP»: `400` (разбор), `422` (валидация), `BaseController::parse`, точечная проверка UUID, «прочее `InvalidArgumentException` → `500`»; убрать правило «нет `catch` в контроллерах».

## 4. Тесты и спеки

- [x] 4.1 Обновить юнит-тесты под `ValidationException`: `tests/Application/ValueObject/Common/*`, `tests/Application/Utils/Wire/{String,Number}AssertUtilsTest`, `tests/Application/Model/{Task,File,Notification}*`, `tests/Application/Policy/User/PasswordPolicyTest`.
- [x] 4.2 Обновить интеграционные тесты `400 → 422` по дельтам: `AuthControllerTest` (пароль), `UserControllerTest` (поля профиля, пустой пароль, `avatarFileId`), `TaskControllerTest` (`parentId`, имя, статус, `userId`), `AssetControllerTest` (цена, ссылки), `TaskGroupControllerTest` (`taskIds`), `NotificationPreferenceControllerTest` (transactional), `FileControllerTest` (лимиты), `PathIdentifierTest` (path-UUID → `422`).
- [x] 4.3 Обновить `## Notes` в `openspec/specs/`: `errors` (новые типы, `fromStorage`, `BaseController::parse`), `auth`, `assets`, `tasks`, `task-groups`, `notifications` (`VALIDATION_ERROR (400 → 400/422)`, ссылки из тела `400 → 422`); сверить дельты change'а с фактическим поведением.

## 5. Сквозные проверки

- [x] 5.1 Прогнать `composer cs-check`, `composer phpstan`, `php bin/phpunit` из `api/`; разобрать падения и закрыть оставшиеся места, где серверная ошибка давала `400`.
- [x] 5.2 `openspec validate client-input-errors --strict`; сверить `specs/**` дельты с `openspec/specs/**`.

## Workflow follow-up

- `@custom-verify`: test-runner → openspec-verify-change → reviewer → critic; заполнить `verification.md`.
- `openspec-archive-change` — после заполненного `verification.md` и согласия пользователя.
- Трекер не подключён: статус work package не меняется.
