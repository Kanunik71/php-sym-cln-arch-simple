# Spec Delta

## MODIFIED Requirements

### Requirement: Устойчивость к сбою записи лога
The API SHALL NOT менять результат консольной команды, код возврата, stdout, разметку `last_error`/lease и обработку остальных интентов outbox из-за сбоя записи в канал `command`.

#### Scenario: Сбой записи в лог на команде
- **GIVEN** запись в канал `command` падает с исключением
- **WHEN** команда логирует `INFO`/`WARNING`-сводку или журналируется завершение её прогона
- **THEN** stdout и код возврата команды совпадают с обычным прогоном без сбоя записи

#### Scenario: Сбой записи в лог в outbox
- **GIVEN** запись в канал `command` падает с исключением
- **WHEN** relay логирует провал доставки интента или потерю аренды
- **THEN** интент помечается failed/processed/dead по обычным правилам, lease освобождается или продлевается по обычным правилам, остальные интенты батча обрабатываются

### Requirement: Сбои доставки outbox в логах
The API SHALL логировать провал доставки каждого интента outbox в канал `command` с полями `intent_id`, `type`, `attempt`, `max_attempts`, `exception`. Если `attempt < max_attempts`, запись SHALL быть `WARNING` (`Outbox intent delivery failed.`), интент получает `last_error` и отложенный `available_at`; при `attempt >= max_attempts` — `ERROR` (`Outbox intent delivery exhausted.`) и терминальное состояние `failed_at`. Остальные интенты батча SHALL обрабатываться как раньше.

#### Scenario: Провал попытки с повтором
- **GIVEN** интент outbox не доставлен и лимит попыток не исчерпан
- **WHEN** relay завершает батч с ошибкой доставки
- **THEN** написана `WARNING`-запись с `intent_id`, `type`, `attempt`, `max_attempts` и `exception`; интент помечен к повтору с задержкой, остальные интенты батча обработаны

#### Scenario: Исчерпание попыток
- **GIVEN** интент outbox не доставлен на последней допустимой попытке
- **WHEN** relay завершает батч с ошибкой доставки
- **THEN** написана `ERROR`-запись `Outbox intent delivery exhausted.` с `intent_id`, `type`, `attempt = max_attempts`, `max_attempts` и `exception`; интент переведён в `failed_at` с `last_error` и больше не выбирается

#### Scenario: Сбой декодирования payload
- **GIVEN** payload интента не декодируется обработчиком своего типа
- **WHEN** relay доставляет батч
- **THEN** это обычный сбой доставки: запись `WARNING`/`ERROR` по номеру попытки с `intent_id`, `type`, `attempt`, `max_attempts`, `exception`; интент повторяется с задержкой и по исчерпании становится `failed_at`; остальные интенты батча обрабатываются

## ADDED Requirements

### Requirement: Лог потери аренды outbox
The API SHALL при потере аренды во время доставки батча писать в канал `command` `WARNING`-запись `Outbox lease lost during batch.` с полями `claim_token`, `intents`, `updated`; остаток батча SHALL NOT доставляться.

#### Scenario: Аренда потеряна между доставками
- **GIVEN** продление аренды обновило меньше строк батча, чем интентов
- **WHEN** relay проверяет продление аренды
- **THEN** написана `WARNING`-запись `Outbox lease lost during batch.` с `claim_token`, `intents`, `updated`; остаток батча не доставлен, уже обработанные интенты отмечены по своим правилам

## REMOVED Requirements

### Requirement: Сбои декодирования payload outbox в логах
**Reason**: декодирование перенесено из claim в доставку через обработчик типа; отдельной ветки декодирования при claim и особой разметки failed больше нет — сбой декодирования логируется как сбой доставки.
**Migration**: поведение покрыто требованием «Сбои доставки outbox в логах» (сценарий «Сбой декодирования payload»); поле лога `kind` заменено на `type`.
