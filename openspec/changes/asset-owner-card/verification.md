# Verification

**Задача**: В ответах ассетов заменить `ownerId` на карточку владельца `owner` (`UserLightModel`: `id`, `displayName`, `email`, `avatar`, `deleted`) — в detail и view/list; `displayName` = `fname + lname` или `email`, у удалённого владельца `displayName = "Deleted"`; пока реализовать через JOIN, единый batch-загрузчик карточек отложить.
**Трекер**: не использовался
**Риск**: высокий
**BASE**: 9153735b08d32871b55ebda2d97eca3224818104
**Ветка**: main (рабочее дерево без коммита; `feat/*` не создавалась)
**Роли**: reviewer; critic — субагенты (изолированный контекст)
**Итог**: PASS

## Трассировка AC

### Критерии из текста `**Задача**`

| AC | Источник | Код | Тест | Статус |
|----|----------|-----|------|--------|
| AC1 | `**Задача**`: `owner` вместо `ownerId` в detail и view/list | `api/src/Application/Model/Asset/Read/AssetDetailModel.php:22,66`, `api/src/Application/Model/Asset/Read/AssetViewModel.php:20,60`, `api/src/Infrastructure/Persistence/Doctrine/Mapper/AssetMapper.php:82-86,134-138` | `AssetControllerTest::testGetAssetReturnsOk`, `AssetControllerTest::testListAssetsReturnsOk`, `TaskAssetControllerTest::testListAssetsReturnsOk`, `AssetQueryUseCaseTest::testReturnsMappedAssetDetail`, `AssetListQueryUseCaseTest::testReturnsAssetsForUser`, `AssetCreateUseCaseTest::testCreatesAsset`, `AssetUpdateUseCaseTest::testUpdatesAsset` | ✅ |
| AC2 | `**Задача**`: поля `UserLightModel` — `id`, `displayName`, `email`, `avatar`, `deleted` | `api/src/Application/Model/User/Read/UserLightModel.php:11-50`, `api/src/Application/Model/Common/FileItemModel.php` | `tests/Support/Trait/Model/AssertsUserLightModelTrait.php` (через оба ассетных трейта), `AssetControllerTest::testGetAssetReturnsOk`, `AssetControllerTest::testGetAssetOwnerCardUsesEmailFallbackAndAvatar` | ✅ |
| AC3 | `**Задача**`: `displayName` = `fname + lname` или `email` | `api/src/Application/Mapper/User/UserLightModelMapper.php:14-25` | `AssetControllerTest::testGetAssetReturnsOk` (`"Demo User"`), `AssetControllerTest::testGetAssetOwnerCardUsesEmailFallbackAndAvatar` (фолбэк на email) | ✅ |
| AC4 | `**Задача**`: удалённый владелец — `displayName = "Deleted"` | `api/src/Application/Mapper/User/UserLightModelMapper.php:27-36`, `api/src/Infrastructure/Persistence/Doctrine/Mapper/AssetMapper.php:230-246` | `AssetListTaskQueryUseCaseTest::testReturnsDeletedOwnerTombstone` (soft-deleted и отсутствующая строка), `TaskAssetControllerTest::testTaskAssetsShowDeletedOwnerTombstone` | ✅ |
| AC5 | `**Задача**`: JOIN, единый batch-загрузчик отложен | `api/src/Infrastructure/Persistence/Doctrine/Query/Asset/AssetEntityFetcher.php:248-255` (`leftJoin` + `addSelect` владельца), `api/src/Infrastructure/Persistence/Doctrine/Entity/AssetEntity.php:68-70,168-179` | все view/detail/list-тесты ассетов (67 тестов в целевом прогоне) | ✅ |

### Сценарии из дельт спек

| AC | Источник | Код | Тест | Статус |
|----|----------|-----|------|--------|
| S1 | `specs/assets/spec.md` → «Поля ассета» / «Формат идентификационных полей» | `api/src/Application/Model/Asset/Read/AssetDetailModel.php:35-42,63-67`, `api/src/Infrastructure/Persistence/Doctrine/Mapper/AssetMapper.php:130-141` | `AssetControllerTest::testGetAssetReturnsOk`, `AssertsAssetDetailModelTrait` | ✅ |
| S2 | `specs/assets/spec.md` → «Состав ассета в ответе» / «Форма ассета в ответе» | `AssetViewModel::toArray`, `AssetDetailModel::toArray`; `api/tests/Integration/Asset/AssetControllerTest.php:40-70,81-104` (проверка отсутствия `ownerId` в сыром JSON) | `AssetControllerTest::testListAssetsReturnsOk`, `AssetControllerTest::testGetAssetReturnsOk` | ✅ |
| S3 | `specs/assets/spec.md` → «Карточка владельца ассета» / «Карточка активного владельца» | `api/src/Application/Mapper/User/UserLightModelMapper.php:14-25`, `api/src/Infrastructure/Persistence/Doctrine/Mapper/AssetMapper.php:82-86,134-138` | `AssetControllerTest::testGetAssetReturnsOk`, `AssetControllerTest::testListAssetsReturnsOk`, `AssetQueryUseCaseTest::testReturnsMappedAssetDetail`, `AssetCreateUseCaseTest::testCreatesAsset` | ✅ |
| S4 | `specs/assets/spec.md` → «Фолбэк имени и аватар владельца» | `UserLightModelMapper::fromModel` + `FileItemModelMapper::fromFileId` | `AssetControllerTest::testGetAssetOwnerCardUsesEmailFallbackAndAvatar` | ✅ |
| S5 | `specs/assets/spec.md` → «Карточка удалённого или отсутствующего владельца» | `AssetMapper::ownerCard` (`isDeleted()`/`null` → `UserLightModelMapper::deleted`) | `AssetListTaskQueryUseCaseTest::testReturnsDeletedOwnerTombstone`, `TaskAssetControllerTest::testTaskAssetsShowDeletedOwnerTombstone` | ✅ |
| S6 | `specs/assets/view/spec.md` → «Владелец в детали и списке своих ассетов» | `AssetDetailModel`, `AssetViewModel`, `AssetMapper` | `AssetControllerTest::testListAssetsReturnsOk`, `AssetControllerTest::testGetAssetReturnsOk` | ✅ |
| S7 | `specs/assets/view/spec.md` → «Владельцы в списке ассетов задачи» | `AssetEntityFetcher::viewQuery()` (JOIN владельца для `listViewByTaskId`) | `TaskAssetControllerTest::testListAssetsReturnsOk`, `TaskAssetControllerTest::testTaskAssetsShowDeletedOwnerTombstone` | ✅ |
| S8 | `specs/data-retention/spec.md` → «Данные удалённого участника остаются» | `AssetMapper::ownerCard`; tombstone при `deleted_at`/отсутствии строки | `AssetListTaskQueryUseCaseTest::testReturnsDeletedOwnerTombstone`, `TaskAssetControllerTest::testTaskAssetsShowDeletedOwnerTombstone` | ✅ |
| S9 | `specs/data-retention/spec.md` → «Email занят до физической чистки» | не изменялось (`existsByEmail` смотрит всю таблицу) | `AuthControllerTest::testRegisterDuplicateEmailReturnsConflict` | ✅ |
| S10 | `specs/data-retention/spec.md` → «Пользователь физически очищен после retention» | не изменялось (`DeletedCleanupUseCase`) | `DeletedCleanupUseCaseTest::testPurgesExpiredUser` | ✅ |
| S11 | `specs/users/delete/spec.md` → «Удаление пользователя сохраняет данные в общем аккаунте» | не изменялось (`UserDeleteUseCase` сохраняет `ownerId` в данных) | `UserDeleteUseCaseTest::testKeepsSharedAccountDataWithDeletedOwner` | ✅ |
| S12 | `specs/accounts/members/spec.md` → «Удаление администратором другого администратора» | не изменялось (`AccountMemberRemoveUseCase`) | `AccountControllerTest::testRemoveAdminMemberReturnsNoContent`, `AccountMemberRemoveUseCaseTest::testRemovesAdminMember` | ✅ |
| S13 | `specs/accounts/members/spec.md` → «Удаление admin самого себя» | не изменялось | `AccountMemberRemoveUseCaseTest::testAllowsAdminSelfRemoval` | ✅ |
| S14 | `specs/accounts/members/spec.md` → «Владельца удалить нельзя» | не изменялось | `AccountControllerTest::testRemoveOwnerReturnsUnprocessableEntity`, `AccountMemberRemoveUseCaseTest::testOwnerCannotBeRemoved` | ✅ |
| S15 | `specs/accounts/members/spec.md` → «Удалённый участник теряет доступ» | не изменялось (`DoctrineUserProvider` проверяет участие) | `AccountMemberRemoveUseCaseTest::testRemovesMemberInRowLockOrder`, `AccountControllerTest::testRemoveAdminMemberReturnsNoContent` | ✅ |
| S16 | `specs/accounts/members/spec.md` → «Ошибки доступа и отсутствующая цель» | не изменялось | `AccountMemberRemoveUseCaseTest::testThrowsWhenTargetIsNotMember`, `AccountMemberRemoveUseCaseTest::testThrowsWhenAccountIsForeign`, `AccountControllerTest::testRemoveMissingMemberReturnsNotFound` | ✅ |

## Проверки

| Что | Окружение | Результат |
|-----|-----------|-----------|
| `composer cs-check` (эквивалент: `vendor/bin/php-cs-fixer fix --dry-run --diff --config=.php-cs-fixer.dist.php`) | `docker compose -f docker/docker-compose.yml run --rm --no-deps --entrypoint php -w /var/www/html -e XDEBUG_MODE=off php …` | OK (0 of 581 files to fix) |
| `composer phpstan` (эквивалент: `vendor/bin/phpstan analyse --configuration=phpstan.neon.dist --memory-limit=1G`) | там же | OK (No errors) |
| `php bin/phpunit` | там же | 895/895, failed: 0 (6227 assertions) |
| `ArchitectureTest` | там же: `vendor/bin/phpunit tests/Application/ArchitectureTest.php` | OK (18 tests, 19 assertions) |
| `openspec validate asset-owner-card --strict` | host | valid |

Последний прогон: **`9153735b08d32871b55ebda2d97eca3224818104` (BASE) + рабочее дерево, `git stash create` = `bb643511a68f74b3354259aad1bd7c9fed6eb958`, tree `6e0efa65f2b1a809740c0cb171d15e2fd8a3635c`** (до записи этого `verification.md`) — все вердикты ниже относятся к нему. Правок кода/артефактов change после прогона нет.

Падения: нет

Не запускалось: нет (`composer cs-check`/`composer phpstan` запускались не через composer-обёртку, потому что у host PHP нет openssl/mbstring; выполнены те же бинарники в php-контейнере).

## Reviewer

Вердикт: OK (после исправления minor-замечаний; major не было)

- [minor] `specs/users/delete`, `specs/accounts/members` не обновлены под отсутствие `ownerId` в ответе ассета. Исправлено: да (добавлены дельты, формулировки о владельце).
- [minor] `specs/assets/view`: имена PHP-классов в требовании. Исправлено: да (через endpoints/JSON-поля).
- [minor] `specs/data-retention`: деталь хранения `ownerId` в сценарии. Исправлено: да.
- [minor] дублирование проверки карточки в ассетных трейтах. Исправлено: да (`AssertsUserLightModelTrait`).
- [minor] ручной `array_map` вместо `decodeModelList` в `TaskAssetControllerTest`. Исправлено: да.
- [minor] `ownerCard()` между публичными методами `AssetMapper`. Исправлено: да (перенесён в конец).
- [minor] группа `Полный прогон` в `tasks.md`. Исправлено: да (задача 3.4).
- [minor] `Infrastructure/AGENTS.md` не упомянут в `design.md`. Исправлено: да.
- [minor] `proposal.md` не перечислял все дельты; `design.md` не синхронизировал список спек и `AssertsUserLightModelTrait`. Исправлено: да.

Незакрытых major нет.

## Critic

### Раунд 1

Вердикт: PASS (субагент, изолированный контекст; дерево `5d7f5b01f6664150e9a0d0cb459c2d2712573b2a`)

- [minor] `specs/users/delete/spec.md` — `Covers` ссылался на тест, не проверяющий ответ ассета. Исправлено: да (сценарий говорит о сохранении владельца в данных; ответ ассета покрыт `assets`-сценариями и tombstone-тестами).
- [minor] `specs/accounts/members/spec.md` — сценарий обещал карточку активного пользователя без теста. Исправлено: да (сценарий говорит о сохранении владельца; карточка активного владельца покрыта `assets`-сценариями).

После этих правок (только текст спек) проверки перезапущены на итоговом дереве; blocker/major нет.

## Хвосты

- Единый batch-загрузчик карточек пользователей (`UserLightModelLoader` по `ownerId`) — отложен по решению задачи (сейчас JOIN); отдельный change при необходимости.
- Перенос карточки владельца в задачи/группы/файлы — вне scope.

## Итог

Поставлено: `UserLightModel` + `UserLightModelMapper`, `owner` вместо `ownerId` в `AssetDetailModel`/`AssetViewModel` (detail, страница своих ассетов, ассеты задачи, ответы create/update), JOIN владельца в `AssetEntityFetcher`/`AssetMapper`, tombstone удалённого/отсутствующего профиля (`Deleted`), тесты и дельты спек. При archive обновятся: `openspec/specs/assets/spec.md`, `openspec/specs/assets/view/spec.md`, `openspec/specs/data-retention/spec.md`, `openspec/specs/users/delete/spec.md`, `openspec/specs/accounts/members/spec.md`. Change готов к финальному осмотру и архивации после согласия пользователя.
