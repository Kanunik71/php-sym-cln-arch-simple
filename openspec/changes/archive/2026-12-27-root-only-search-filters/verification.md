# Verification

**Задача**: Зафиксировать границу универсального поиска: `filter[field][op]` и сортировка фильтруют только по полям корневой таблицы агрегата и никогда не джойнят связи; `taskId` убрать из `GET /api/users/query` и меты без нового эндпоинта — просто урезать текущие возможности; денормализация/проекция и Elasticsearch — вне scope.
**Трекер**: не использовался
**Риск**: высокий
**BASE**: `57f76631c1196a24815af6f9965cd4f35d4ad062`
**Ветка**: `feat/root-only-search-filters`
**Роли**: reviewer, critic — субагенты (изолированный контекст); analyst — субагент (`custom-analyse`)
**Итог**: PASS

## Трассировка AC

| AC | Источник | Код | Тест | Статус |
|----|----------|-----|------|--------|
| Q1 | `specs/query/spec.md` → Параметры выборки / Пагинация и сортировка | `api/src/Infrastructure/Persistence/Doctrine/Repository/DoctrineUserRepository.php:96-127`; `.../Query/Common/DoctrinePaginationApplier.php` | `UserSearchQueryUseCaseTest::testPagination`, `testSortByEmail/Fname/Lname/City/CreatedAt`, `testAppliesDefaultSortWhenModelSortIsNull` | ✅ |
| Q2 | `specs/query/spec.md` → Параметры выборки / Неизвестное поле сортировки | `api/src/Application/Model/User/Action/UserSearchModel.php:27-38`; `api/src/Application/UseCase/User/Query/UserSearchQueryUseCase.php:27-32` | `UserSearchModelTest::testFromArrayRejectsUnknownSortField`, `UserSearchQueryUseCaseTest::testRejectsInvalidSortField`, `UserControllerTest::testQueryRejectsUnknownSortFieldReturnsBadRequest` | ✅ |
| Q3 | `specs/query/spec.md` → Фильтры / Фильтр применён | `api/src/Infrastructure/Persistence/Doctrine/Query/User/UserFilterFieldDoctrineMap.php:16-25`; `.../User/UserListCriteriaApplier.php:21-31`; `.../DoctrineFilterApplier.php` | `UserSearchQueryUseCaseTest::testFilterByEmail/Fname/Lname/City/CreatedAt`, `testReturnsMappedPage`, `UserControllerTest::testQueryUsersReturnsOk` | ✅ |
| Q4 | `specs/query/spec.md` → Фильтры / Фильтр отклонён | `api/src/Application/Utils/Wire/FilterFieldUtils.php:23-32`; `api/src/Application/Model/Common/Filter/StringFilterModel.php:23-27` | `UserControllerTest::testQueryInvalidFilterReturnsBadRequest`, `UserSearchModelTest::testFromArrayRejectsUnknownFilterField` | ✅ |
| Q5 | `specs/query/spec.md` → Фильтры / Поле связи не фильтруется | `api/src/Application/Enum/User/UserFilterFieldEnum.php:11-31`; `FilterFieldUtils.php:23-32` | `UserSearchModelTest::testFromArrayRejectsTaskIdFilter`, `UserControllerTest::testQueryRejectsTaskIdFilterReturnsBadRequest` | ✅ |
| U1 | `specs/users/query/spec.md` → Фильтруемые поля / Один оператор на поле | `api/src/Application/Model/Common/Filter/StringFilterModel.php:23-27` | `UserSearchModelTest::testFromArrayRejectsMultipleOperatorsForOneField` | ✅ |
| U2 | `specs/users/query/spec.md` → Фильтруемые поля / Подсчёт total | `api/src/Infrastructure/Persistence/Doctrine/Repository/DoctrineUserRepository.php:106-109` (`COUNT(u.id)`, тот же criteria applier) | `UserSearchQueryUseCaseTest::testReturnsMappedPage`, `testFilterByEmail/Fname/Lname/City/CreatedAt`, `testPagination` | ✅ |
| U3 | `specs/users/query/spec.md` → Фильтруемые поля / Фильтр по задаче отклонён | `api/src/Application/Enum/User/UserFilterFieldEnum.php:11-17`; `FilterFieldUtils.php:23-32` | `UserSearchModelTest::testFromArrayRejectsTaskIdFilter`, `UserControllerTest::testQueryRejectsTaskIdFilterReturnsBadRequest` | ✅ |
| M1 | `specs/users/query-meta/spec.md` → Мета-описание поиска / Получение мета-описания | `api/src/Application/UseCase/User/Query/UserSearchMetaQueryUseCase.php:20-27`; `api/src/Application/Service/Common/SearchQueryMetaService.php` | `UserSearchMetaQueryUseCaseTest::testReturnsSearchUsersQueryMeta`, `UserControllerTest::testQueryMetaReturnsOk` | ✅ |
| M2 | `specs/users/query-meta/spec.md` → Мета-описание поиска / Фильтры без полей связей | `api/src/Application/Enum/User/UserFilterFieldEnum.php:11-17`; `UserSearchMetaQueryUseCase.php:20-27` | `UserSearchMetaQueryUseCaseTest::testReturnsSearchUsersQueryMeta`, `UserControllerTest::testQueryMetaReturnsOk` | ✅ |
| T1 | `**Задача**`: правило «только root-поля, без join» в спеках и AGENTS | `api/src/Application/AGENTS.md` (Model, Port); `api/src/Infrastructure/AGENTS.md` (Persistence); дельты `specs/query|users/query|users/query-meta` | поведение покрыто Q1–Q5, U1–U3, M1–M2; `openspec validate --strict` valid | ✅ |
| T2 | `**Задача**`: `taskId` убран из `GET /api/users/query` и меты, нового эндпоинта нет | `UserFilterFieldEnum.php`, `UserFilterFieldDoctrineMap.php`, `UserListCriteriaApplier.php`, удалён `UserTaskIdFilterApplier.php`; новых маршрутов нет | U3, M2; `UserControllerTest::testQueryRejectsTaskIdFilterReturnsBadRequest`, `testQueryMetaReturnsOk` | ✅ |
| T3 | `**Задача**`: денормализация/проекция и Elasticsearch — вне scope | `design.md` Non-Goals; в `git diff BASE` нет миграций, новых таблиц/проекций, ES-клиентов, изменений async/security | — (проверка diff; подтверждено reviewer и critic) | ✅ |

## Проверки

Прогон на итоговом дереве: `HEAD = BASE = 57f76631c1196a24815af6f9965cd4f35d4ad062`, ветка `feat/root-only-search-filters`, изменения change не закоммичены; окружение — Docker `docker compose -f ../docker/docker-compose.yml exec php` (PHP 8.3.38); БД, Redis, RabbitMQ, Mailpit доступны, skipped — 0.

| Что | Окружение | Результат |
|-----|-----------|-----------|
| `composer cs-check` | Docker PHP 8.3.38 | OK (0 из 541 файлов к правке) |
| `composer phpstan` | Docker PHP 8.3.38 | OK |
| `php bin/phpunit` | Docker PHP 8.3.38 | 622/622 passed, 3913 assertions, failed: 0 |
| `ArchitectureTest` | Docker PHP 8.3.38 | 16/16 OK |
| `openspec validate root-only-search-filters --strict` | host | valid |

Последний прогон: **`57f76631c1196a24815af6f9965cd4f35d4ad062`** (рабочее дерево с незакоммиченными изменениями change) — все вердикты ниже относятся к нему. После прогона `api/src`, `api/tests`, `openspec/specs` и `tasks.md` не менялись; заполнен только `verification.md`.

Падения: нет

Не запускалось: нет

## Reviewer

Раунд 1 (после apply, до critic): Вердикт: OK.

Раунд 2 (после исправления major critic): Вердикт: ЕСТЬ ЗАМЕЧАНИЯ (2 minor, оба исправлены).

- [minor] `openspec/changes/root-only-search-filters/tasks.md:5,15` — в задачах не отражены `UserSearchModel::fromArray()` и новые тесты `testFromArrayRejectsUnknownSortField`, `testFromArrayRejectsMultipleOperatorsForOneField`, `testQueryRejectsUnknownSortFieldReturnsBadRequest`. Правило: `AGENTS.md:18` + `openspec/config.yaml:92` («Каждая задача называет затрагиваемые файлы и способ проверки»). Исправлено: да (обновлены 1.1 и 3.1).
- [minor] `openspec/changes/root-only-search-filters/specs/users/query/spec.md:14` — `Covers` сценария «Один оператор на поле» ссылался на тест неизвестного поля. Правило: `AGENTS.md:19` («спеки описывают фактическое поведение кода и тестов — источник истины»). Исправлено: да (неверная ссылка убрана, оставлен `testFromArrayRejectsMultipleOperatorsForOneField`).

## Critic

### Раунд 1

Вердикт: NEEDS_WORK

- [major] `openspec/changes/root-only-search-filters/specs/query/spec.md:7` (и `:15-20`) — `GET /api/users/query?sort=taskId` отдавал `500` вместо `400 VALIDATION_ERROR`: проверка whitelist сортировки была только в use case вне `BaseController::parse()`.
  Сценарий: `GET /api/users/query?sort=taskId` → `500` с `codeId = VALIDATION_ERROR`; ожидалось `400` с `codeId = VALIDATION_ERROR`.
  Сделано: `UserSearchModel::fromArray()` валидирует `sort` через `SortFieldUtils::assertAllowed(..., UserSortFieldEnum::values())` (в `parse()` → `400`); `UserSearchQueryUseCase` сохраняет защиту для прямых вызовов; добавлены `testFromArrayRejectsUnknownSortField`, `testQueryRejectsUnknownSortFieldReturnsBadRequest`, обновлены `Covers` и `design.md`.
- [minor] `openspec/changes/root-only-search-filters/specs/users/query/spec.md:14` — сценарий «Один оператор на поле» не имел доказывающего теста, `Covers` ссылался на тесты сортировки/неизвестного поля.
  Сценарий: `filter[email][eq]=a&filter[email][ne]=b` → должен быть `400 VALIDATION_ERROR`; теста не было.
  Сделано: добавлен `UserSearchModelTest::testFromArrayRejectsMultipleOperatorsForOneField`, неверные ссылки убраны из `Covers`.

### Раунд 2

Вердикт: NEEDS_WORK

- [major] `openspec/changes/root-only-search-filters/specs/users/query/spec.md:14` (и `tasks.md:5,15`) — зелёный прогон выполнен до правок артефактов change (`specs/users/query/spec.md`, `tasks.md`), поэтому к текущему дереву не относится.
  Сценарий: после прогона изменены `specs/users/query/spec.md` и `tasks.md`; полного прогона на итоговом дереве нет.
  Сделано: все проверки шага 1 перезапущены на итоговом дереве (см. «Проверки»); после прогона код, спеки и задачи не менялись. Содержательных претензий к коду/дельтам в раунде 2 нет; формально это второй `NEEDS_WORK` — по правилу решение за пользователем (третий раунд critic не запускается). Решение пользователя: принять change и архивировать (подтверждено «архивируй», 2026-12-27).

## Хвосты

- Нет.

## Итог

Поставлено: правило root-only поиска в AGENTS и дельтах `query`, `users/query`, `users/query-meta`; `taskId` удалён из `GET /api/users/query` и меты (`400 VALIDATION_ERROR`); удалён особый апплаер связи и `DISTINCT`, `total` считается по корню; неизвестное поле сортировки теперь даёт `400 VALIDATION_ERROR` в разборе запроса. При archive обновятся `openspec/specs/query/spec.md`, `openspec/specs/users/query/spec.md`, `openspec/specs/users/query-meta/spec.md` (Notes `users/query` и `users/query-meta` уже обновлены в apply). Все проверки на итоговом дереве зелёные; пользователь подтвердил принятие и архивацию change.
