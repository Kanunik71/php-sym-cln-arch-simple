# Users Get Specification

## Purpose

Чтение профиля одного пользователя по его идентификатору: `GET /api/users/{id}` отдаёт JSON-объект профиля (состав — в требовании «Состав профиля в ответе» в [users](../spec.md)).

## Requirements

### Requirement: Чтение профиля пользователя
The API SHALL для аутентифицированного пользователя с контекстом текущего аккаунта (см. [auth](../../auth/spec.md)) возвращать на `GET /api/users/{id}` `200` с профилем пользователя, только если он участник текущего аккаунта; иначе и для несуществующего id — `404 USER_NOT_FOUND`.

#### Scenario: Чтение профиля
- **GIVEN** пользователь аутентифицирован, запрошенный пользователь — участник текущего аккаунта
- **WHEN** `GET /api/users/{id}` существующего пользователя
- **THEN** `200` с JSON-объектом профиля; состав полей — в [users](../spec.md)
- **Covers:** `tests/Integration/User/UserControllerTest::testGetUserReturnsOk`, `tests/Application/UseCase/User/Query/UserQueryUseCaseTest::testReturnsMappedUser`, `testReturnsAnotherUser`

#### Scenario: Пользователь вне текущего аккаунта
- **GIVEN** запрошенный пользователь не состоит в текущем аккаунте
- **WHEN** `GET /api/users/{id}`
- **THEN** `404` с `codeId = USER_NOT_FOUND`

#### Scenario: Неизвестный пользователь
- **GIVEN** пользователь аутентифицирован
- **WHEN** `GET /api/users/{id}` с несуществующим идентификатором
- **THEN** `404` с `codeId = USER_NOT_FOUND`
- **Covers:** `tests/Integration/User/UserControllerTest::testGetUnknownUserReturnsNotFound`, `tests/Application/UseCase/User/Query/UserQueryUseCaseTest::testThrowsWhenUserNotFound`

## Notes

- Чтение доступно пользователю с контекстом текущего аккаунта только для участников этого аккаунта; ограничение self действует только на запись — см. [update](../update/spec.md) и [delete](../delete/spec.md).
- Поведение при невалидном идентификаторе в пути — в требовании «Идентификатор в пути» в [errors](../../errors/spec.md).
