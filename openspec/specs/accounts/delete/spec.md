# Accounts Delete Specification

## Purpose

Удаление аккаунта владельцем: `DELETE /api/accounts/{id}` мягко удаляет аккаунт, блокирует доступ участникам и запускает отложенную физическую чистку данных.

## Requirements

### Requirement: Удаление аккаунта владельцем
The API SHALL по `DELETE /api/accounts/{id}` с JWT с выбранным аккаунтом (иначе `403 ACCOUNT_REQUIRED`) разрешать удаление только `owner` и возвращать `204`: аккаунт soft-deleted, его участия, prefs, токены и upload-сессии удаляются сразу (+`storage.purge`), `lastAccountId` сбрасывается при совпадении, доступ с `accountId` — `401`; данные чистятся `app:data:cleanup-deleted`. Участники, оставшиеся без аккаунта, продолжают существовать и могут логиниться accountless.

#### Scenario: Удаление владельцем
- **GIVEN** владелец с выбранным аккаунтом удаляет аккаунт
- **WHEN** `DELETE /api/accounts/{id}`
- **THEN** `204`; аккаунт скрыт из списков; участники, настройки, refresh-токены и не-`Completed` upload-сессии аккаунта удалены; файлы-аватары пользователей не затронуты; токены участников с этим аккаунтом дают `401 INVALID_CREDENTIALS`; данные остаются до фоновой чистки
- **Covers:** `tests/Integration/Account/AccountControllerTest::testDeleteAccountReturnsNoContent`, `tests/Application/UseCase/Account/Action/AccountDeleteUseCaseTest::testSoftDeletesAccountAndRevokesAccess`

#### Scenario: Удаление последнего аккаунта
- **GIVEN** аккаунт — единственный активный аккаунт владельца
- **WHEN** `DELETE /api/accounts/{id}`
- **THEN** `204`; `lastAccountId` сброшен; владелец может войти снова и получить accountless-токен
- **Covers:** `tests/Application/UseCase/Account/Action/AccountDeleteUseCaseTest::testDeletesLastAccountLeavingUserAccountless`

#### Scenario: Удаление не владельцем
- **GIVEN** пользователь — admin или member аккаунта
- **WHEN** `DELETE /api/accounts/{id}`
- **THEN** `403 UNAUTHORIZED_ACCOUNT_ACCESS`; аккаунт не удалён

#### Scenario: Чужой или уже удалённый аккаунт
- **GIVEN** аккаунт не принадлежит пользователю или уже soft-deleted
- **WHEN** `DELETE /api/accounts/{id}`
- **THEN** `404 ACCOUNT_NOT_FOUND`

#### Scenario: Нет выбранного аккаунта
- **GIVEN** JWT с `accountId = null`
- **WHEN** `DELETE /api/accounts/{id}`
- **THEN** `403 ACCOUNT_REQUIRED`; аккаунт не удалён

#### Scenario: Фоновая чистка удалённого аккаунта
- **GIVEN** soft-deleted аккаунт с задачами, группами, ассетами, файлами
- **WHEN** истёк срок хранения и выполняется `app:data:cleanup-deleted`
- **THEN** все данные аккаунта и его ссылки удалены физически; файлы, оставшиеся без ссылок, удалены, для них записан `storage.purge`; файлы-аватары пользователей, на которые есть ссылки, не затронуты
