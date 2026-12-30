# Verification

**Задача**: поменять порядок вызовов в `AssetLifecycleService::deleteBatch` (корень ассета должен блокироваться раньше `assetTask`/`assetImage`); в спеках жёстко прописать порядок блокировок и мутаций строк: главный порядок основных сущностей и для каждой сущности порядок её подсущностей, чтобы реверс порядка (как с `asset_file` до `assets`) не повторялся.
**Трекер**: не использовался
**Риск**: высокий
**BASE**: c128ea78fde015b15d9af93ad1cebbb8c265d278
**Ветка**: main (рабочее дерево с незакоммиченными изменениями; ветка/коммиты — пользователь)
**Роли**: reviewer; critic (высокий риск) — субагенты
**Итог**: PASS

## Трассировка AC

| AC | Источник | Код | Тест | Статус |
|----|----------|-----|------|--------|
| AC1 | `**Задача**` ч.1: `deleteBatch` — корень ассета раньше `assetTask`/`assetImage` | `api/src/Application/Service/Asset/Lifecycle/AssetLifecycleService.php:32-35` | `api/tests/Application/Service/Asset/Lifecycle/AssetLifecycleServiceTest.php::testLocksAssetRootBeforeLinkRows` | ✅ |
| AC2 | `**Задача**` ч.2: в спеках жёстко прописан главный порядок сущностей и порядок подсущностей каждой сущности | `openspec/changes/row-lock-order/specs/transactions/spec.md:5-63` (3 ADDED requirements), `api/src/Application/AGENTS.md:189-203`, `api/src/Infrastructure/AGENTS.md:104` | `openspec validate row-lock-order --strict`; трассировка сценариев ниже | ✅ |
| S1 | `transactions/spec.md` → «Единый порядок типов строк» / «Удаление аккаунта идёт по порядку типов» | `api/src/Application/Service/Account/Lifecycle/AccountLifecycleService.php:36-44`, `api/src/Infrastructure/Persistence/Doctrine/Repository/DoctrineAccountRepository.php:160-187` | `api/tests/Application/UseCase/Account/Action/AccountDeleteUseCaseTest.php::testDeletesInRowLockOrder` | ✅ |
| S2 | `transactions/spec.md` → «Единый порядок типов строк» / «Снятие участника идёт по порядку типов» | `api/src/Application/UseCase/Account/Action/AccountMemberRemoveUseCase.php:62-74` | `api/tests/Application/UseCase/Account/Action/AccountMemberRemoveUseCaseTest.php::testRemovesMemberInRowLockOrder`, `::testRemovesMemberWithUppercaseTargetUserIdResetsLastAccountId` | ✅ |
| S3 | `transactions/spec.md` → «Единый порядок типов строк» / «Удаление пользователя идёт по порядку типов» | `api/src/Application/UseCase/User/Action/UserDeleteUseCase.php:42-98` | `api/tests/Application/UseCase/User/Action/UserDeleteUseCaseTest.php::testDeletesInRowLockOrder` | ✅ |
| S4 | `transactions/spec.md` → «Корень раньше подсущностей» / «Удаление ассета блокирует корень раньше связей» | `api/src/Application/Service/Asset/Lifecycle/AssetLifecycleService.php:32-35` | `api/tests/Application/Service/Asset/Lifecycle/AssetLifecycleServiceTest.php::testLocksAssetRootBeforeLinkRows` | ✅ |
| S5 | `transactions/spec.md` → «Корень раньше подсущностей» / «Обновление ассета меняет корень раньше изображений» | `api/src/Application/UseCase/Asset/Action/AssetUpdateUseCase.php:85-93`, `api/src/Infrastructure/Persistence/Doctrine/Link/DoctrineAssetImageLink.php:125-171` | `api/tests/Application/UseCase/Asset/Action/AssetUpdateUseCaseTest.php::testLocksAssetRootBeforeExistingImageRows` | ✅ |
| S6 | `transactions/spec.md` → «Корень раньше подсущностей» / «Добавление участника блокирует users до вставки account_users» | `api/src/Application/UseCase/Account/Action/AccountMemberAddUseCase.php:53-64` | `api/tests/Application/UseCase/Account/Action/AccountMemberAddUseCaseTest.php::testLocksUserBeforeInsertingMembershipAndPreferences` | ✅ |
| S7 | `transactions/spec.md` → «Подсущности в блоках сущностей» / «Удаление задачи чистит связи в порядке блоков» | `api/src/Application/UseCase/Task/Action/TaskDeleteUseCase.php:28-35`, `api/src/Application/Service/Task/Lifecycle/TaskLifecycleService.php:72-88` | `api/tests/Application/UseCase/Task/Action/TaskDeleteUseCaseTest.php::testLocksTaskRootBeforeLinks` | ✅ |
| S8 | `transactions/spec.md` → «Подсущности в блоках сущностей» / «Удаление ассета удаляет связи его блока» | `api/src/Application/Service/Asset/Lifecycle/AssetLifecycleService.php:32-35` | `api/tests/Application/Service/Asset/Lifecycle/AssetLifecycleServiceTest.php::testLocksAssetRootBeforeLinkRows` | ✅ |

## Проверки

| Что | Окружение | Результат |
|-----|-----------|-----------|
| `composer cs-check` | `docker compose -f docker/docker-compose.yml run --rm -T --entrypoint sh php -c ...` | OK (0 of 577 files to fix) |
| `composer phpstan` | то же | OK (No errors) |
| `php bin/phpunit` | `docker compose -f docker/docker-compose.yml run --rm -T -e TEST_TOKEN=2 --entrypoint php php bin/phpunit` (`app_test2`) | 890/890, failed: 0 (6024 assertions) |
| `ArchitectureTest` | `... --entrypoint php php bin/phpunit tests/Application/ArchitectureTest.php` | OK (17 tests, 18 assertions) |
| `openspec validate row-lock-order --strict` | host | valid |

Последний прогон: **`c128ea78fde015b15d9af93ad1cebbb8c265d278`** (рабочее дерево с незакоммиченными изменениями change и предыдущих задач; `git stash create` отпечаток дерева на момент critic — `e64d2cd3e8184a4ae5a3b0a13a7cf9467785f803`) — все вердикты ниже относятся к нему.
Правка после прогона → новый прогон, старый результат не считается.

Падения: нет

Не запускалось: нет (dev-БД `app` не использовалась; тесты шли на отдельной БД `app_test2`, т.к. в дереве есть незакоммиченные изменения схемы предыдущей задачи и параллельный прогон на `app_test`)

## Reviewer

Вердикт: OK (после исправлений)

- [major] `specs/transactions/spec.md:7` (и `proposal.md`, `design.md`, `AGENTS.md`) — канонический список типов строк расходился с фактическим порядком (`refresh_tokens`/`user_notification_preferences`/`file_uploads` должны идти после `users` и до `accounts`). Исправлено: да (список приведён к фактическому порядку во всех пяти источниках).
- [minor] `AccountMemberRemoveUseCase.php:62` — `$targetUserId` не канонизировался до доступа к карте лока (uppercase UUID). Исправлено: да (канонизация + тест `testRemovesMemberWithUppercaseTargetUserIdResetsLastAccountId`).
- [minor] `api/tests/AGENTS.md:89` — в перечне тестов с `SqlQueryCaptureTrait` пропущен `AccountMemberAddUseCaseTest`. Исправлено: да.
- [minor] `tasks.md:5` — ссылка на несуществующую задачу 1.8. Исправлено: да (`1.2, 1.4–1.6, 3.1`).

Повторное ревью: OK, новых замечаний нет.

## Critic

### Раунд 1

Вердикт: PASS

- [minor] `api/src/Application/Service/Account/Lifecycle/AccountLifecycleService.php:36` — параметр `DateTimeImmutable $now` не используется (репозиторий берёт `new DateTimeImmutable()`); в `BASE` поведение то же, не регрессия change. Сделано: позиция вынесена в «Хвосты».

## Хвосты

- Неиспользуемый параметр `DateTimeImmutable $now` в `AccountLifecycleService::softDeleteAndDetachAccess()` (и `AccountDeleteUseCase` передаёт `new DateTimeImmutable()`) — предсуществовало в `BASE`; убрать/пробросить время в `AccountRepositoryInterface::softDelete` отдельным change по желанию — ответственный: пользователь.

## Итог

Поставлено: исправлен порядок `AssetLifecycleService::deleteBatch` (корень `assets` → `asset_task` → `asset_file` → outbox); в `transactions` добавлены три требования канона порядка локов/подсущностей; приведены к порядку `AccountLifecycleService`, `UserDeleteUseCase`, `AccountMemberRemoveUseCase`, `DoctrineAccountRepository::softDelete` (immediate raw `UPDATE accounts`, лок `users FOR UPDATE` до чтения owned-аккаунтов — сериализация с `AccountCreateUseCase` сохранена); обновлены `Application/AGENTS.md`, `Infrastructure/AGENTS.md`, `tests/AGENTS.md`, Notes `users/delete` и `data-integrity`, Purpose `transactions`; добавлены трейт `SqlQueryCaptureTrait` и тесты порядка SQL.

При archive в `openspec/specs/transactions/spec.md` войдут три ADDED-требования («Единый порядок типов строк», «Корень раньше подсущностей», «Подсущности в блоках сущностей»); Notes/Purpose основных спек уже обновлены. Change готов к финальному ревью пользователя и архивации.
