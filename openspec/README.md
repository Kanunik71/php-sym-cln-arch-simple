# OpenSpec — документация спецификаций

Индекс документации проекта `cln-arch-sym-simple`. Спецификации поведения
системы живут в [`specs/`](specs/), правила генерации артефактов — в
[`config.yaml`](config.yaml).

Этот файл — навигация и справочные карты, а не спека: он не описывает
поведение API и не содержит требований.

## Карта доменов

| Домен | Что внутри | Подразделы (use-case'ы) |
|--------|------------|--------------------------|
| [auth](specs/auth/spec.md) | регистрация, логин, refresh, logout, смена аккаунта | [register](specs/auth/register/spec.md), [login](specs/auth/login/spec.md), [refresh](specs/auth/refresh/spec.md), [logout](specs/auth/logout/spec.md), [switch-account](specs/auth/switch-account/spec.md), [cleanup](specs/auth/cleanup/spec.md) |
| [accounts](specs/accounts/spec.md) | аккаунты, участники и роли | [list](specs/accounts/list/spec.md), [create](specs/accounts/create/spec.md), [update](specs/accounts/update/spec.md), [delete](specs/accounts/delete/spec.md), [members](specs/accounts/members/spec.md) |
| [users](specs/users/spec.md) | профиль, поиск, аватар | [list](specs/users/list/spec.md), [get](specs/users/get/spec.md), [query](specs/users/query/spec.md), [query-meta](specs/users/query-meta/spec.md), [update](specs/users/update/spec.md), [delete](specs/users/delete/spec.md) |
| [tasks](specs/tasks/spec.md) | задачи, подзадачи, статусы, участники | [create](specs/tasks/create/spec.md), [status](specs/tasks/status/spec.md), [access](specs/tasks/access/spec.md), [list](specs/tasks/list/spec.md), [delete](specs/tasks/delete/spec.md), [recalculation](specs/tasks/recalculation/spec.md) |
| [task-groups](specs/task-groups/spec.md) | группы задач, пересчёт статусов | [create](specs/task-groups/create/spec.md), [status](specs/task-groups/status/spec.md), [bind](specs/task-groups/bind/spec.md), [access](specs/task-groups/access/spec.md), [summary](specs/task-groups/summary/spec.md), [delete](specs/task-groups/delete/spec.md), [recalculate](specs/task-groups/recalculate/spec.md) |
| [assets](specs/assets/spec.md) | ассеты, изображения, привязка к задачам | [create](specs/assets/create/spec.md), [images](specs/assets/images/spec.md), [progress](specs/assets/progress/spec.md), [view](specs/assets/view/spec.md), [binding](specs/assets/binding/spec.md), [update](specs/assets/update/spec.md) |
| [files](specs/files/spec.md) | загрузка, скачивание, привязки и очистка upload-кандидатов | [upload](specs/files/upload/spec.md), [download](specs/files/download/spec.md), [cleanup](specs/files/cleanup/spec.md) |
| [notifications](specs/notifications/spec.md) | настройки и отправка | [preferences](specs/notifications/preferences/spec.md), [delivery](specs/notifications/delivery/spec.md) |

Сквозные (single-file, без подразделов):

| Capability | Что внутри |
|------------|------------|
| [wire](specs/wire/spec.md) | формат идентификаторов (UUID v7) и дат (ATOM) в контракте |
| [errors](specs/errors/spec.md) | конверт `{error, codeId}`, fallback-маппинг, невалидный JSON и UUID в path |
| [query](specs/query/spec.md) | пагинация, сортировка, фильтры, конверт `{items, total, page, perPage}` |
| [async](specs/async/spec.md) | RabbitMQ, retry и `failed`, планировщик |
| [transactions](specs/transactions/spec.md) | повтор юнита работы при retryable-конфликтах БД, классификация ошибок, исчерпание попыток |
| [console-observability](specs/console-observability/spec.md) | канал логов консольных команд, событие завершения, сводки фоновых задач, сбои outbox |

## Схема данных (обзор)

`accounts` ──< `account_users` >── `users` (роли `owner|admin|member`, unique
`account_id`+`user_id`); `users.last_account_id` — выбранный аккаунт (nullable,
без FK); `accounts.owner_id` — владелец.
Account-scoped сущности (`tasks`, `task_groups`, `assets`, `file_uploads`,
`refresh_tokens` с nullable `account_id`, `user_notification_preferences` unique
`(user_id, account_id)`) принадлежат аккаунту; `files` — нейтральный
owner-scoped S3-объект без `account_id` и `status`, область определяется
сущностью-целью привязки.

`users` >──< `tasks` (`task_users`, unique `task_id`+`user_id`);
`users` >── `files` (`users.avatar_file_id`, обычная ссылка на файл);
`tasks` ──< `tasks` (parent);
`tasks` >──< `assets` (`asset_task`) и >──< `task_groups` (`task_group_task`);
`assets` >──< `files` (`asset_file`, position).

Таблицы: `accounts`, `account_users`, `users`, `files`, `file_uploads`, `assets`,
`asset_file`, `asset_task`, `tasks`, `task_users`, `task_groups`,
`task_group_task`, `user_notification_preferences`, `refresh_tokens`,
`outbox_messages`. Внешних ключей и каскадов БД нет: ссылки поддерживаются
Application явно (удаление/обнуление в lifecycle и use case'ах, soft delete),
временных сирот при гонках чинит `app:orphans:cleanup` (контракт —
`data-integrity`), а физическую чистку soft-deleted по retention выполняет
`app:data:cleanup-deleted` (`DELETED_RETENTION_DAYS`, по умолчанию 30 дней).
Полные колонки — единая миграция `api/migrations/Version20261227090000.php`.
Docker `php` при `AUTO_MIGRATE=1` выполняет миграции при старте; worker — `AUTO_MIGRATE=0`.

## Аккаунты, доступ и файлы

- **Account context**: JWT содержит nullable `accountId` и роли `["ROLE_USER"]`
  (accountless) или `["ROLE_USER","ROLE_ACCOUNT"]` (выбранный аккаунт).
  Account-scoped маршруты требуют `ROLE_ACCOUNT`; без аккаунта — `403 ACCOUNT_REQUIRED`.
  Без выбранного аккаунта доступны публичный auth (`register`/`login`/`refresh`/`logout`),
  подписанные download/PUT upload, `GET/POST /api/accounts` и
  `POST /api/auth/switch-account`.
- **Проверка на каждом запросе**: непустой `accountId` JWT должен быть активным
  аккаунтом, где пользователь — участник, и совпадать с `lastAccountId`; иначе
  `401 INVALID_CREDENTIALS`. Accountless-токен не проверяет `lastAccountId`.
- **Account-scope данных**: UseCase/порты account-scoped домена получают
  `$accountId`; lookup/мутации/локи — по `(id, accountId)` (чужой/удалённый
  ресурс — `404`), ссылки из тела на ресурс другого аккаунта — `422`.
  Пользовательские list/search/get возвращают только участников текущего аккаунта.
- **Файлы**: `files` хранит `owner_id` и метаданные S3-объекта (без `account_id` и
  `status`); привязки живут в отдельных типизированных таблицах/колонках
  (`asset_file`, `users.avatar_file_id`). Привязать можно только свой активный
  файл; один файл MAY быть привязан к нескольким сущностям (включая аватар и
  ассет). «Временный» кандидат — `Completed` upload-сессия до TTL; очистка —
  `app:files:cleanup-uploads`.
- **Удаление и retention**: `accounts`, `users`, `tasks`, `task_groups`, `assets`,
  `files` — soft delete (`deleted_at`); технические строки (участия, prefs,
  refresh-токены, `task_users`, join-таблицы, upload-сессии с `storage.purge`)
  чистятся сразу. Физическая чистка и `storage.purge` — командой
  `app:data:cleanup-deleted` по retention; удаление аккаунта не трогает
  файлы-аватары, на которые ссылаются пользователи.

## Окружение

- docker-compose: nginx 8080→80, php (build), postgres :5432, redis :6380,
  rabbitmq :5673/:15673; `messenger-worker` — профиль `workers`.
- Env: `APP_SECRET`, `JWT_SECRET`, `DATABASE_URL`, `REDIS_URL`,
  `MESSENGER_TRANSPORT_DSN`, `MESSENGER_FAILURE_TRANSPORT_DSN`, `MAILER_FROM`,
  `SCHEDULER_*_CRON` (включая `SCHEDULER_DELETED_CLEANUP_CRON`),
  `DELETED_RETENTION_DAYS`.
- Команды: `app:data:cleanup-deleted` (retention soft-deleted, `Purged N record(s).`),
  `app:orphans:cleanup`, `app:files:cleanup-uploads`,
  `app:auth:cleanup-refresh-tokens`, `app:outbox:relay`,
  `app:task-groups:recalculate <id> --account-id=<uuid>`.
- Кэш: Redis (`REDIS_URL`) в prod, array-кэш в тестах. Мьютекс пересчёта групп —
  `symfony/lock` поверх Redis, `in-memory` в тестах; ключи — в
  [task-groups](specs/task-groups/spec.md) → Notes.

## Глоссарий

- **Account** — аккаунт с владельцем и участниками (`owner|admin|member`).
- **Accountless** — пользователь/токен без выбранного аккаунта (`accountId = null`).
- **Task** — задача, может иметь `parentId` (подзадача).
- **Task user** — участник `task_users` со своим статусом.
- **Task group** — статус вычисляется по составу группы.
- **Asset** — объект с ценой и типом, связан с задачами и файлами.
- **File** — owner-scoped S3-объект с метаданными; привязки хранятся отдельно.
- **Preference** — настройка уведомлений по типу для пары пользователь+аккаунт.
- **Transactional type** — обязательное уведомление.
- **Recalculation mutex** — `symfony/lock`-мьютекс от параллельного пересчёта одного scope.
- **Retention** — окно хранения soft-deleted перед физической чисткой (`DELETED_RETENTION_DAYS`).

## Асинхронность (обзор)

- `TaskCreatedEvent` (`accountId`) — только лог.
- `TaskGroupRecalculationByTaskRequestedEvent` (`accountId`) — пересчёт групп задачи.
- `TaskGroupRecalculationByGroupIdsRequestedEvent` (`accountId`) — пересчёт указанных групп.
- `FileDetachedEvent` (`fileId`) — soft delete неиспользуемого файла.
- `StoragePurgeEvent` (`storageKey`) — удаление объекта из storage (в т.ч. отложенно после retention).
- `UserRegisteredEvent` (`accountId` nullable) — email.
- `UserUpdatedEvent` (`accountId`) — email/SMS по настройке пары пользователь+аккаунт.

Детали реализации поведения — в `## Notes` соответствующих спек;
непокрытые тестами ветви — в секции `## Покрытие тестами`.

## Источник истины и архитектура

- Спеки в `openspec/specs/` описывают **фактическое поведение** кода (`api/src`)
  и тестов (`api/tests`) — это источник истины о текущем поведении системы.
- `api/AGENTS.md` (+ `api/src/Application/AGENTS.md`,
  `api/src/Infrastructure/AGENTS.md`, `api/tests/AGENTS.md`) описывают
  **текущие архитектурные соглашения**: слои, именование, вход/выход use case'ов.
  Они используются при проектировании изменений, а не как описание поведения.
- Changes в `openspec/changes/` (создаются по процессу OpenSpec при работе над
  новой задачей: proposal → specs → design → tasks) описывают будущие изменения
  (дельты ADDED/MODIFIED/REMOVED); завершённые дельты переносятся в `specs/`, а
  каталог change удаляется.
- Расхождения фактического поведения с задокументированным контрактом
  фиксируются в `## Notes` спек и при необходимости становятся отдельными changes.
- Этот README — индекс и справочные карты (домены, схема, глоссарий);
  он не является capability-спекой и не участвует в процессе дельт.

## Поток работы над change

Канон потока — **этот раздел**. Корневой [`README.md`](../README.md) («Поток») —
DoD и установка OpenSpec. Пошаговые скиллы проекта:

| Шаг | Скилл |
|-----|--------|
| plan (только высокий риск) | [`custom-analyse`](../.agents/skills/custom-analyse/SKILL.md) |
| verify и завершение | [`custom-verify`](../.agents/skills/custom-verify/SKILL.md) |

Остальные шаги — `openspec-*` (propose, apply, update-change, archive) и
оркестратор в основной сессии (ветка, код, проверки). `openspec-verify-change`
остаётся доступным ручным скиллом, в потоке не обязателен.

### Риск change

Строка `**Риск**: высокий | обычный` в `proposal.md` определяет объём проверок.
Высокий риск, если затронуто хоть что-то из:

- миграции БД / изменение схемы;
- безопасность, доступы, аутентификация;
- async / outbox / очереди / локи / конкурентность;
- ломающее изменение публичного контракта;
- целостность данных, фоновая очистка;
- крупный кросс-слойный change.

Сомнение → высокий. Строки нет (старый change) — оркестратор определяет риск по
этим критериям и вписывает её в `proposal.md`.

### Легенда на диаграмме

| Подпись | Кто |
|---------|-----|
| Человек | Запуск propose, СТОП на плане, финальный осмотр, archive, коммиты |
| Оркестратор | Основная сессия: код, ветка, проверки, вызов скиллов и субагентов |
| Субагент | Роли из `.agents/roles/` (отдельное прохождение / изолированная сессия) |
| Скилл | `openspec-propose`, `openspec-apply-change`, `openspec-update-change`, `openspec-archive-change` |

Субагент **не** пишет прод-код (кроме `CriticProbe*` у critic). `reviewer`
проверяет конвенции `AGENTS.md` и дельты спек; `critic` (только высокий риск) —
решает ли change задачу и покрыты ли AC; `analyst` (только высокий риск) —
сверяет план с задачей до реализации.

### Диаграмма

```mermaid
flowchart TD
  H1["Человек: @openspec-propose"]
  S1["Скилл: openspec-propose"]
  H1 --> S1

  R{"Риск: высокий?"}
  S1 --> R

  SA["Субагент: analyst"]
  U2["Скилл: openspec-update-change"]
  H2["Человек: СТОП утвердить план"]
  R -->|да| SA --> H2
  H2 -->|правки плана| U2 --> SA
  R -->|нет| H2

  H2 -->|план ок| BR["Оркестратор: ветка feat/slug"]
  BR --> AP["Скилл apply + оркестратор пишет код"]
  AP --> T1["Проверки: cs-check, phpstan, phpunit, ArchitectureTest"]

  RV["Субагент: reviewer"]
  T1 --> RV
  RD{"Замечания?"}
  RV --> RD
  RD -->|код| FX["Оркестратор: правка кода"]
  FX --> T1
  RD -->|план| SA
  RD -->|нет, высокий риск| CR["Субагент: critic (≤ 2 раунда)"]
  CD{"Замечания?"}
  CR --> CD
  CD -->|код| FX
  CD -->|план| SA
  RD -->|нет, обычный риск| VM["Оркестратор: verification.md"]
  CD -->|нет| VM

  H6["Человек: финальный осмотр"]
  H7["Человек: архивировать?"]
  AR["Скилл: openspec-archive-change"]
  VM --> H6 --> H7 --> AR
```

### Нумерация шагов

1. **propose** — человек; скилл создаёт `proposal` (со строкой `**Риск**`), дельты
   `specs/`, `design`, `tasks`.
2. **custom-analyse** — только `**Риск**: высокий`: `@custom-analyse` → субагент
   analyst → СТОП → `openspec-update-change` при правках плана. Обычный риск:
   план утверждает человек после propose, analyst не запускается.
3. **ветка** `feat/<slug>` — оркестратор после согласия.
4. **apply** — `openspec-apply-change`, код пишет оркестратор.
5. **custom-verify** — `@custom-verify`:
   - проверки в оркестраторе: `cs-check`, `phpstan`, `phpunit`, `ArchitectureTest`;
   - `reviewer` (субагент) — все change;
   - `critic` (субагент, ≤ 2 раунда) — только высокий риск;
   - заполняется `verification.md`.
6. **корректировки** — правка кода → снова проверки; проблема в плане → снова
   шаг 2 (высокий риск) или правка артефактов и заново apply. После двух
   `NEEDS_WORK` подряд от reviewer/critic — СТОП и решение человека.
7. **финальное ревью** — человек; не заменяет зелёный прогон проверок.
8. **archive** — после заполненного `verification.md` и согласия человека.

**Инвариант:** любая правка кода после прогона → проверки заново; прогон до правки
не считается доказательством (`verification.md` хранит хеш дерева).

### Субагенты

Канон ролей — `.agents/roles/` (`analyst`, `reviewer`, `critic`).

1. Субагентом, если инструмент умеет — изоляция важна для `reviewer` и `critic`.
2. Иначе — отдельное прохождение по канону; в `verification.md` — `inline`.
3. `analyst`, `reviewer` — только чтение; `critic` — только новые `CriticProbe*`.
   Права — в адаптере (OpenCode: `.opencode/agents/`).
