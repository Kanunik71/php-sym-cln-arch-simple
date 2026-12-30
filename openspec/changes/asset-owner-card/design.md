# Design

## Context

Сейчас `AssetDetailModel` и `AssetViewModel` несут только `ownerId`; `AssetEntity::$owner` (`ManyToOne` на `UserEntity`) в read-запросах не подгружается (в `AssetEntity` есть read-only колонка-зеркало `ownerId`, чтобы hydrate без join). Спека `assets` фиксирует `ownerId` в JSON, `AssetQueryUseCase` проверяет доступ по `$detail->ownerId`.

Требования — в `specs/assets`, `specs/assets/view`, `specs/data-retention`, `specs/users/delete`, `specs/accounts/members`. Согласованный подход: карточка владельца через JOIN в существующем fetch-запросе; единый batch-загрузчик карточек (дозапрос по `ownerId`) — отдельное будущее изменение.

Архитектурные рамки: `api/src/Application/AGENTS.md` (Model, Mapper, UseCase), `api/src/Infrastructure/AGENTS.md` (Persistence: fetcher загружает ровно те связи, которые читает mapper; DQL имена свойств — через `*Entity::FIELD_*`; Mapper — единственное место встречи Entity и Application Model).

## Goals / Non-Goals

**Goals:**
- `UserLightModel` (`Application/Model/User/Read/UserLightModel.php`) — краткая карточка владельца: `id`, `displayName`, `email` (nullable), `avatar` (`?FileItemModel`), `deleted` (bool); реализует `ArrayableModelInterface` (`fromArray`/`toArray`).
- `UserLightModelMapper` (`Application/Mapper/User/UserLightModelMapper.php`) — `UserModel` → `UserLightModel`: `displayName = trim(fname + " " + lname)` или `email`; `avatar` через существующий `FileItemModelMapper`; отдельная фабрика `deleted($id)` с `displayName = "Deleted"`, `email/avatar = null`, `deleted = true`.
- `AssetDetailModel` и `AssetViewModel`: публичное поле `owner: UserLightModel` вместо `ownerId`; `fromArray`/`toArray` без `ownerId`, с обязательным вложенным `owner`.
- `AssetQueryUseCase`: проверка владельца по `$detail->owner->id` (Policy остаётся прежней).
- Infrastructure: `AssetEntityFetcher` фетч-джоинит владельца в `viewQuery()` (`leftJoin` + `addSelect`, без фильтра `deletedAt`, чтобы soft-deleted строка пришла и была замаскирована); `AssetMapper` маппит `owner` через `UserMapper` + `UserLightModelMapper`: если строка владельца отсутствует (физически вычищена retention) или помечена удалённой — tombstone по `ownerId` сущности.
- Тесты: обновить `AssertsAssetModelTrait`/`AssertsAssetDetailModelTrait`, добавить проверку tombstone удалённого/отсутствующего владельца в Application Query и HTTP-интеграции.

**Non-Goals:**
- Единый batch-загрузчик пользовательских карточек и его порт/переиспользование в задачах/группах/файлах.
- Переименование `ownerId` в `AssetModel`, портах, Link-портах, тестовых фикстурах и БД.
- Запрет ссылок на удалённых пользователей, переназначение/передача владельца.
- Миграции БД, async/outbox, кэш, изменения прав доступа, Presentation/маршруты.

## Decisions

### Application: новая response-модель и маппер

- `UserLightModel` живёт в `Application/Model/User/Read/` (роль response Model, раздел «Model»). Поля типизированы; `displayName` — всегда непустая строка (константа `DELETED_DISPLAY_NAME = 'Deleted'`), `email`/`avatar` nullable, `deleted` bool. `fromArray` — на wire-границе (для декодирования в тестах/клиентах), `toArray` — сериализация.
- `UserLightModelMapper` — статический Application Mapper (прецедент `TaskLightModelMapper`, `FileItemModelMapper`), без I/O. `fromModel(UserModel $user, FileDownloadUrlProviderInterface $urlProvider)` собирает карточку активного пользователя (`displayName = trim(fname + " " + lname)` или `email`, `avatar` через `FileItemModelMapper`); `deleted(string $id)` — отдельная фабрика tombstone (`displayName = "Deleted"`, `email`/`avatar = null`, `deleted = true`). Два взаимно исключающих пути без дублирующего булева параметра.
- `AssetDetailModel`/`AssetViewModel` получают `owner: UserLightModel` на месте `ownerId`; `fromArray` использует `InputAssertUtils::requiredNestedModel`, `toArray` — `owner->toArray()`. `ownerId` из response-моделей удаляется (**BREAKING** для JSON).
- `AssetQueryUseCase` использует `$detail->owner->id` для `AssetAccessPolicy::canAccess`. Persistence `AssetModel` и порты по-прежнему работают с `ownerId`.

### Infrastructure: JOIN и tombstones

- `AssetEntityFetcher::viewQuery()` (используется `findViewById`, `findDetailById`, `listViewsByIdsInOrder`, `listViewByTaskId`) добавляет `addSelect(owner)` + `leftJoin('a.owner', owner)`. To-one join не размножает строки и не влияет на пагинацию; владелец читается тем же запросом, без N+1. Это отступление в сторону простоты от будущего batch-загрузчика — осознанно, по решению задачи.
- `leftJoin` без условия по `deletedAt`: soft-deleted строка владельца должна прийти в результат, чтобы маппер отдал tombstone с `deleted = true`; фильтр по soft-delete здесь не используется. Отсутствующая строка (после `app:data:cleanup-deleted`) даёт `null` в join; `AssetEntity::$owner`/`getOwner()` становятся nullable (колонка `owner_id` остаётся NOT NULL, запись всегда задаёт `owner`), маппер в обоих случаях (`null` или `isDeleted()`) отдаёт `UserLightModelMapper::deleted($ownerId)`. Удаление участника из аккаунта (`AccountMemberRemoveUseCase`) не удаляет профиль: такой владелец остаётся активным пользователем и получает обычную карточку (`deleted = false`).
- `AssetMapper` (Infrastructure) получает зависимость `UserMapper` (уже есть entity→`UserModel`), маппит владельца в `UserLightModel` через `UserLightModelMapper` с `FileDownloadUrlProviderInterface`, который уже передаётся в `toViewModel`/`toDetailModel`. Для `findView`/`findDetail` перед чтением владельца вызывается `DoctrineAssociationAssertUtils::assertInitialized($entity->getOwner(), AssetEntity::class.'::'.AssetEntity::FIELD_OWNER)` (null допустим — отсутствующая строка), чтобы забытый fetch-join не превращался в lazy-load; при `null` после join tombstone строится по `ownerId` сущности.
- Альтернатива — отдельный batch-запрос по `ownerId` (единый механизм на будущее): отклонена в этом change, чтобы не заводить порт/загрузчик и не менять все read-пути; контракт Application (`owner`) от выбора не зависит, переключение возможно позже локально в Infrastructure.
- Альтернатива — скалярная проекция полей владельца в DQL вместо гидратации `UserEntity`: отклонена как более сложная переделка результата fetcher-а (смешанные rows вместо entity) ради экономии на гидратации; при необходимости заменяется позже.

### Тесты и спеки

- `AssertsAssetModelTrait`/`AssertsAssetDetailModelTrait` используют общий `api/tests/Support/Trait/Model/AssertsUserLightModelTrait.php` и проверяют `owner` (id, displayName, email, deleted, avatar) вместо `ownerId`, подтягивая пользователя через TestBed.
- Новые тесты: Application Query `AssetListTaskQueryUseCaseTest::testReturnsDeletedOwnerTombstone` (удалённый профиль и отсутствующая строка), HTTP `TaskAssetControllerTest::testTaskAssetsShowDeletedOwnerTombstone` (tombstone в списке ассетов задачи), HTTP `AssetControllerTest::testGetAssetOwnerCardUsesEmailFallbackAndAvatar` (фолбэк `displayName = email` и непустой `avatar`); активный владелец проверяется существующими `testGetAssetReturnsOk`, `testListAssetsReturnsOk` и use-case тестами через обновлённые трейты и явную проверку отсутствия `ownerId` в JSON.
- Дельты спек: `specs/assets`, `specs/assets/view`, `specs/data-retention`, `specs/users/delete`, `specs/accounts/members` — в change `asset-owner-card`.
- Документация: обновлена таблица гидратации в `api/src/Infrastructure/AGENTS.md` (Asset view/detail грузят `owner`).

## Risks / Trade-offs

- **Breaking JSON-контракт**: клиенты, читающие `ownerId`, ломаются → дельта спек, явная пометка **BREAKING** в proposal, обновление интеграционных тестов и трейтов; `owner.id` несёт тот же идентификатор.
- **Удалённый/отсутствующий владелец**: `leftJoin` + tombstone не даёт 500 и не раскрывает PII удалённого профиля; nullable-ассоциация не ломает hydration при отсутствующей строке. Риск скрытой lazy-загрузки при забытом join → `DoctrineAssociationAssertUtils::assertInitialized` в маппере, все view/detail/list-методы идут через `viewQuery()`, покрыто тестами.
- **Видимость email/аватара**: для активного владельца карточка раскрывает email и аватар всем, у кого есть доступ к ассету/задаче (в т.ч. бывший участник аккаунта остаётся видимым как активный владелец) → согласовано с задачей; для удалённого профиля PII скрывается tombstone-ом. Список пользователей аккаунта по-прежнему ограничен участниками.
- **Дублирование колонок пользователя в списках**: to-one join повторяет поля владельца на строку; на текущих объёмах (страница ≤100, ассеты задачи) приемлемо; при росте — переключение на batch-загрузчик без изменения Application-контракта.
- **Гидратация `UserEntity` целиком** (включая password hash) в памяти при join → наружу не сериализуется, маппер берёт только карточные поля; оптимизация проекцией — вне scope.

## Migration Plan

Миграций БД нет. Деплой: API-релиз с изменённым JSON; клиенты обновляются синхронно (поле `ownerId` удалено, вместо него `owner`). Откат — возврат кода/спек к предыдущему состоянию; данные не затрагиваются.

## Open Questions

Нет.
