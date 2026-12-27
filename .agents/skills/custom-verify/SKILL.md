---
name: custom-verify
description: >-
  Шаг verify потока change: оркестратор гоняет проверки, субагент reviewer,
  при высоком риске — субагент critic (≤ 2 раунда), затем verification.md;
  финальное ревью человека и archive. Диаграмма — openspec/README.md.
---

# custom-verify

Шаг **5** (verify и завершение) в [`openspec/README.md`](../../openspec/README.md).
Ты **оркестратор**: код, `tasks.md`, `verification.md`, запуск проверок и субагентов.

## Перед стартом

1. `BASE=$(git rev-parse HEAD)`, запомни ветку.
2. `git status --porcelain` — чужой дифф не смешивать молча.
3. Риск: `**Риск**` в `proposal.md`. Если строки нет — определи по критериям из
   `openspec/README.md` и впиши её в `proposal.md` (сомнение → высокий).

## Порядок

### 1. Проверки (оркестратор)

Из `api/` (в Docker — `docker compose -f ../docker/docker-compose.yml exec php <cmd>`):

| Что | Команда |
|-----|---------|
| стили | `composer cs-check` |
| типы | `composer phpstan` |
| тесты | `php bin/phpunit` |
| границы слоёв | `ArchitectureTest` — отдельной строкой (`api/tests/Application/ArchitectureTest.php`) |

В контекст выводи только итог: числа и разбор падений, без полных логов. Красный
прогон → правка кода → проверки заново. Тесты без недоступного окружения (БД,
Redis, RabbitMQ) — «не запускалось» с причиной, не passing.

Инвариант: правка после прогона обнуляет результат — проверки запускаются заново.

### 2. reviewer (субагент)

`.agents/roles/reviewer.md`, `BASE`. `major` → правка кода → снова **1**.
Не дублируй проверки стиля/типов: их итог уже есть.

### 3. critic (субагент, только `**Риск**: высокий`, ≤ 2 раунда)

`.agents/roles/critic.md`: только `**Задача**`, AC, change, `BASE` (и трекер при
`**Трекер**`). Без оправданий исполнителя.

- `PASS` только при зелёном прогоне **1** на текущем дереве.
- `NEEDS_WORK` по коду → правка кода → снова **1**.
- `NEEDS_WORK` по плану → `@custom-analyse` → ветка → apply → verify целиком.
- После второго `NEEDS_WORK` — **СТОП**, решение у человека.

### 4. verification.md

Без blocker/major — заполни `verification.md` по шаблону
`openspec/schemas/cln-flow/templates/verification.md`: трассировка AC, проверки с
хешем дерева, reviewer, critic только при высоком риске, хвосты.

## Завершение

1. **СТОП** — человек: финальный осмотр diff, AC, хвосты.
2. DoD из корневого `README.md` → **«архивировать?»** → `@openspec-archive-change`.
3. Трекер — только при `**Трекер**` и явном «да» (skill `openproject`).

Коммиты — только человек (`AGENTS.md`).
