# Accounts Members Specification

## Purpose

Управление участниками аккаунта: добавление существующего пользователя по email и удаление участника владельцем или администратором.

## Requirements

### Requirement: Добавление участника по email
The API SHALL по `POST /api/accounts/{id}/members` (`email`, `role?` = `admin|member`, по умолчанию `member`) с JWT с выбранным аккаунтом (иначе `403 ACCOUNT_REQUIRED`) разрешать `owner`/`admin` добавлять активного пользователя по email, создавать участие и дефолтные настройки уведомлений пары, возвращать `201` с `userId`, `email`, `role`, `createdAt`; `role = owner` и неизвестное значение не принимаются (`400 VALIDATION_ERROR`).

#### Scenario: Добавление участника
- **GIVEN** owner аккаунта и существующий пользователь с email
- **WHEN** `POST /api/accounts/{id}/members` с `{"email":"...","role":"admin"}`
- **THEN** `201`; создано участие с ролью `admin`; созданы дефолтные настройки уведомлений для этого аккаунта
- **Covers:** `tests/Integration/Account/AccountControllerTest::testAddMemberReturnsCreated`, `tests/Application/UseCase/Account/Action/AccountMemberAddUseCaseTest::testAddsMemberByEmail`

#### Scenario: Повторное добавление
- **GIVEN** пользователь уже состоит в аккаунте
- **WHEN** `POST /api/accounts/{id}/members` с его email
- **THEN** `409 ACCOUNT_MEMBER_ALREADY_EXISTS`

#### Scenario: Несуществующий пользователь
- **GIVEN** email не соответствует активному пользователю
- **WHEN** `POST /api/accounts/{id}/members`
- **THEN** `422 USER_NOT_FOUND`; участие не создано

#### Scenario: Ошибки доступа и разбора
- **GIVEN** аккаунт чужой/удалён, пользователь — `member`, `role = owner`/неизвестная роль, невалидный payload
- **WHEN** `POST /api/accounts/{id}/members`
- **THEN** `404 ACCOUNT_NOT_FOUND`, `403 UNAUTHORIZED_ACCOUNT_ACCESS` или `400 VALIDATION_ERROR` соответственно

### Requirement: Удаление участника
The API SHALL по `DELETE /api/accounts/{id}/members/{userId}` (JWT с аккаунтом, иначе `403 ACCOUNT_REQUIRED`) разрешать `owner`/`admin` удалять участника (admin↔admin/себя, не `owner`) с `204`: участие, prefs, refresh-токены и upload-сессии пары удаляются (+`storage.purge`), `lastAccountId` сбрасывается только при совпадении с этим аккаунтом, `task_users` снимаются; данные с `ownerId` остаются.

#### Scenario: Удаление администратором другого администратора
- **GIVEN** admin аккаунта и другой admin-участник
- **WHEN** `DELETE /api/accounts/{id}/members/{userId}`
- **THEN** `204`; участие удалено; данные участника в аккаунте остались
- **Covers:** `tests/Integration/Account/AccountControllerTest::testRemoveAdminMemberReturnsNoContent`, `tests/Application/UseCase/Account/Action/AccountMemberRemoveUseCaseTest::testRemovesAdminMember`

#### Scenario: Удаление admin самого себя
- **GIVEN** admin удаляет себя из аккаунта
- **WHEN** `DELETE /api/accounts/{id}/members/{selfId}`
- **THEN** `204`; участие и технические строки пары удалены; пользователь может работать accountless
- **Covers:** `tests/Application/UseCase/Account/Action/AccountMemberRemoveUseCaseTest::testAllowsAdminSelfRemoval`

#### Scenario: Владельца удалить нельзя
- **GIVEN** цель — владелец аккаунта
- **WHEN** `DELETE /api/accounts/{id}/members/{ownerId}`
- **THEN** `422 ACCOUNT_OWNER_CANNOT_BE_REMOVED`; участие сохранено

#### Scenario: Удалённый участник теряет доступ
- **GIVEN** участник удалён из аккаунта
- **WHEN** он обращается с прежним токеном этого аккаунта
- **THEN** `401 INVALID_CREDENTIALS`; его задачи/ассеты/файлы в аккаунте остаются с его `ownerId`

#### Scenario: Ошибки доступа и отсутствующая цель
- **GIVEN** цель не участник, аккаунт чужой/удалён, пользователь — `member` или нет выбранного аккаунта
- **WHEN** `DELETE /api/accounts/{id}/members/{userId}`
- **THEN** `404 ACCOUNT_MEMBER_NOT_FOUND`/`404 ACCOUNT_NOT_FOUND`, `403 UNAUTHORIZED_ACCOUNT_ACCESS` или `403 ACCOUNT_REQUIRED` соответственно

## Notes

- Реализация: `AccountMemberAddUseCase` проверяет активного пользователя по email и отсутствие участия в PREPARE без локов; `UNIQ_ACCOUNT_USER (account_id, user_id)` остаётся страховкой от дубля — при гонке между проверкой и вставкой возможен `500` вместо `409 ACCOUNT_MEMBER_ALREADY_EXISTS`; гонка с `UserDeleteUseCase` (креды отозваны в момент транзакции) допустима — участие и prefs могут остаться с soft-deleted пользователем. `AccountMemberRemoveUseCase` лочит целевого пользователя `FOR UPDATE` (корень раньше подсущностей, под локом читается и сбрасывается `lastAccountId`).
