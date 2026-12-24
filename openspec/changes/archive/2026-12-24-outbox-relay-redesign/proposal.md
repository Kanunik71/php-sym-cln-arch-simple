# Proposal

**Задача**: Паттерн outbox. «Надо переосмыслить это. Думаешь хорошо мы архитектурно организовали работу с outbox?» Классический outbox — для ACID-атомарности внешних действий (RabbitMQ, 3rd-party интеграции, AWS); воркеры могут жить на других кластерах и обрабатывать тысячи сообщений по типу. Договорено: делать сразу всё — generic-контракт `type + payload`, стабильные типы и JSON без PHP-классов, dispatcher + handlers, разделение портов, `claim_token`, продление lease, failed/dead, экспоненциальный backoff + jitter, миграция, спеки/AGENTS/тесты; воркер по типам — на будущее.

## Why

Текущая механика relay (транзакционная запись, claim по lease, доставка вне транзакции, at-least-once) сделана правильно, но границы вокруг неё — нет: use case relay знает каждый конкретный канал доставки (`match` по `OutboxKindEnum`, зависимости от `MessageBusInterface` и `FileStorageInterface`), модель интента — tagged union с nullable-полями, Application-порт и enum перечисляют инфраструктурные каналы, у исчерпавших попытки строк нет терминального состояния (они навсегда остаются pending и никогда не чистятся), а один lease на батч не продлевается. Новый эффект сейчас требует правки ядра outbox в 8+ файлах, а строка outbox хранит имена PHP-классов, то есть не является нейтральным контрактом для внешних воркеров.

## What Changes

- Строка outbox — generic-контракт: `type` (стабильное имя контракта) + JSON `payload` полей без PHP-классов; явный codec `класс ↔ type` с encode/decode; legacy-строки конвертируются миграцией.
- `OutboxRelayUseCase` — только механика: зависит от порта-диспетчера `deliver(OutboxIntentModel)`, не знает каналов. Доставка — `Infrastructure/Outbox`: `OutboxDispatcher` (registry `type → handler`) и handler'ы `DispatchMessageOutboxHandler`, `StoragePurgeOutboxHandler`.
- **BREAKING** (внутренний контракт строки и логов): колонка `kind` → `type`, payload сообщений — поля контракта вместо `{class, data}`, поле лога `kind` → `type`.
- Модель интента — `{id, type, payload, attempts}` без nullable-полей; `OutboxKindEnum` удаляется из Application; порты разделяются: writer (продюсеры), relay-репозиторий (воркер), диспетчер; один Doctrine-адаптер реализует writer и relay-репозиторий.
- Lease: fencing-токен `claim_token` вместо сравнения времени; продление lease между доставками интентов; при потере lease остаток батча не доставляется и не перезаписывает чужие claim'ы.
- Retry: экспоненциальная задержка с потолком и jitter; последняя неудачная попытка переводит интент в терминальное состояние `failed_at` (dead) с `last_error`; исчерпанные строки (включая накопленные до обновления) помечаются dead воркером; dead строки не выбираются, не засоряют pending-индекс и удаляются батчами по отдельному retention.
- Конфиг: `retry_base_delay_seconds`, `retry_multiplier`, `retry_max_delay_seconds`, `dead_retention_hours` вместо `retry_delay_seconds`.
- **Вне scope:** claim/воркер по типам (`type IN (...)`, env-набор типов, type-leading индекс), отдельная dead-letter очередь/UI, ручной requeue, воркеры на других языках. Схема (`type` отдельной колонкой) готова к этому будущему change.

## Capabilities

### New Capabilities

<!-- нет -->

### Modified Capabilities

- `async`: Transactional outbox — generic `type + payload`, доставка через диспетчер/handler'ы, lease-токен и продление, backoff, терминальное dead-состояние и очистка.
- `console-observability`: логи сбоев outbox — поле `kind` → `type`; сбой декодирования payload становится обычным сбоем доставки (retry → dead) вместо особой ветки при claim; лог потери аренды; формулировки исчерпания попыток под `failed_at`.
- `files/cleanup`: тип outbox-эффекта очистки storage в требовании и сценарии — `storage.purge` вместо `storage_purge`.

## Impact

Затронуты `api/src/Application/UseCase/Outbox`, `Model/Outbox`, `Port/Outbox`, `Enum/Outbox` (удаление); `api/src/Infrastructure/Outbox` (новый слой: диспетчер, handler'ы, codec), Doctrine-репозиторий/маппер/сущность outbox, `config/services.yaml` и параметры `app.outbox.*`; `api/src/Shared/Utils/JitterUtils.php`; новая миграция БД (переименование/конвертация данных, `claim_token`, `failed_at`, индексы). HTTP-контракт и сообщения RabbitMQ на проводе не меняются. Обновляются `openspec/specs/async/spec.md`, `openspec/specs/console-observability/spec.md`, `openspec/specs/files/cleanup/spec.md` (и Notes доменов), `api/AGENTS.md`, `api/src/Application/AGENTS.md`, `api/src/Infrastructure/AGENTS.md`, `api/tests/AGENTS.md`; тесты outbox. Безопасность не затрагивается.
