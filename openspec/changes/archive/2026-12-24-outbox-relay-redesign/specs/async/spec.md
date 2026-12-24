# Spec Delta

## MODIFIED Requirements

### Requirement: Transactional outbox
The API SHALL записывать побочные эффекты после commit (доменные события и удаление объектов storage) в `outbox_messages` в той же транзакции, что и изменение агрегата; пакет интентов из одного вызова пишется одним `INSERT` без разбиения на чанки. Строки читает только воркер `app:outbox:relay` (раз в секунду): короткая транзакция захватывает батч lease-арендой (`attempts = attempts + 1`, `FOR UPDATE SKIP LOCKED`), доставка идёт вне транзакции, результат пишется другой короткой транзакцией. Доставка at-least-once; id интента — ключ идемпотентности (AMQP `message_id`); между батчами — jitter.

#### Scenario: Сбой доставки после commit
- **GIVEN** агрегат сохранён и интент записан в outbox
- **WHEN** доставка (broker или storage) падает
- **THEN** изменение агрегата остаётся в БД; интент получает `last_error` и отложенный `available_at` и доставляется повтором воркера

#### Scenario: Откат транзакции
- **GIVEN** интент записан внутри транзакции
- **WHEN** транзакция откатывается
- **THEN** интент не сохраняется и не доставляется

## ADDED Requirements

### Requirement: Контракт записи outbox-эффекта
The API SHALL хранить интент как `type` — стабильный строковый идентификатор контракта — и `payload` — JSON-объект полей эффекта; тип не зависит от имён классов, а payload не содержит имени класса. Типы: `task.created`, `file.detached`, `task_group.recalculation_by_task_requested`, `task_group.recalculation_by_group_ids_requested`, `user.registered`, `user.updated`, `storage.purge`.

#### Scenario: Событие записано с типом контракта
- **GIVEN** use case пишет `UserUpdatedEvent` в outbox
- **WHEN** транзакция закоммичена
- **THEN** в строке `type = user.updated`, payload — JSON-объект с полем `userId`, без имени класса

#### Scenario: Очистка storage записана с типом контракта
- **GIVEN** удаление файла пишет интент очистки storage
- **WHEN** транзакция закоммичена
- **THEN** строка имеет `type = storage.purge`, payload — JSON-объект с полем `storageKey`

#### Scenario: Legacy-строки конвертированы миграцией
- **GIVEN** до миграции в таблице есть строки с `kind` и payload `{class, data}`
- **WHEN** миграция применена
- **THEN** интенты имеют `type`/`payload` нового контракта и доставляются с прежним эффектом, включая прежнее имя класса `FileReleasedEvent` → `file.detached`

#### Scenario: Битый legacy payload при миграции
- **GIVEN** до миграции есть `dispatch_message` с невалидным JSON, без объекта `data` или с неизвестным `class`
- **WHEN** миграция применена
- **THEN** строка получает `type = legacy.malformed`, `failed_at` и `last_error`, payload не конвертируется, миграция не падает

### Requirement: Экспоненциальная задержка повтора
The API SHALL откладывать повтор неудачной доставки: `base = min(retry_max_delay_seconds, retry_base_delay_seconds × retry_multiplier^(attempts − 1))`, `delay = min(retry_max_delay_seconds, base + jitter 0..10 % от base)`; `available_at = now + delay`. Параметры — `app.outbox.retry_base_delay_seconds`, `app.outbox.retry_multiplier`, `app.outbox.retry_max_delay_seconds`. `available_at` в будущем запрещает выборку интента до его наступления.

#### Scenario: Растущая задержка
- **GIVEN** батч с падающей доставкой
- **WHEN** relay фиксирует провалы попыток 1 и 2
- **THEN** `available_at` растёт по формуле с учётом jitter; до его наступления интент не выбирается

#### Scenario: Потолок задержки
- **GIVEN** расчётная задержка превышает `retry_max_delay_seconds`
- **WHEN** relay фиксирует провал
- **THEN** итоговая задержка (включая jitter) не превышает `retry_max_delay_seconds`

### Requirement: Терминальное состояние исчерпанного интента
The API SHALL переводить интент в терминальное состояние `failed_at` с `last_error`, когда исчерпан `app.outbox.max_attempts`; терминальный интент больше не выбирается и не попадает в pending-выборку. Терминальные и обработанные строки старше своего retention (`app.outbox.dead_retention_hours`, `app.outbox.retention_hours`) удаляются батчами по `app.outbox.cleanup_batch_size`.

#### Scenario: Исчерпание попыток
- **GIVEN** интент не доставлен на последней допустимой попытке
- **WHEN** relay фиксирует результат батча
- **THEN** строка получает `failed_at` и `last_error` в той же транзакции результата, больше не выбирается и не мешает выборке следующих батчей

#### Scenario: Очистка терминальных строк
- **GIVEN** есть терминальный интент с `failed_at` старше `dead_retention_hours` и обработанный старше `retention_hours`
- **WHEN** воркер запускает очистку
- **THEN** обе строки удалены батчами; более свежие и pending строки не тронуты

#### Scenario: Неизвестный тип
- **GIVEN** строка с `type`, для которого нет обработчика
- **WHEN** relay доставляет батч
- **THEN** это сбой доставки: интент получает `last_error` и отложенный `available_at`, ретраится до `max_attempts` и затем становится терминальным `failed_at`; остальные интенты батча обрабатываются

#### Scenario: Оставшиеся исчерпанные строки
- **GIVEN** незахваченная или с истёкшей арендой pending-строка с `attempts >= max_attempts` (накопленная до обновления или не отмеченная dead)
- **WHEN** relay запускается
- **THEN** она получает `failed_at` и `last_error` и не остаётся в pending-выборке; активно арендованная строка не помечается

### Requirement: Аренда с токеном и её продление
The API SHALL выдавать захваченному батчу токен владения `claim_token`; продление аренды и отметки результата (`processed`, `failed`, `dead`) применяются только при совпадении токена. Между доставками интентов воркер продлевает аренду, если прошло не меньше половины `app.outbox.lease_seconds`; одиночная доставка должна укладываться в `lease_seconds`. Потерявший аренду воркер не доставляет остаток батча и не перезаписывает чужие отметки.

#### Scenario: Продление аренды на долгом батче
- **GIVEN** доставка интентов батча в сумме длится дольше половины `lease_seconds`
- **WHEN** перед очередной доставкой прошло не меньше половины срока аренды
- **THEN** `claimed_until` интентов батча продлена новым сроком, и параллельный проход не может их захватить

#### Scenario: Истёкшая аренда переподхватывается
- **GIVEN** воркер упал после захвата батча
- **WHEN** lease истёк
- **THEN** следующий проход захватывает интенты с новым токеном

#### Scenario: Потеря аренды старым воркером
- **GIVEN** аренда истекла, и часть или все интенты батча захвачены другим воркером с новым токеном
- **WHEN** прежний воркер продлевает аренду (обновлено меньше строк, чем интентов батча) или пытается отметить результат
- **THEN** продление и отметки для перехваченных строк не применяются, остаток батча не доставляется, чужие отметки не перезаписываются
