# cln-arch-sym-simple

Локальный монорепозиторий. В корне три каталога:

| Каталог | Назначение |
|---------|-----------|
| [`api/`](api/README.md) | Основной Symfony API (PostgreSQL, JWT, бизнес-логика) |
| [`docker/`](docker/README.md) | Docker Compose для локальной разработки (nginx, PHP, база, воркеры) |
| [`openspec/`](openspec/README.md) | Спеки, changes и процесс Spec-Driven Development |

## Быстрый старт

С нуля, одной командой (Windows, PowerShell 5.1+):

```powershell
.\build.ps1
# или двойным кликом по build.cmd
```

Скрипт проверяет git и Docker, включает git-хуки, ставит PHP-зависимости на
хосте (если есть `php` + `composer`) и поднимает стек:
`docker compose up -d --wait`. Образ php собирается автоматически, если его
нет, а entrypoint контейнера сам выполняет `composer install` и миграции.

Флаги: `-WithWorkers` (поднять messenger-worker), `-Build` (пересобрать
образы), `-SkipComposer` (не ставить зависимости на хосте),
`-TimeoutSeconds <сек>` (ожидание готовности, по умолчанию 600).

После запуска API — <http://localhost:8080> (проверка: `GET /api/assets`
отвечает 401 без токена), RabbitMQ UI — <http://localhost:15673>.

## Разработка по SDD (OpenSpec)

Проект использует [OpenSpec](https://openspec.dev) — Spec-Driven Development:
сначала согласуем план (proposal → specs `deltas` → design → tasks), затем
пишем код, после — архивируем change с обновлением main-спек.

```
openspec/changes/<change-id>/proposal.md + specs/ + design.md + tasks.md → код → archive
```

Итоговое поведение системы — в `openspec/specs/` (источник истины).
Карта доменов, связи схемы данных и глоссарий — в
[`openspec/README.md`](openspec/README.md).

Спеки пишутся на русском; структурные заголовки (`## Purpose`,
`### Requirement:`, `#### Scenario:`, GIVEN/WHEN/THEN) и ключевые слова
SHALL/MUST — на английском.

Архитектурные правила (конституция) — в [`api/AGENTS.md`](api/AGENTS.md) и
вложенных файлах (`api/src/Application/AGENTS.md`,
`api/src/Infrastructure/AGENTS.md`, `api/tests/AGENTS.md`). Спеки не
дублируют правила, а ссылаются на разделы. Расхождения фактического
поведения с задокументированным контрактом фиксируются в `## Notes` спек.

### Структура

```
openspec/
├── config.yaml      # контекст проекта и правила для артефактов
├── README.md        # индекс: карта доменов, схема данных, глоссарий
├── schemas/         # workflow-схема проекта (fork`spec-driven` → cln-flow)
│   └── cln-flow/    #   schema.yaml + templates/*.md — правим здесь
├── specs/           # источник истины: как система работает СЕЙЧАС
│   ├── auth/ users/ tasks/ task-groups/ assets/ files/
│   ├── notifications/ wire/ errors/ query/ async/   (spec.md в каждой)
└── changes/         # изменения в работе + archive/ (история)
```

Change называется `<slug>` в kebab-case (`avatar-replace`): CLI отвергает заглавные
буквы, а номер задачи в имя не переносится даже когда он упомянут в запросе.
Первая строка `proposal.md` под заголовком — `**Задача**: <текст запроса>`, из неё
берутся критерии приёмки. Трекер опционален: если работа ведётся по задаче
WorkHub, она добавляется второй строкой `**Трекер**: <id> — <ссылка>`, и именно
наличие этой строки (а не имя change) определяет, ходят ли шаги flow в трекер.

### Когда нужен change

Change (папка в `openspec/changes/`) обязателен для:

- новой фичи или use case;
- изменения публичного контракта (HTTP/CLI, wire-Model);
- миграции БД или изменения схемы;
- async / очередей / scheduler / кэша;
- изменений в безопасности и доступах.

Для мелких правок (опечатка, локальный рефакторинг без изменения поведения)
change не нужен.

Задача в трекере для change **не обязательна**: требование живёт в тексте
`**Задача**` внутри `proposal.md`, а не в номере. Если работы нет в трекере —
propose запускают просто текстом, `**Трекер**` не заводится, и шаги flow,
которые ходят в API трекера, молча не выполняются. Обратное верно тоже: ссылка
на work package в тексте — единственный способ подключить трекер, номер в имени
change ничего не значит.

**До выхода в продакшен** допускается вносить изменения в код и сразу
обновлять `openspec/specs/` без change — внешних потребителей контракта
нет, риск несовместимости отсутствует. С появлением продакшена это правило
перестаёт действовать: изменения публичного контракта снова идут через
propose → apply → archive.

### Поток

Полная **диаграмма**, критерии риска, легенда (человек / оркестратор / субагент /
скилл) и нумерация — в [`openspec/README.md`](openspec/README.md) («Поток работы
над change»). Скиллы шагов — **`custom-analyse`** (только высокий риск) и
**`custom-verify`**. Объём проверок задаёт строка `**Риск**: высокий | обычный` в
`proposal.md`.

Кратко:

1. **propose** — человек: `@openspec-propose`; артефакты change в `openspec/changes/<slug>/`, в `proposal.md` строка `**Риск**`.
2. **custom-analyse** — только при высоком риске: `@custom-analyse` → субагент analyst → СТОП → `@openspec-update-change` при правках. Обычный риск: план утверждает человек после propose.
3. **ветка** `feat/<slug>` — оркестратор после согласия.
4. **apply** — `@openspec-apply-change`, код в основной сессии.
5. **custom-verify** — `@custom-verify`: проверки (`cs-check`, `phpstan`, `phpunit`, `ArchitectureTest`) → `reviewer` → при высоком риске `critic` (≤ 2 раунда) → `verification.md`.
6. **корректировки** — правка кода → снова проверки; проблема в плане → правка артефактов и заново apply. После двух `NEEDS_WORK` подряд — решение человека.
7. **финальное ревью** — человек (финальный осмотр).
8. **archive** — после заполненного `verification.md` и согласия человека: `@openspec-archive-change`.

`critic` и `analyst` запускаются только для change с `**Риск**: высокий`
(миграции/схема, безопасность, async/outbox/локи, ломающий контракт, целостность
данных, крупный кросс-слойный change). Коммиты делает **только человек**. Агент
готовит их (staging, разбивку, тексты), но `git commit` не выполняет — ни в
основной сессии, ни в субагентах. Текстом это зафиксировано в `AGENTS.md`
(«Коммиты»), механически — в `opencode.jsonc` (`permissions: deny` на `git commit`,
`git merge`, `git rebase`, `git cherry-pick`, `git revert`, `git am`).

Инвариант цикла: **любая правка кода после прогона → проверки заново**. Зелёным
считается только прогон на текущем дереве; `verification.md` хранит хеш. Ошибка в
плане возвращает к правке артефактов, а не к patch кода.

Явные ворота: СТОП на плане, финальное ревью, согласие на archive.

### Установка и обновление OpenSpec

С 2.x скиллы лежат **в одном месте** — `.agents/skills/` (vendor-neutral корень),
плюс маркер владения `.agents/skills/.openspec-target`; инструменты, которые читают
только свою папку, получают по ссылке на каждый скилл (`.claude/skills/openspec-*`
и т.п.). OpenCode читает `.agents/skills/` сам, поэтому для него ссылок нет.

Версионируются в git: `.agents/skills/` (и `openspec-*`, и `custom-analyse` / `custom-verify`),
`.agents/roles/` (тексты ролей проверки) и адаптеры `.opencode/agents/`. Не
отслеживаются служебные `.opencode/node_modules/`, `package.json`, lock-файлы
(см. `.gitignore`).

Шаг 1 — установить CLI 2.x (standalone, Node не нужен):

```powershell
irm https://openspec.dev/cli/install.ps1 | iex
openspec version          # должно быть 2.x и (standalone)
```

CLI кладётся в `%LOCALAPPDATA%\Programs\openspec`; если параллельно стоит
npm-копия (`npm ls -g @fission-ai/openspec`), она может идти раньше по PATH —
тогда `npm uninstall -g @fission-ai/openspec` и проверь `(Get-Command openspec).Source`.

Шаг 2 — сгенерировать файлы скиллов в проекте:

```bash
openspec update
```

После этого в opencode появляются скиллы `openspec-*` — модель видит их
нативно и подхватывает сама. Вызвать конкретный можно явно: `@openspec-propose`
в промпте или фразой «используй openspec-propose».

**Версия CLI — одна на команду.** Пока у разработчиков разные версии, каждый
`openspec update` возвращает тексты скиллов из *своей* версии, и в репозитории
ходют туда-обратно чужие diffs. Обновляем CLI, потом `openspec update` отдельным
коммитом (diff от обновления скиллов не должен смешиваться с изменениями проекта).
Если скиллы в проекте дополнены ссылками для другого инструмента, на Windows для
них нужны `git config --global core.symlinks true` и Developer Mode — иначе при
checkout ссылка становится текстовым файликом, а `openspec update` заменяет её
копией.

**Не правьте `.agents/skills/openspec-*` руками** — `update` заменяет папки
built-in-скиллов целиком, включая файлы, добавленные внутрь них. Штатные слои
кастомизации, которые `update` не трогает:

| Хочешь изменить | Куда |
|-----------------|------|
| как пишутся артефакты, их шаблоны, набор артефактов, граф зависимостей | `openspec/schemas/cln-flow/` (`schema.yaml` + `templates/*.md`; форк сделан, он резолвится выше встроенной `spec-driven`) |
| конвенции проекта, правила к артефактам, подсказки apply/archive | `openspec/config.yaml` (`context`, `rules`, `operations.*.guidance`) |
| поток change, диаграмма, субагенты | `openspec/README.md`; скиллы `custom-analyse/`, `custom-verify/` |
| что именно проверяет каждая роль | `.agents/roles/<роль>.md` — канон, общий для всех инструментов |
| как роль запускается и с какими правами (OpenCode) | `.opencode/agents/<роль>.md` — тонкий адаптер: `mode: subagent`, `permissions`, ссылка на канон |
| набор установленных воркфлоу | `openspec config profile` (у нас ядро + `verify`) |

Схеме — `openspec schema validate cln-flow`, `openspec schema which --all`,
`openspec templates --schema cln-flow --json`. Команды `schema` в CLI всё ещё
помечены experimental; форк — копия, изменения из новых версий пакета в него не
подтягиваются, их мерджируют руками.

Альтернатива без standalone-бинаря: `npm install -g @fission-ai/openspec` — но 2.x
требует Node ≥ 22.20; если Node старее, npm всё равно поставит пакет (предупреждение
`EBADENGINE`) и запустит его, однако рекомендованный путь — standalone, он носит
рантайм с собой.

### Скиллы workflow

Лежат в `.agents/skills/`; вызов — `@<имя>` в промпте или запросом своими словами.

| Скилл | Что делает | Чей |
|-------|-----------|-----|
| `openspec-explore` | обдумать идею с чтением кода | генерируется |
| `openspec-propose` | создать change (артефакты планирования) | генерируется |
| `openspec-apply-change` | реализовать задачи из `tasks.md` | генерируется |
| `openspec-verify-change` | опционально вручную: сверить реализацию с артефактами change (Completeness / Correctness / Coherence) | генерируется |
| `openspec-update-change` | скорректировать артефакты плана | генерируется |
| `openspec-sync-specs` | влить дельты в main-спеки (без архива) | генерируется |
| `openspec-archive-change` | завершить и заархивировать change | генерируется |
| [`custom-analyse`](.agents/skills/custom-analyse/SKILL.md) | шаг 2 при высоком риске: analyst, СТОП, update-change | проект |
| [`custom-verify`](.agents/skills/custom-verify/SKILL.md) | шаг 5 и завершение: проверки, reviewer, critic (высокий риск), verification.md, archive | проект |

Профиль воркфлоу — ядро + `verify` (`openspec config profile`, затем
`openspec update`). Остальные опции (`new`, `continue`, `ff`, `bulk-archive`,
`onboard`) при необходимости добавляются туда же.

### Агенты проверки

Текст каждой роли — канон в `.agents/roles/`, он один для всех инструментов. В
OpenCode к нему добавляется тонкий адаптер `.opencode/agents/<роль>.md`
(`mode: subagent`, права, ссылка на канон): именно он делает роль отдельной
сессией с чистым контекстом — то, ради чего `reviewer` и `critic` вообще вынесены
из основной сессии. Инструмент без субагентов читает тот же канон и выполняет его
отдельным прохождением; режим фиксируется в `verification.md` (`субагенты` /
`inline`), потому что inline-критик слабее изолированного и выдавать одно за
другое нельзя.

| Роль | Канон | Что проверяет | Когда |
|------|-------|---------------|-------|
| `analyst` | `.agents/roles/analyst.md` | сверяет артефакты change с текстом запроса (и с work package, если на него указывают), main-спеками и `AGENTS.md`; ищет потерянные AC и расхождения | высокий риск, после propose |
| `reviewer` | `.agents/roles/reviewer.md` | конвенции проекта: слои, суффиксы ролей, границы зависимостей, DI-регистрация, формат ошибок, тесты, дельты спек | все change, после проверок |
| `critic` | `.agents/roles/critic.md` | состязательная проверка: трассировка AC, edge cases, конкурентность, откат посередине, миграции, качество и свежесть тестов | только высокий риск, после reviewer |

Проверки (`cs-check`, `phpstan`, `phpunit`, `ArchitectureTest`) оркестратор
запускает сам в основной сессии; `openspec-verify-change` — необязательный ручной
скилл. Новый инструмент подключается добавлением своего адаптера (и ссылкой на
`.agents/skills/custom-analyse` и `custom-verify`, если не читает общий корень) —
тексты ролей при этом не дублируются.

### Definition of Done

Change считается сделанным, когда:

- [ ] все пункты `tasks.md` отмечены;
- [ ] `composer cs-check` проходит;
- [ ] `composer phpstan` проходит;
- [ ] добавлены/обновлены тесты и `php bin/phpunit` проходит;
- [ ] дельты спек отражают итоговое поведение (и влиты в `specs/` при archive);
- [ ] при изменении поведения обновлён `README.md` / `AGENTS.md`;
- [ ] `reviewer` отработал без незакрытых `major`; для `**Риск**: высокий` — `critic` дал `PASS` (или решение после второго `NEEDS_WORK` принял пользователь);
- [ ] зелёный прогон проверок относится к текущему дереву (правки после прогона — значит прогон был раньше, а не был);
- [ ] заполнен `verification.md` — трассировка AC, замечания reviewer, фактические прогоны с хешем, critic при высоком риске, хвосты.

Команды выполняются из `api/` (в Docker — через
`docker compose -f ../docker/docker-compose.yml exec php ...`, см.
[`api/README.md`](api/README.md)).

### Git-хуки

Общие хуки лежат в версионируемом `.githooks/` и подключаются через
`core.hooksPath` — копировать файлы в `.git/hooks` не нужно.

```bash
# включить (один раз)
git config core.hooksPath .githooks
# или с хоста: cd api && composer hooks:install

# выключить
git config --unset core.hooksPath
```

| Хук | Что проверяет | Когда срабатывает |
|-----|---------------|-------------------|
| `pre-commit` | `php-cs-fixer --dry-run` только по staged-файлам `api/**/*.php` | коммит с изменениями PHP в `api/` |
| `pre-push` | полный `cs-check` + `phpstan` | любой push |

Проверки выполняются локальным PHP (`api/vendor`), если его нет — через
`docker compose exec php`; если недоступно ни то ни другое, хук печатает
предупреждение и пропускает проверку. Автофикса нет: `pre-commit` только
показывает diff и блокирует коммит, исправление — `composer cs-fix`.
Аварийный обход — `git commit --no-verify` / `git push --no-verify`.

Хуки — локальная страховка, а не гарантия: их можно обойти, поэтому
строгая проверка должна жить в CI.

---

## Как устроен проект (от пользователя к данным)

```mermaid
flowchart TB
  Human([Person / client])

  subgraph Edge["Вход"]
    NG8080["nginx :8080 → API"]
    CLI["CLI / Console"]
  end

  Human --> NG8080
  Human --> CLI

  subgraph API["api — Symfony Clean Architecture"]
    direction TB
    Pres["Presentation<br/>Controller / Console"]
    App["Application<br/>Model → UseCase::execute<br/>UseCase: Action · Query · Service: Lifecycle<br/>Policy · ViewModelMapper · Dispatcher · Cache"]
    Port["Port<br/>Repository · Storage · Mailer · Token · Cache"]
    Infra["Infrastructure<br/>Doctrine Repository · Mapper · Entity<br/>MessageHandler · Adapter · Provider"]

    Pres --> App
    App --> Port
    Port --> Infra
    App -.->|Application Event| Infra
    Infra -.->|MessageHandler → UseCase / Service| App
  end

  NG8080 --> Pres
  CLI --> Pres

  subgraph InfraStore["Хранилища и очереди API"]
    PostgreSQL[(PostgreSQL)]
    Redis[(Redis<br/>cache / locks)]
    FS[("files<br/>local storage")]
    RMQ_async["RabbitMQ<br/>messages queue"]
  end

  Infra --> PostgreSQL
  Infra --> Redis
  Infra --> FS
  Infra -->|Application Event| RMQ_async

  subgraph WorkersAPI["Воркеры api"]
    MW["messenger-worker<br/>async + scheduler"]
    SideFx["*MessageHandler<br/>notifications, recalc, …"]
  end

  RMQ_async --> MW
  MW --> SideFx
  SideFx -.-> App
```

### Коротко

1. **Человек** обращается к `nginx` (`:8080` — API) или запускает Console.
2. **Presentation** собирает запрос `*Model` (`fromArray`) и вызывает `*UseCase::execute`. Console разбирает CLI и вызывает `*UseCase` или Lifecycle-`*Service`.
3. **Application**: Policy → persistence `*Model` → Port. `*UseCase` (`Action` / `Query`) возвращает только ответ `*ViewModel` | список | страницу | void. После записи Lifecycle-`*Service` обновляет кэш и публикует Application Event (`*Dispatcher`).
4. **Infrastructure** реализует Port: PostgreSQL (Doctrine), Redis, файлы. Application Event уходит в очередь RabbitMQ `messages`.
5. **messenger-worker** читает очередь: `*MessageHandler` вызывает Application-`*UseCase` или `*Service` (notifications, recalc). Тот же воркер исполняет scheduler.

Соглашения по слоям: [`api/src/Application/AGENTS.md`](api/src/Application/AGENTS.md), [`api/src/Infrastructure/AGENTS.md`](api/src/Infrastructure/AGENTS.md).
