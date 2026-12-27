# Spec Delta

## ADDED Requirements

### Requirement: Логирование очистки сирот

The API SHALL логировать `app:orphans:cleanup` в канал `command`: при `repaired > 0` — `INFO` с полями `command` и `repaired`; при `repaired = 0` `INFO`-сводка SHALL NOT писаться.

#### Scenario: Очистка сирот выполнила работу

- **GIVEN** в БД есть сиротские ссылки или агрегаты
- **WHEN** выполняется `app:orphans:cleanup`
- **THEN** написана `INFO`-запись с `command = app:orphans:cleanup` и `repaired > 0`

#### Scenario: Пустой прогон очистки сирот

- **GIVEN** сирот нет
- **WHEN** выполняется `app:orphans:cleanup`
- **THEN** `INFO`-сводка не пишется; остаётся только `DEBUG`-событие завершения прогона
