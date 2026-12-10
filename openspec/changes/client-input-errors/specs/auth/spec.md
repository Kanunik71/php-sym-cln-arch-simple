# Spec Delta

## MODIFIED Requirements

### Requirement: Политика пароля

The API SHALL требовать пароль длиной 6–72 байта (непустой; пробелы по краям сохраняются) при регистрации и при смене пароля, иначе `422`, `codeId = VALIDATION_ERROR`.

#### Scenario: Слишком короткий пароль

- **GIVEN** пароль короче 6 байт
- **WHEN** регистрация или смена пароля
- **THEN** `422`, `codeId = VALIDATION_ERROR`
- **Covers:** `testRegisterRejectsShortPassword`, `testUpdateRejectsShortPassword`

#### Scenario: Слишком длинный пароль

- **GIVEN** пароль длиннее 72 байт
- **WHEN** регистрация или смена пароля
- **THEN** `422`, `codeId = VALIDATION_ERROR`
