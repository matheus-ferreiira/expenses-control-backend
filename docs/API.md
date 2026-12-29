# API Reference

## Assistente — `/api/v1/assistant` (Sanctum)

| Método | Caminho relativo | Resultado |
|---|---|---|
| GET | `/status` | `{ configured: boolean }`, sem expor chave |
| GET | `/conversations?page=1` | `{ items: Conversation[], has_more: boolean }`, 20 por página |
| POST | `/conversations` | Nova conversa (201) |
| GET | `/conversations/{id}` | Conversa com `messages` em ordem cronológica |
| POST | `/conversations/{id}/messages` | `{ message, date: "YYYY-MM-DD", request_id: UUID }` → resposta |
| POST | `/conversations/{id}/messages/{messageId}/approve` | `{ confirmed: true }` → proposta aplicada |
| POST | `/conversations/{id}/messages/{messageId}/reject` | Descarta proposta pendente |

Respostas usam o envelope `success/data/message`. Conversa de outro usuário retorna 403;
mensagem de outra conversa retorna 404. Mensagens têm `id`, `role`, `content`, `actions`, `status`,
`results`, `expires_at`, `created_at`. Status: `pending`, `applied`, `rejected`, `superseded` ou `null`.
Cada ação contém `entity` (`task/habit/event`), `operation` (`create/update/delete`), `id`, `data`,
`before`, `fingerprint`, `timezone`. `results` contém entidade, operação e ID dos registros aplicados.

A aprovação ignora ações extras no corpo e executa somente as salvas. Reaprovação é idempotente.
Reenviar mensagem com o mesmo `request_id` não chama a OpenAI novamente. 409: proposta indisponível,
expirada, conflito de registro ou solicitação em andamento; 422: input/plano inválido; 429: limite;
503: chave ausente; 502/504: falha do provedor. Configuração em [`ASSISTANT.md`](ASSISTANT.md).

Base URL local: `http://localhost:8001/api/v1` · produção: `https://vault-api.matheus-dev.com/api/v1`

> Mantenha este arquivo em dia: todo commit que cria, remove ou muda uma rota ou um campo de resposta
> atualiza esta página no mesmo commit. A lista completa de rotas está em `routes/api.php`.

## Índice de rotas

🔒 = exige `Authorization: Bearer {token}`.

| Módulo | Rotas |
|---|---|
| Auth | `POST auth/register` (fechado: 403) · `POST auth/login` · `POST auth/forgot-password` · `POST auth/reset-password` (throttle 10/min) · `GET auth/google/redirect` · `GET auth/google/callback` · 🔒 `POST auth/logout` · `POST auth/logout-all` · `GET auth/me` · `PATCH auth/profile` · `PATCH auth/password` · `PATCH auth/settings` |
| Dashboard 🔒 | `GET dashboard` |
| Tarefas 🔒 | `tasks` (CRUD) · `POST tasks/reorder` · `PATCH tasks/{id}/complete\|reopen\|archive\|unarchive` · `GET tasks/{id}/recurrence-history` · `tasks/{id}/subtasks` · `task-labels` · `task-lists` · `task-tags` |
| Hábitos 🔒 | `habits` (CRUD) · `GET habits/today` · `PATCH habits/{id}/archive\|unarchive` · `POST\|DELETE habits/{id}/log` · `GET habits/{id}/stats` · `GET habits/{id}/heatmap` |
| Finanças 🔒 | ver seção **Finance** |
| Agenda 🔒 | `calendar` (CRUD) · `GET calendar/upcoming` |
| Relatórios 🔒 | `GET reports/weekly-productivity` · `GET reports/habits-log-count` |
| Notas 🔒 | `notes` (CRUD) · `PATCH notes/{id}/pin\|favorite\|archive\|unarchive` · `note-tags` |
| Bookmarks 🔒 | `bookmarks/collections` (CRUD + reorder) · `bookmarks/collections/{id}/links` (+ reorder) · `bookmarks/links/{id}` · `PATCH bookmarks/links/{id}/favorite` |
| Preços 🔒 | `GET prices/dashboard\|patrimony\|compare` · `GET prices/products/{id}/price-history` · `prices/categories\|stores\|products\|price-records\|purchases\|sales` (CRUD) |
| Lembretes 🔒 | `GET push/public-key` · `POST\|DELETE push/subscriptions` · `POST push/test` · `GET\|PUT notifications/preferences` · sem token: `POST push/actions/tasks/{id}/complete\|snooze` (link assinado) |
| Compras 🔒 | `purchases` (CRUD) · `shopping/sessions` (CRUD + finish/reopen) · `shopping/sessions/{id}/items` · `shopping/items/{id}` · `GET shopping/items/frequent` |

## Autenticação

A API usa **Bearer Token** via Laravel Sanctum.

Inclua o header em todas as rotas autenticadas:
```
Authorization: Bearer {token}
Content-Type: application/json
Accept: application/json
```

---

## Auth

### POST /auth/register
Criar nova conta. **Fechado por padrão:** com `AUTH_REGISTRATION_ENABLED=false` (o padrão) responde **403** `{ "success": false, "message": "O cadastro de novas contas está fechado." }`.

**Body:**
```json
{
  "name": "João Silva",
  "email": "joao@example.com",
  "password": "senha123",
  "password_confirmation": "senha123",
  "timezone": "America/Sao_Paulo",
  "locale": "pt_BR"
}
```

**Response 201:**
```json
{
  "success": true,
  "data": {
    "user": { "id": "uuid", "name": "João Silva", "email": "joao@example.com" },
    "token": "1|abc..."
  },
  "message": "Registration successful"
}
```

---

### POST /auth/login
Autenticar e obter token.

**Body:**
```json
{
  "email": "joao@example.com",
  "password": "senha123",
  "remember": false
}
```

**Response 200:**
```json
{
  "success": true,
  "data": {
    "user": { "id": "uuid", "name": "João Silva", ... },
    "token": "1|abc..."
  },
  "message": "Login successful"
}
```

---

### POST /auth/logout 🔒
Invalidar token atual.

**Response 200:** `{ "success": true, "message": "Logged out successfully" }`

---

### GET /auth/me 🔒
Dados do usuário autenticado.

**Response 200:**
```json
{
  "success": true,
  "data": {
    "id": "uuid",
    "name": "João Silva",
    "email": "joao@example.com",
    "avatar": null,
    "locale": "pt_BR",
    "timezone": "America/Sao_Paulo",
    "email_verified_at": "2026-05-12T..."
  }
}
```

---

### POST /auth/forgot-password
Enviar e-mail de recuperação.

**Body:** `{ "email": "joao@example.com" }`

---

### POST /auth/reset-password
Redefinir senha com token do e-mail.

**Body:**
```json
{
  "token": "abc123...",
  "email": "joao@example.com",
  "password": "novasenha123",
  "password_confirmation": "novasenha123"
}
```

---

## Dashboard

### GET /dashboard 🔒
Tudo o que a tela **Hoje** mostra, pronto e calculado no fuso do usuário (`UserClock`). Valores em centavos, vindos
dos serviços de Finanças. Módulos ocultos em `settings.modules` não aparecem: sem `tasks`, as listas vêm vazias; sem
`calendar`, a agenda não traz eventos; `habits` é `null` até o usuário ligar o módulo.

**Response 200** (`data`):
```json
{
  "date": { "today": "2026-12-17", "tomorrow": "2026-12-18", "weekday": 4, "weekday_name": "quinta-feira", "now": "15:21", "timezone": "America/Sao_Paulo" },
  "tasks": {
    "overdue": [{ "id": "…", "title": "Renovar a CNH", "priority": "high", "status": "pending", "is_done": false, "due_date": "2026-12-16", "due_time": "10:00", "is_recurring": false }],
    "today_with_time": [],
    "today_without_time": [],
    "counts": { "overdue": 1, "today": 4, "today_done": 1, "today_open": 3 }
  },
  "agenda": {
    "items": [{ "type": "event", "id": "{série}:2026-12-17", "event_id": "{série}", "title": "Inglês", "time": "22:00", "end_time": "23:00", "all_day": false, "started_before": false, "is_done": false, "color": "green", "location": null, "priority": null, "starts_at": "2026-12-17T22:00:00-03:00", "ends_at": "2026-12-17T23:00:00-03:00" }],
    "next": { "…": "o item acima", "in_progress": false },
    "events_count": 1
  },
  "bills": {
    "until": "2026-12-24",
    "items": [{ "kind": "card_statement", "id": "{cartão}:2026-12", "title": "Fatura Nubank", "due_on": "2026-12-20", "days_until": 3, "overdue": false, "amount_cents": 20000, "account_name": null, "card_id": "…", "cycle": "2026-12" }],
    "count": 1, "total_cents": 20000, "overdue_count": 0
  },
  "finance": { "available_cents": 110193, "reserve_cents": 100000, "month": { "year": 2026, "month": 12, "income_cents": 0, "expenses_cents": 139305, "leftover_cents": -139305, "reserved_cents": 0 } },
  "bank_review": { "to_review_count": 3, "connections_count": 2, "last_updated_at": "2026-12-17T11:00:00+00:00" },
  "habits": { "items": [{ "id": "…", "name": "Ler", "color": "#34d399", "icon": null, "done_today": true, "current_streak": 3, "streak_unit": "day" }], "total": 1, "done": 1 }
}
```

- `tasks.overdue`: em aberto com data antes de hoje, até 20 (a mais recente primeiro); `counts.overdue` conta todas.
  As de hoje incluem as concluídas, no fim da lista.
- `agenda.items`: eventos de hoje (cada repetição de uma série tem id `{série}:{data}`) e tarefas com horário, por
  hora; os de dia todo vêm primeiro. `next` é o evento em andamento ou o próximo item de hoje (`null` se não há).
- `bills`: previsões de despesa em conta (`forecast`) e faturas (`card_statement`) que vencem em até 7 dias, mais as
  vencidas. Compras no cartão não entram uma a uma: são pagas pela fatura.
- `finance.available_cents` é o "Nas contas" da Visão Geral (reservas à parte).
- `habits.items`: só os de hoje; `streak_unit` (`day`, `week`, `month`) diz o que a sequência conta.

---

## Tasks

"Hoje", "atrasada" e "próxima" são sempre do dia do usuário (fuso do perfil), nunca do UTC do servidor. Uma tarefa de
hoje, com ou sem horário, só fica atrasada amanhã.

### GET /tasks 🔒
Lista paginada. No primeiro acesso do dia, também cria a ocorrência de hoje das rotinas que ficaram para trás.

**Query Params:**
| Param | Tipo | Descrição |
|-------|------|-----------|
| `status` | string | `pending`, `in_progress`, `completed`, `cancelled` |
| `open` | boolean | `1` = só em aberto (pendente + em andamento) |
| `period` | string | `today`, `upcoming` (depois de hoje), `overdue`, `no_date` |
| `priority` | string | `low`, `normal`, `high`, `urgent` |
| `list_id` | uuid | Filtrar por lista |
| `label_id`, `tag_id` | uuid | Filtrar por label ou tag (a interface não usa mais) |
| `search` | string | Busca por título |
| `due_date` | date | Filtrar por data |
| `archived` | boolean | Listar arquivadas |
| `sort_by` | string | `position` (padrão), `due_date`, `created_at`, `priority`, `title`, `completed_at` |
| `sort_direction` | string | `asc`, `desc` |
| `per_page`, `page` | integer | Padrão: 15 por página; máximo: 500 |

**Response 200** com paginação:
```json
{
  "success": true,
  "data": [
    {
      "id": "uuid",
      "parent_task_id": null,
      "title": "Enviar relatório",
      "description": null,
      "priority": "high",
      "status": "pending",
      "due_date": "2026-12-17",
      "due_time": "15:30",
      "completed_at": null,
      "recurrence_type": "weekly",
      "recurrence_config": { "days_of_week": [1, 3] },
      "next_occurrence_date": null,
      "order": 1,
      "is_archived": false,
      "task_list_id": "uuid",
      "task_list": { "id": "uuid", "name": "Trabalho" },
      "estimated_minutes": 45,
      "labels": [],
      "tags": [],
      "subtasks": [{ "id": "uuid", "title": "Conferir os totais", "is_completed": false, "completed_at": null, "position": 1 }],
      "subtasks_count": 1,
      "completed_subtasks_count": 0
    }
  ],
  "meta": { "current_page": 1, "last_page": 2, "per_page": 15, "total": 20 }
}
```

`parent_task_id` aponta para a primeira ocorrência da rotina: tarefas com a mesma raiz são da mesma série.

---

### POST /tasks 🔒
Só `title` é obrigatório.

```json
{
  "title": "Enviar relatório",
  "description": "Com o gráfico novo",
  "priority": "high",
  "due_date": "2026-12-17",
  "due_time": "15:30",
  "task_list_id": "uuid",
  "estimated_minutes": 45,
  "recurrence_type": "weekly",
  "recurrence_config": { "days_of_week": [1, 3] }
}
```

`recurrence_type`: `none` · `daily` · `weekdays` · `weekly` · `monthly` · `yearly` · `custom`.
`recurrence_config`: `days_of_week` (0 = domingo … 6 = sábado) no semanal; `interval` + `interval_unit`
(`days`, `weeks`, `months`, `years`) no personalizado.

Horário e repetição precisam de data: sem `due_date`, a resposta é 422.

---

### PUT /tasks/{id} 🔒
Muda só o que vier no corpo. `null` **limpa** o campo: `description`, `due_date` (leva o horário junto), `due_time`,
`task_list_id`, `estimated_minutes`, `recurrence_config`. Campo ausente fica como está.

- Mudar só a data mantém o horário, e mudar só o horário mantém a data.
- Tarefa que se repete não pode ficar sem data (422), a menos que pare de repetir no mesmo pedido.
- **A regra de repetição é da rotina:** `recurrence_type`/`recurrence_config` mudam em todas as ocorrências da série.
  Os outros campos mudam só nesta, e as próximas copiam a última.
- `status: completed` faz o mesmo que `/complete`; sair de `completed`, o mesmo que `/reopen`.

---

### PATCH /tasks/{id}/complete 🔒
Conclui: grava `completed_at`, fecha as subtarefas em aberto e cria a próxima ocorrência da rotina (nunca no passado nem
repetida). Concluir de novo não muda a data da conclusão.

### PATCH /tasks/{id}/reopen 🔒
Volta para `pending` e limpa `completed_at`. As subtarefas ficam como estão, menos as de `subtask_ids` (opcional), que
reabrem junto: é o que o "Desfazer" manda.

---

### DELETE /tasks/{id} 🔒
**Query:** `scope` = `occurrence` (padrão) ou `series`.

- `occurrence`: tira só esta. Numa rotina, é pular o dia: a próxima continua vindo.
- `series`: encerra a rotina. Para de repetir e exclui o que está em aberto; as concluídas ficam.

---

### GET /tasks/{id}/recurrence-history 🔒
```json
{ "total_count": 10, "completed_count": 8, "completion_rate": 80, "current_streak": 3,
  "recent_completions": [{ "id": "uuid", "completed_at": "…", "due_date": "2026-12-16" }] }
```
Conta as concluídas e os dias que passaram sem fazer. A de hoje em aberto e a próxima não contam; as excluídas são dias
pulados de propósito. `current_streak` = últimas seguidas sem falhar.

---

### POST /tasks/reorder 🔒
**Body:** `{ "ids": ["uuid1", "uuid2", "uuid3"] }`

### Subtarefas 🔒
`POST /tasks/{id}/subtasks` (`title`, `position` opcional) · `PUT /tasks/{id}/subtasks/{subtask}` (`title`,
`is_completed`) · `DELETE /tasks/{id}/subtasks/{subtask}`

### Listas 🔒
`GET|POST /task-lists` · `PUT|DELETE /task-lists/{id}` (`name`, `color`, `icon`, `position`, `is_default`). É o jeito de
agrupar tarefas na interface. Excluir uma lista não exclui tarefas: elas ficam sem lista.

`/task-labels` e `/task-tags` continuam disponíveis, mas a interface não os usa mais.

---

## Habits

Sequências, percentuais e "é para hoje" seguem a frequência do hábito, no fuso do usuário. A tela não recalcula nada.

### Frequência

| `schedule` (resposta) | `frequency_type` | `target_frequency` | `target_days` | A sequência conta |
|---|---|---|---|---|
| `daily` | `daily` | 1 | vazio | dias |
| `weekdays` | `custom` | 1 | 0 = domingo … 6 = sábado, ao menos um | dias pedidos |
| `weekly` | `weekly` | 1 a 7 | vazio | semanas (segunda a domingo) |
| `monthly` | `monthly` | 1 a 31 | vazio | meses |

Hábito antigo `weekly` com `target_days` é lido como `weekdays`. O período em andamento não quebra a sequência.

### GET /habits 🔒
Lista paginada, do mais antigo para o mais novo. **Query:** `?archived=1` (só arquivados) · `search` · `per_page` (até 100).

```json
{
  "id": "uuid",
  "name": "Academia",
  "category": null,
  "description": null,
  "frequency": "weekly",
  "target_frequency": 3,
  "target_days": [],
  "schedule": "weekly",
  "color": "#f97316",
  "icon": "Dumbbell",
  "is_active": true,
  "is_archived": false,
  "current_streak": 2,
  "longest_streak": 5,
  "streak_unit": "week",
  "completion_rate_7d": 66.7,
  "completion_rate_30d": 81.8,
  "done_today": false,
  "due_today": true,
  "period_done": 1,
  "period_target": 3,
  "logs": [{ "id": "uuid", "completed_date": "2026-12-16", "notes": null, "created_at": "…" }],
  "start_date": "2026-11-07"
}
```

- `logs`: só os últimos 90 dias, do mais novo para o mais antigo. O resto vem do `heatmap`.
- `streak_unit`: `day`, `week` ou `month`.
- `due_today`: em `weekly`/`monthly`, deixa de ser `true` quando a meta do período foi cumprida (salvo se marcado hoje).

### GET /habits/today 🔒
Só os ativos que são para hoje, no mesmo formato.

### POST /habits 🔒
**Body:** `name` (obrigatório) · `description` · `frequency_type` (padrão `daily`) · `target_frequency` · `target_days` · `color` ·
`icon` · `category` · `start_date` (padrão: hoje). Devolve o hábito (201).

### PUT /habits/{id} 🔒
Muda só o que vier no corpo; `null` limpa `description`, `color`, `icon` e `category`.

- A frequência é uma regra só: trocar `frequency_type` descarta os dias e as vezes da regra antiga que não vierem no corpo.
- `start_date` não pode passar de um dia já marcado (422).

### PATCH /habits/{id}/archive · PATCH /habits/{id}/unarchive 🔒
Arquiva ou traz de volta. Devolve o hábito. `DELETE /habits/{id}` exclui (204).

### POST /habits/{id}/log 🔒
Marca um dia. **Body:** `{ "completed_date": "2026-12-16", "notes": null }`. Repetir o mesmo dia não duplica. Recusa (422) dia
futuro e dia antes de `start_date`. Devolve o hábito com a sequência atualizada.

### DELETE /habits/{id}/log?date=2026-12-16 🔒
Desmarca o dia, com as mesmas regras de data. Devolve o hábito.

### GET /habits/{id}/stats 🔒
`{ "habit": {…}, "stats": {…} }`: os mesmos números do hábito, mais `completed_this_week`, `completed_this_month` e
`total_completed`. A tela não usa.

### GET /habits/{id}/heatmap 🔒
**Query:** `?days=365` (1 a 730). Um item por dia, do mais antigo até hoje: `[{ "date": "2026-01-01", "count": 0 }, …]`.

---

## Notas

Módulo oculto por padrão na interface (`settings.modules.notes`); a API responde sempre. Nota: `id`, `title` (`''` quando
sem título), `content`, `is_pinned`, `is_favorite`, `is_archived`, `archived_at`, `last_viewed_at`, `tags[]`
(`id`, `name`, `color`), `created_at`, `updated_at`.

### GET /notes 🔒
Uma página da lista. **Query:** `archived` (as arquivadas; sem ele, só as ativas), `is_pinned`, `is_favorite`, `tag_id`,
`search` (título ou texto, `%` e `_` valem como texto), `page`, `per_page` (30; máx. 100). Booleanos aceitam
`true`/`false`/`1`/`0`. Ordem: fixadas primeiro, depois a editada mais recente (`id` desempata, as páginas não se repetem).

`meta` traz a paginação e `counts`, os números de cada lista **sem** busca nem página:
`{ "all": 12, "favorites": 3, "pinned": 1, "archived": 4, "tags": { "<tag id>": 5 } }` (`all`, `favorites`,
`pinned` e `tags` contam só as ativas; `tags` é sempre objeto, `{}` sem tags).

### POST /notes · PATCH /notes/{id} 🔒
**Body:** `title`, `content`, `is_pinned`, `is_favorite`, `tag_ids[]` (só tags do próprio usuário; tag de outro usuário dá 422).
O PATCH muda só o que veio: o editor salva título e texto sem mexer em tags, fixada ou favorita, e vice-versa.
`tag_ids: []` tira todas as tags.

### PATCH /notes/{id}/pin · favorite · archive · unarchive 🔒
`{ "pinned": true }` e `{ "favorited": true }`; arquivar e desarquivar sem body. Devolvem a nota.

### /note-tags 🔒
`GET` (por nome) · `POST { name, color? }` · `PUT /{id}` · `DELETE /{id}` (tira a tag das notas). O nome não é único: a
tela reaproveita a tag com o mesmo nome antes de criar outra.

---

## Lembretes (web push)

Como funciona e como ativar: [`NOTIFICATIONS.md`](NOTIFICATIONS.md).

### GET /push/public-key 🔒
`{ "public_key": "BN9…" | null, "configured": true }`. `configured: false` = servidor sem chaves VAPID.

### POST /push/subscriptions 🔒
Liga as notificações no navegador em uso. **Body:** `PushSubscription.toJSON()` do navegador,
`{ "endpoint": "https://fcm.googleapis.com/fcm/send/…", "keys": { "p256dh": "…", "auth": "…" } }`.
O `endpoint` precisa ser de um serviço de push conhecido (422). O mesmo `endpoint` não duplica: passa para a
conta que enviou. Devolve `{ "id": "uuid", "devices": 2 }` (201 na primeira vez).

### DELETE /push/subscriptions 🔒
**Body:** `{ "endpoint": "…" }`. Desliga este navegador (204); 404 se não for da conta.

### POST /push/test 🔒
Manda "Teste do VaultOS" para todos os aparelhos: `{ "sent": 1, "devices": 1 }`. 422 sem aparelho; 503 sem chaves.
Limite: 5 por minuto.

### GET /notifications/preferences · PUT /notifications/preferences 🔒
```json
{
  "preferences": {
    "tasks": true, "events": true, "events_minutes_before": 15,
    "morning_summary": false, "morning_summary_time": "07:30",
    "evening_review": true, "evening_review_time": "21:00",
    "weekly_review": true, "weekly_review_day": 0, "weekly_review_time": "18:00"
  },
  "devices": 1,
  "configured": true
}
```
O PUT muda só o que vier (`events_minutes_before` 1 a 240, horários `HH:mm`, `weekly_review_day` 0 = domingo)
e devolve tudo de novo.

### POST /push/actions/tasks/{id}/complete · …/snooze
Botões da notificação. Sem token: o link vem assinado no lembrete (`expires`, `user`, `signature`; 24 h) e
link alterado ou vencido dá 403. `complete` conclui como o app; `snooze` muda o horário para agora + 1 h no
fuso do usuário e devolve `{ "id", "due_date", "due_time" }`.

### Mensagem do push
`{ "title", "body", "tag", "url", "actions"?: [{ "action": "complete"|"snooze", "title", "url" }] }`. `url` é a tela
do app que o toque abre (tabela em [`NOTIFICATIONS.md`](NOTIFICATIONS.md)).

---

## Finance

Todas as rotas abaixo ficam em `/finance` e exigem token 🔒. Valores com sufixo `_cents` são inteiros em
centavos; os demais são reais (`decimal`). "Hoje" é sempre o dia no fuso do usuário.

### Rotas

| Grupo | Rotas |
|---|---|
| Saldo | `GET balance` · `GET balance/historical?year=&month=` · `GET balance/projection?months=` |
| Contas | `accounts` (CRUD) · `GET accounts/movements?year=&month=` · `GET accounts/{id}/balance-at?date=` · `GET\|POST accounts/{id}/balance-observations` |
| Cartões | `GET cards` · `POST cards` · `POST accounts/{id}/cards` · `GET\|PUT\|PATCH\|DELETE cards/{id}` · `GET cards/{id}/overview` · `GET cards/{id}/statement?cycle=` · `GET cards/{id}/statement-payment` · `POST cards/{id}/pay-statement` |
| Transações | `transactions` (CRUD) · `PATCH transactions/{id}/confirm` · `PATCH transactions/confirm-batch` |
| Categorias / tags | `GET\|POST categories` · `PUT\|DELETE categories/{id}` · `GET\|POST tags` · `PUT\|DELETE tags/{id}` |
| Relatórios | `GET reports/monthly` · `reports/yearly` · `reports/cashflow` · `reports/series` · `reports/categories` · `reports/category-transactions` · `reports/balance` |
| Orçamentos | `GET budgets/plan?year=&month=` · `GET budgets` · `GET budgets/previous` · `POST budgets` · `PUT\|DELETE budgets/{id}` |
| Metas | `GET goals` · `POST goals` · `PUT goals/{id}` · `POST goals/{id}/complete` · `DELETE goals/{id}` |
| Bancos conectados | `GET bank-connections/status` · `GET bank-connections` · `POST bank-connections/connect-token` · `POST bank-connections` · `PATCH\|DELETE bank-connections/{id}` · `POST bank-connections/{id}/sync` · `GET bank-connections/accounts/{id}/transactions` · `PATCH bank-connections/accounts/{id}` · `GET\|POST bank-connections/review` · `POST bank-connections/review/{id}/undo` |

### Bancos conectados (Pluggy / MeuPluggy) 🔒

Cópia do que o banco informa pelo Open Finance, conferida com o livro-caixa: o que falta vai para
"A lançar" e só entra no app com aprovação. Guia: [`BANK_SYNC.md`](BANK_SYNC.md).

| Método | Caminho | Resultado |
|---|---|---|
| GET | `bank-connections/status` | `{ configured, include_sandbox, to_review_count }` (sem expor credenciais; o contador alimenta o card "Do banco" da Visão Geral) |
| GET | `bank-connections` | `{ connections: BankConnection[], totals: { bank_balance_cents, card_balance_cents, accounts_count, to_review_count } }` (saldos só de contas em BRL) |
| POST | `bank-connections/connect-token` | `{ connection_id? }` → `{ access_token, update_item_id }`: token de 30 min do widget; com `connection_id`, modo de reautorização. Throttle 10/min |
| POST | `bank-connections` | `{ item_id: UUID }` (id devolvido pelo widget) → 201 `BankConnection`, já lida. 422 se o item não existe na Pluggy, foi criado para outro usuário ou já é de outro usuário. Repetir o mesmo item relê a conexão. Throttle 10/min |
| PATCH | `bank-connections/{id}` | `{ name: string\|null }` (máx. 80; vazio/null volta ao nome automático) |
| POST | `bank-connections/{id}/sync` | Relê na Pluggy e confere as contas ligadas → `BankConnection`. 409 se já está lendo; 502 se a Pluggy falhou. Throttle 10/min |
| DELETE | `bank-connections/{id}` | 204. Apaga o item na Pluggy e a cópia local (lançamentos do app ficam) |
| GET | `bank-connections/accounts/{accountId}/transactions?page=&per_page=` | Paginado (50, máx. 100), mais recentes primeiro |
| PATCH | `bank-connections/accounts/{accountId}` | Liga a conta do banco ao app: `{ bank_account_id }` (conta) ou `{ credit_card_id }` (cartão), `import_from?` (`Y-m-d`; vazio = detectado). `null` desliga. → `BankConnection`. 422 se outra conta do banco já está ligada à mesma conta do app |
| GET | `bank-connections/review` | "A lançar": `{ items: ReviewItem[], count }`, mais antigas primeiro |
| POST | `bank-connections/review` | `{ items: Decision[] }` (1–200) → `{ applied, skipped: [{ id, message }], remaining }`. Cada item numa transação; o que não pôde ser lançado volta em `skipped`. 422 só para formato inválido. Throttle 30/min |
| POST | `bank-connections/review/{bankTransactionId}/undo` | Ignorada → volta para "A lançar"; lançada daqui → apaga o lançamento do app e volta. → transação do banco. 422 para outros status |

`BankConnection`: `id`, `provider`, `name` (nome escolhido → banco pelo código COMPE → conector),
`custom_name`, `connector { id, name, image_url, color }`, `status` (`UPDATED`, `UPDATING`, `OUTDATED`,
`LOGIN_ERROR`, `WAITING_USER_INPUT`, `NOT_FOUND`), `execution_status`, `needs_action`,
`consent_expires_at`, `provider_updated_at`, `last_synced_at`, `last_sync_error`, `created_at` e
`accounts[]`: `id`, `type` (`bank`/`credit`), `subtype`, `name`, `number`, `currency_code`,
`balance_cents` (no cartão, fatura em aberto), `credit_limit_cents`, `available_credit_limit_cents`,
`balance_close_date`, `balance_due_date`, `transactions_count`, `last_transaction_date`,
`transactions_synced_at`, `link` (`{ bank_account_id, credit_card_id, name, import_from }` ou `null`),
`to_review_count`.

Transação do banco: `id`, `date`, `description`, `amount_cents` (sempre positivo, em reais),
`direction` (`in`/`out`; no cartão `out` é compra), `status` (`posted`/`pending`), `category`,
`installment_number`, `total_installments`, `review_status` (`null`, `before_start`, `new`, `matched`,
`imported`, `ignored`), `transaction_id` (lançamento do app ligado).

`ReviewItem`: `id`, `date`, `description`, `amount_cents`, `direction`, `status`, `installment_number`,
`total_installments`, `account { id, type, name, bank_name, ledger_name }` e `suggestion`:
`action` (`expense`, `income`, `transfer`, `pay_card`, `confirm`, `match`), `description`, `category_id`,
`is_reimbursement`, `account_id` (outra conta da transferência / conta que pagou a fatura),
`transaction_id` (previsão ou lançamento existente; `confirm`/`match` dão a ele o valor e a data do banco e, no
cartão, a fatura informada pelo banco), `card_id`, `own_share_cents` (despesa dividida) e
`source` (`forecast`, `rule`, `history`, `pattern` ou `null`).

`Decision`: `id` (transação do banco), `action` (as de cima + `ignore`), `description?` (máx. 255),
`category_id?` (do mesmo tipo), `account_id?`, `card_id?`, `transaction_id?`, `is_reimbursement?`,
`own_share_cents?` (despesa dividida: só esta parte é gasto; grava `economic_kind` `shared_expense`),
`remember?` (padrão `true`: vira regra para a mesma contraparte).

Lançamento criado a partir do banco vem com `recovery_locked: true` em `GET /finance/transactions`
(valor, data, conta e descrição travados; categoria, tags e notas mudam). Conexão, conta ou transação do
banco de outro usuário: 403. Sem credenciais da Pluggy: 503.

### Endpoints da tela Visão Geral

A Visão Geral do frontend (referência de design do produto) é montada com estes endpoints:

| Card | Endpoint |
|---|---|
| Card do mês, categorias | `GET reports/monthly` |
| Saldo "Nas contas" | `GET accounts` (soma das contas ativas que não são reserva) |
| Saldo "No fim do mês" | `GET balance/historical` |
| Próximos meses | `GET balance/projection` |
| Aviso de limite do dia a dia passado | `GET budgets/plan` (mês visto) |
| A confirmar | `GET transactions?status=pending&end_date=…` · `PATCH transactions/{id}/confirm` · `PATCH transactions/confirm-batch` |
| Cartões | `GET cards/{id}/overview` |
| Transações de uma categoria | `GET reports/category-transactions` |
| Lista de transações | `GET transactions` |

---

### GET /finance/balance 🔒
Saldo consolidado das contas ativas. `total` não inclui as contas de reserva (tipo `investment`);
elas somam em `reserve`.

```json
{
  "success": true,
  "data": {
    "total": 2540.04,
    "reserve": 500.00,
    "by_currency": { "BRL": 2540.04 },
    "accounts": [
      { "id": "uuid", "name": "Nubank", "balance": 540.04, "is_reserve": false },
      { "id": "uuid", "name": "Caixinha Nubank", "balance": 500.00, "is_reserve": true }
    ]
  }
}
```

---

### GET /finance/balance/historical 🔒
Saldo no fim do mês pedido. **Query:** `?year=2026&month=10` (padrão: mês atual).

```json
{
  "success": true,
  "data": {
    "balance": 2540.04,
    "projected_balance": 1830.20,
    "card_due": 722.21,
    "card_statements": [
      { "card_id": "uuid", "card_name": "Nubank", "cycle": "2026-11", "due_on": "2026-11-20", "remaining_cents": 72221 }
    ],
    "unverified_accounts": ["uuid"],
    "reserve_balance": 500.00,
    "projected_reserve_balance": 500.00
  }
}
```

`projected_balance` = saldo + previstos do mês − faturas de cartão que vencem até o fim do mês.
`unverified_accounts` lista contas somadas pelo saldo registrado, ainda sem saldo inicial conferido.

---

### GET /finance/balance/projection 🔒
"Próximos meses" da Visão Geral: saldo disponível no fim deste mês e dos seguintes.
**Query:** `?months=6` (1–12, padrão 6; o primeiro é o mês atual no fuso do usuário).

```json
{
  "success": true,
  "data": {
    "has_budget": true,
    "months": [
      { "month": "2026-12", "balance": 1875.34, "day_to_day": 850.00, "balance_with_day_to_day": 1025.34, "budget_month": "2026-12" },
      { "month": "2027-01", "balance": 3989.63, "day_to_day": 1620.00, "balance_with_day_to_day": 2519.63, "budget_month": "2026-12" }
    ]
  }
}
```

- `balance`: só o que está lançado ou agendado. É o `projected_balance` de `balance/historical` naquele mês
  (acumula os previstos e as faturas dos meses do meio).
- `day_to_day`: o que o orçamento ainda deixa gastar no mês. Para cada categoria do orçamento, o limite menos o dia a dia
  já lançado nela no mês (avulsos, também os ainda a pagar; parte própria; nunca negativo). Contas fixas (séries) e
  parcelas já estão em `balance` e nunca gastam um limite: as parcelas do carro em Transporte não comem o limite de
  combustível (a mesma regra de `budgets/plan`). Mês sem orçamento próprio usa o último antes dele; sem nenhum, `null`.
- `balance_with_day_to_day`: `balance` menos o `day_to_day` de todos os meses até este (`null` sem orçamento).
  O dia a dia conta no mês do gasto, também o do cartão (que sai da conta só com a fatura): a estimativa é cautelosa.
- `budget_month`: mês do orçamento usado (`AAAA-MM`) ou `null`.
- `422` para `months` fora de 1–12.

---

### GET /finance/budgets/plan 🔒
Tela Orçamento: o mês como um plano só, **entra − contas fixas − dia a dia = sobra** (`BudgetPlan`). Vem também para
um mês sem orçamento (`budget_id: null`, sem limites).
**Query:** `?year=2027&month=1` (obrigatórios; `422` fora de 1–12 / 2000–2100).

```json
{
  "success": true,
  "data": {
    "month": "2027-01",
    "budget_id": "019f…",
    "income": { "total": 5600.00, "confirmed": 0, "pending": 5600.00, "items": [
      { "id": "…", "description": "Salário", "date": "2027-01-15", "amount": 2500.00, "status": "pending",
        "category_id": "…", "category_name": "Salário", "category_color": "#22c55e", "category_icon": "Briefcase" }
    ] },
    "fixed": { "total": 2080.40, "confirmed": 0, "pending": 2080.40, "items": [
      { "id": "…", "description": "Aluguel", "date": "2027-01-30", "amount": 700.00, "status": "pending",
        "category_id": "…", "category_name": "Moradia", "category_color": "#8b5cf6", "category_icon": "Home",
        "kind": "recurring", "via": "account", "source": "Caixa" }
    ] },
    "day_to_day": { "limits": 1540.00, "planned": 1540.00, "spent": 0, "scheduled": 0, "items": [
      { "category_id": "…", "category_name": "Transporte", "category_color": "#3b82f6", "category_icon": "Car",
        "amount": 200.00, "spent": 0, "scheduled": 0, "remaining": 200.00, "percentage": 0, "status": "on_track" }
    ] },
    "outside": { "total": 0, "confirmed": 0, "pending": 0, "uncategorized": 0, "categories": [] },
    "spending": { "total": 3620.40, "done": 0 },
    "leftover": 1979.60,
    "saved": { "confirmed": 0, "pending": 0 },
    "goals": { "total": 0, "items": [] }
  }
}
```

- Valores são a parte própria (`FinancialEffects::economic`), como nos relatórios: reembolso não é receita, despesa
  dividida conta só a sua parte. Transferências ficam fora.
- `income`: toda receita com data no mês, recebida (`confirmed`) ou a receber (`pending`). Substitui o antigo "valor base"
  digitado.
- `fixed`: toda despesa de série fixa (`recurrence_group_id`) ou de parcelamento (`installment_group_id`) com data no mês,
  na conta ou no cartão (`via`, `source` = nome da conta ou do cartão, `kind` = `recurring`/`installment`). Vem do que está
  agendado; não se cadastra no orçamento.
- `day_to_day.items`: os limites do orçamento. `spent` (confirmado) e `scheduled` (avulso a pagar) contam só o que **não**
  é fixo; `percentage` = (spent + scheduled) / limite; `status` `exceeded` só acima do limite (igual a ele é `on_track`,
  D-36), `warning` a partir de 70%. `limits` = soma dos limites; `planned` = soma de cada limite ou do que a categoria já
  usou, quando passou dele.
- `outside`: avulsos em categorias sem limite e sem categoria (`category_id: null`, "Sem categoria"), maior primeiro.
- `spending.total` = fixed + day_to_day.planned + outside; `spending.done` = o que já está confirmado de cada parte.
- `leftover` = income.total − spending.total (pode ser negativo).
- `saved`: o que já foi para caixinhas e metas no mês (o mesmo `saved` / `pending_saved` de `reports/monthly`).
- `goals`: metas ativas com aporte mensal; saem da sobra e não entram em `spending`.
- Compra no cartão conta no mês da compra; pagamento de fatura nunca entra.

`GET budgets`, `GET budgets/previous`, `POST budgets` e `PUT budgets/{id}` devolvem só o registro: `id`, `month`,
`year`, `is_template`, `items[]` (`id`, `category_id`, `category_name`, `category_color`, `category_icon`, `amount`).
`base_amount` é opcional (padrão 0) e não aparece mais; limites acima do que entra são aceitos (a sobra fica negativa).

---

### POST /finance/accounts 🔒
Criar conta.

```json
{
  "name": "Nubank",
  "type": "checking",
  "bank_name": "Nubank",
  "balance": 1000.00,
  "currency": "BRL",
  "color": "#8B5CF6"
}
```

**Valores de `type`:** `checking` · `savings` · `investment` (reserva / "Guardado") · `cash` · `wallet`

### PUT/PATCH /finance/accounts/{id} 🔒
Atualização parcial: só os campos enviados mudam. Arquivar = `{ "is_active": false }`, desarquivar =
`{ "is_active": true }`. O saldo não muda por aqui (só por transações ou "Conferir saldo").

### POST /finance/accounts/{id}/balance-observations 🔒
"Conferir saldo". **Body:** `{ "date": "2026-10-19", "balance": "540.04", "evidence": "app do banco" }`.
Resposta: `observed_cents`, `calculated_cents`, `difference_cents`, `opening_created` (a primeira conferência
de uma conta sem abertura conferida vira a abertura).

### GET /finance/accounts/movements 🔒
Entradas e saídas de caixa de cada conta no mês: `[{ "account_id": "uuid", "in": 5000.00, "out": 3120.55 }]`.

---

### GET /finance/transactions 🔒
Lista paginada.

| Param | Descrição |
|---|---|
| `type` | `income` · `expense` · `transfer` |
| `status` | `confirmed` · `pending` |
| `account_id`, `card_id`, `category_id` | filtros por UUID |
| `month` + `year`, ou `start_date` + `end_date` | período |
| `search` | busca na descrição |
| `is_recurring` | `1` / `0` (fixas) |
| `sort_by`, `sort_direction` | ordenação |
| `per_page` | até 500 |

Compra no cartão traz `card_cycle` (`"2027-01"`): a fatura em que ela cai, pelo mês de vencimento.
É o `statement_month` quando ele existe (fatura informada pelo banco ou escolhida); senão, o ciclo da data
(`CardCycle`), como em `CardStatementSummary`. Fora do cartão, transferência e registro importado de extrato
sem fatura: `null`. A lista usa esse campo para dizer "Fatura de jan" em vez de "Pago".

### POST /finance/transactions 🔒
Criar transação. Uma despesa vai para **uma conta ou um cartão**, nunca os dois.

```json
{
  "type": "expense",
  "amount": 150.00,
  "description": "Supermercado",
  "transaction_date": "2026-10-12",
  "account_id": "uuid",
  "category_id": "uuid"
}
```

Parcelada no cartão: troque `account_id` por `card_id` e informe `total_installments`.
Data futura cria uma previsão (`status: pending`), que não mexe no saldo até ser confirmada.

### PUT/DELETE /finance/transactions/{id} 🔒
Em série fixa, `scope` (padrão `this_only`): na edição `this_only` · `this_and_future` · `all`
(= só as ocorrências futuras não pagas); na exclusão `this_only` · `this_and_future` (o histórico pago fica).
Registros importados de extrato aceitam só categoria, tags e notas.

### PATCH /finance/transactions/{id}/confirm 🔒
"Paguei / Recebi": confirma a previsão com o valor e a data reais (data não pode ser futura).

### PATCH /finance/transactions/confirm-batch 🔒
**Body:** `{ "ids": ["uuid", "uuid"] }` (1 a 100) — confirma várias previsões já vencidas. Ids de outro usuário são ignorados.

---

### GET /finance/cards/{id}/overview 🔒
Resumo real do cartão.

```json
{
  "success": true,
  "data": {
    "card_id": "uuid",
    "today": "2026-10-29",
    "open_cycle": "2026-12",
    "to_pay": [
      { "cycle": "2026-11", "start_on": "2026-10-13", "closing_on": "2026-11-12", "due_on": "2026-11-20",
        "status": "closed", "charges_cents": 72221, "paid_cents": 0, "remaining_cents": 72221 }
    ],
    "open": { "cycle": "2026-12", "status": "open", "charges_cents": 18000, "...": "..." },
    "upcoming": [ { "cycle": "2027-01", "charges_cents": 10757, "...": "..." } ],
    "upcoming_total_cents": 10757,
    "limit_cents": 300000,
    "used_cents": 100978,
    "available_cents": 199022
  }
}
```

**`status` da fatura:** `future` · `open` · `closed` · `partial` · `overdue` · `paid` · `empty` · `historical`.
O limite usado inclui faturas a pagar, a aberta e parcelas futuras (previsões de assinatura não ocupam limite).

### POST /finance/cards/{id}/pay-statement 🔒
Paga uma fatura a partir de uma conta (gera a transação de pagamento, que não conta como despesa nos relatórios).

---

### GET /finance/reports/monthly 🔒
Resumo do mês. **Query:** `?year=2026&month=10`. Despesas pela parte própria; reembolso não conta como receita.

```json
{
  "success": true,
  "data": {
    "year": 2026,
    "month": 10,
    "income": 5000.00,
    "expenses": 3200.00,
    "saved": 500.00,
    "reserved": 500.00,
    "balance": 1800.00,
    "pending_income": 2500.00,
    "pending_expenses": 410.00,
    "pending_saved": 0,
    "pending_count": 3,
    "transactions_count": 42,
    "largest_expense": { "id": "uuid", "description": "Aluguel", "amount": 1200.00, "transaction_date": "2026-10-05", "category": "Moradia" },
    "expenses_by_category": [
      { "category_id": "uuid", "category": "Moradia", "color": "#5CA8F5", "total": 1393.05, "count": 3, "percentage": 43.5 }
    ],
    "income_by_category": [
      { "category_id": "uuid", "category": "Salário", "color": "#34d399", "total": 5000.00, "count": 2, "percentage": 100 }
    ],
    "pending_expenses_by_category": [
      { "category_id": "uuid", "category": "Moradia", "color": "#5CA8F5", "total": 410.00, "count": 1, "percentage": 100 }
    ],
    "pending_income_by_category": []
  }
}
```

- `saved` = aportes em metas + transferências líquidas para contas de reserva (poupança, não gasto); `reserved` = só a parte das reservas.
- `pending_*` = previsões do mês ainda não confirmadas, sempre à parte: nunca entram em `income`, `expenses` nem
  em `*_by_category`. `pending_*_by_category` tem o mesmo formato (percentual sobre o total previsto) e a mesma
  política econômica (pagamento de fatura não é despesa). `pending_count` = quantas previsões; num mês que já
  passou, são as que ficaram sem confirmar (a tela avisa e não as soma).

### GET /finance/reports/yearly 🔒
Ano mês a mês. **Query:** `?year=2026`. Cada mês: `income`, `expenses`, `saved`, `reserved`, `balance` (confirmados)
e `pending_income`, `pending_expenses`, `pending_count` (previsões do mês, à parte).

### GET /finance/reports/category-transactions 🔒
Transações de uma categoria no mês (paginado). **Query:** `year`, `month`, `type` (`income`/`expense`), `category_id` (vazio = sem categoria), `page`,
`status` (`confirmed`, padrão, ou `all` = confirmadas e previstas, para a categoria mostrada com a parte prevista).

### GET /finance/reports/series 🔒
Receitas e despesas por período. **Query:** `start_date`, `end_date`, `group` (`day`/`month`).
Resposta: `[{ "period": "2026-10", "income": 5000.00, "expenses": 3200.00 }]`.

### GET /finance/reports/categories 🔒
Gasto confirmado por categoria entre duas datas. **Query:** `start_date`, `end_date`.

---

## Calendar

Dias e horas são os do fuso do perfil do usuário. Um evento que se repete é **uma linha** no banco (a série) e
aparece na listagem **uma vez por repetição**.

### GET /calendar 🔒
Ocorrências no período, por início.

**Query:** `?start_date=2026-05-01&end_date=2026-05-31`. Data simples = dia inteiro no fuso do usuário; com hora,
vale o instante. Até 400 dias.

```json
{
  "id": "9f3c…:2026-05-12",
  "event_id": "9f3c…",
  "series_id": "9f3c…",
  "is_recurring": true,
  "occurrence_date": "2026-05-12",
  "title": "Treino",
  "start_date": "2026-05-12T22:00:00.000000Z",
  "end_date": "2026-05-12T23:00:00.000000Z",
  "start_day": "2026-05-12",
  "end_day": "2026-05-12",
  "is_all_day": false,
  "recurrence_rule": "FREQ=WEEKLY;BYDAY=TU"
}
```

- `id` é único por ocorrência; editar e excluir usam `event_id`.
- `start_day`/`end_day` são os dias do usuário cobertos pelo evento: use-os para colocar no dia, nunca a data UTC.

### GET /calendar/upcoming 🔒
Ocorrências de agora até `?days=7` dias à frente (1 a 365), no mesmo formato.

### POST /calendar 🔒
`title`, `start_date`, `end_date` obrigatórios; `description`, `location`, `is_all_day`, `color`, `recurrence_rule`
opcionais. Evento de dia inteiro usa datas simples (`2026-05-12`).

`recurrence_rule` aceita um subconjunto de RRULE: `FREQ=DAILY|WEEKLY|MONTHLY|YEARLY`, `INTERVAL`, `COUNT` **ou** `UNTIL`
e `BYDAY` (só na semanal, sem número). O resto é recusado (422). Se a data de início não cai num dos dias de
`BYDAY`, o evento começa no primeiro deles ("seg e qua" criado numa terça começa na quarta).

### PUT /calendar/{event_id} 🔒
Campos enviados substituem os atuais; `null` limpa `description`, `location`, `color` ou a repetição. Num evento que se
repete, envie também qual dia o usuário abriu:

| `scope` | `occurrence_date` | Efeito |
|---|---|---|
| `series` (padrão) | recomendado | Muda todos os dias. As datas enviadas são as do dia aberto: a série anda o mesmo tanto, sem perder o que passou |
| `occurrence` | obrigatório | Só esse dia: vira um evento avulso (201, devolvido na resposta) e a série pula a data |

Sem `occurrence_date`, as datas enviadas viram o novo início da série. Desligar a repetição (`recurrence_rule: null`)
deixa só o dia enviado.

### DELETE /calendar/{event_id} 🔒
Exclui o evento; numa série, todos os dias e os que foram mudados à parte. Com
`?scope=occurrence&occurrence_date=2026-05-12`, tira só aquele dia.

---

## Erros Comuns

| Status | Descrição |
|--------|-----------|
| 401 | Token ausente, expirado ou inválido |
| 403 | Sem permissão para o recurso |
| 404 | Recurso não encontrado |
| 422 | Falha de validação — `errors` contém detalhes |
| 500 | Erro interno |

### Exemplo de erro 422:
```json
{
  "success": false,
  "message": "Validation failed",
  "errors": {
    "email": ["The email field is required."],
    "password": ["The password must be at least 8 characters."]
  }
}
```
