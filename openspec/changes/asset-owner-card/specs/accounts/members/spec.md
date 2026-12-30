# Spec Delta

## MODIFIED Requirements

### Requirement: Удаление участника
The API SHALL по `DELETE /api/accounts/{id}/members/{userId}` (JWT с аккаунтом, иначе `403 ACCOUNT_REQUIRED`) разрешать `owner`/`admin` удалять участника (admin↔admin/себя, не `owner`) с `204`: участие, prefs, refresh-токены и upload-сессии пары удаляются (+`storage.purge`), `lastAccountId` сбрасывается только при совпадении с этим аккаунтом, `task_users` снимаются; данные с прежним владельцем остаются.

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
- **THEN** `401 INVALID_CREDENTIALS`; его задачи/ассеты/файлы в аккаунте остаются с прежним владельцем

#### Scenario: Ошибки доступа и отсутствующая цель
- **GIVEN** цель не участник, аккаунт чужой/удалён, пользователь — `member` или нет выбранного аккаунта
- **WHEN** `DELETE /api/accounts/{id}/members/{userId}`
- **THEN** `404 ACCOUNT_MEMBER_NOT_FOUND`/`404 ACCOUNT_NOT_FOUND`, `403 UNAUTHORIZED_ACCOUNT_ACCESS` или `403 ACCOUNT_REQUIRED` соответственно
