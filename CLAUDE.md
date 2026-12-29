# CLAUDE.md — Backend (VaultOS, Laravel 12)

## Assistente

`app/Domains/Assistant`: histórico persistido, Responses API e propostas estruturadas, executadas pelos
serviços de Tasks/Habits/Calendar após aprovação explícita da mensagem salva. Não aceitar ações
do cliente na aprovação. Preservar isolamento, idempotência, lock por usuário, transação e
verificação de registros alterados. Configuração: [`docs/ASSISTANT.md`](docs/ASSISTANT.md).
Testes em `tests/Feature/Assistant/AssistantTest.php` usam MySQL local e OpenAI simulada.

## Conexão bancária (Pluggy)

`app/Domains/BankSync`: cópia do que o banco informa via MeuPluggy (Open Finance) em
`bank_connection_*`, conferida com o livro-caixa por `BankReconciler`. **O livro-caixa só recebe algo
quando o usuário aprova em "A lançar"**, sempre pelas actions do Finance (nunca insert direto).
`PLUGGY_CLIENT_ID`/`PLUGGY_CLIENT_SECRET` só no backend; o navegador recebe só connect token de 30 min.
Registrar um item exige `clientUserId` = usuário na Pluggy. Valor em reais por `amountInAccountCurrency`;
sinal pelo `amount` (cartão: positivo = compra), não pelo `type`; sandbox tem o cartão invertido.
Resposta vazia nunca apaga a cópia. Lançamento criado do banco fica travado (`Transaction::isBankLocked`).
Ligar a um lançamento existente aplica o valor e a data do banco; no cartão, a fatura (`statement_month`)
vem do banco (`creditCardMetadata.billForecastDate`), e `closing_day` é o último dia que entra na fatura.
Guia: [`docs/BANK_SYNC.md`](docs/BANK_SYNC.md). Testes: `tests/Feature/Finance/BankConnectionTest.php`
e `BankReconcileTest.php` (Pluggy simulada com `Http::fake`).

## Lembretes no celular (web push)

`app/Domains/Notifications`: `reminders:send` (a cada 5 min) manda tarefas na hora, eventos antes, resumo da manhã,
"Fechar o dia" e revisão da semana, no fuso do usuário. Cada lembrete reserva sua linha em `reminder_deliveries`
antes de sair: nunca duplica, e quem não chegou em nenhum aparelho tenta de novo na janela de 30 min. Botões da
notificação são links assinados (sem token) que passam pelo `TaskService`. Módulo oculto não gera lembrete
(`User::moduleEnabled`). `VAPID_PRIVATE_KEY` só no backend. `url` da mensagem é uma tela do app: mudar uma rota do
frontend muda o link. Guia: [`docs/NOTIFICATIONS.md`](docs/NOTIFICATIONS.md). Testes: `tests/Feature/Notifications`
(`FakePushSender`, sem rede).

API REST do VaultOS. O frontend fica em `../expenses-control-frontend`.

## Regra de documentação (obrigatória)

**Todo commit atualiza a documentação que ficou desatualizada por ele, no mesmo commit.**
Antes de commitar, confira:

- `CLAUDE.md` (este arquivo) — arquitetura, padrões, regras de segurança
- `README.md` — instalação, domínios, rotas, deploy
- `docs/API.md` — endpoints e formatos de resposta (sempre que uma rota ou um campo mudar)
- `docs/ARCHITECTURE.md` — camadas e regras de negócio
- `tools/recovery/README.md` — quando mexer nas ferramentas de recuperação
- `../README.md` e `../CLAUDE.md` (pasta principal, fora do Git) — quando mudar algo do workspace
- Se o commit muda o que uma tela mostra: docs do frontend (`../expenses-control-frontend/CLAUDE.md`, `docs/`)

**Referência de design do produto:** a tela Visão Geral de Finanças do frontend
(`../expenses-control-frontend/docs/design-system.md`). Ao criar endpoints para telas, entregue os números
prontos (totais, saldos, categorias) como a Visão Geral consome: a tela não soma listas paginadas.

## Stack
- **PHP ^8.3** (localmente roda com o PHP 8.4 portátil em `../.runtime/php84`) | **Laravel 12** | **MySQL 8** | **Sanctum** (tokens)
- **Socialite** (login com Google) | Testes: PHPUnit | Lint: Laravel Pint | Logs: Pail

## Segurança: produção × local

- `.env` = `.env.local` → MySQL local. Produção **só** via `.env.production` / `--env=production`.
- Testes nunca tocam produção: `phpunit.xml` fixa `DB_HOST=127.0.0.1` e `tests/TestCase.php` recusa
  qualquer host não local antes do `RefreshDatabase`.
- Caminho de teste preferido nesta máquina: suíte `phpunit.recovery.xml` (todas as pastas de teste) com banco `vaultos_recovery_*`
  (`RECOVERY_DATABASE`, `RECOVERY_LOCAL_PASSWORD`; o bootstrap força 127.0.0.1 e não lê `.env`).
- Alteração de dados de produção só com autorização explícita do usuário e backup verificado antes.

## Arquitetura

```
app/
├── Domains/
│   ├── Auth/        login, register, forgot/reset, perfil, senha, settings, Google OAuth
│   ├── Finance/     contas, cartões/faturas, transações, categorias, tags, orçamentos, metas, relatórios, recuperação
│   ├── BankSync/    conexão bancária Pluggy/MeuPluggy (cópia de contas e transações do banco)
│   ├── Tasks/       tarefas, subtarefas, listas, tags, labels, recorrência
│   ├── Habits/      hábitos, logs, streaks, heatmap
│   ├── Calendar/    eventos; repetições só por CalendarOccurrences::between
│   ├── Notes/       notas e tags de notas
│   ├── Bookmarks/   coleções e links
│   ├── Prices/      categorias, lojas, produtos, registros de preço, compras, vendas, patrimônio
│   ├── Purchases/   itens de compra e sessões de compra (shopping)
│   ├── Reports/     Hoje (DashboardService) e produtividade
│   ├── Notifications/ Lembretes no celular (web push)
│   └── Shared/      DTOs compartilhados
├── Console/Commands/  rotinas agendadas, release-migrate, recuperação financeira
├── Models/User.php    UUID + SoftDeletes + locale/timezone/settings
├── Traits/ApiResponse success() created() noContent() paginatedSuccess() error()
└── Providers/         AppServiceProvider — policies registradas manualmente
```

Cada domínio segue (nem todo domínio tem todas as pastas):
```
DomainName/
├── Controllers/    Thin — apenas HTTP in/out, delega ao Service
├── Services/       Casos de uso e cálculos (ex.: FinanceReportService, CardOverview)
├── Actions/        Uma responsabilidade, reutilizável (ex.: CreateTransactionAction)
├── Models/         Eloquent + scopes + relationships
├── DTOs/           final readonly class, fromArray() factory
├── Requests/       Extends BaseFormRequest, rules()
├── Resources/      Extends JsonResource, toArray()
├── Policies/       view/update/delete — checam user_id
└── Enums/          Backed string enums com label()
```

### Domínio Finance — regras que importam

- **Transação:** `type` income/expense/transfer, `status` confirmed/pending. Só confirmada mexe no saldo
  da conta. Séries fixas usam `recurrence_group_id` + `recurrence_config`; parcelas, `installment_group_id`.
  Escopos de edição/exclusão de série: `this_only`, `this_and_future`, `all` (= só as futuras não pagas).
- **Cartão:** compra no cartão não debita conta; tem `card_id`, `statement_month`, `statement_due_on`.
  Na listagem, `card_cycle` diz a fatura de cada compra (mesma regra de `CardStatementSummary`).
  `CardCycle` calcula ciclos; `CardOverview` devolve fatura a pagar, aberta, próximas e limite real.
  Compras do cartão viram gasto na data (`finance:realize-card-charges`).
- **Visão econômica:** relatórios usam a parte própria (`economic_kind`, `economic_*_cents`): reembolso
  não é receita, despesa dividida conta só a sua parte, pagamento de fatura não é despesa.
  Previsões vêm à parte (`pending_*`, também por categoria), nunca somadas ao que aconteceu.
- **Orçamento** (`BudgetPlan`, `GET budgets/plan`): entra − contas fixas − dia a dia = sobra. Fixa = série
  (`recurrence_group_id`) ou parcela (`installment_group_id`), na conta ou no cartão; limite do orçamento cobre só o
  resto. O registro do orçamento (`BudgetResource`) guarda só os limites; `base_amount` virou opcional e não é usado.
- **Próximos meses** (`BalanceProjection`, `GET balance/projection`): saldo no fim de cada mês igual ao de
  `balance/historical`; o "dia a dia" é a sobra de cada limite depois do dia a dia lançado (fixas não gastam limite).
- **Reserva:** conta `AccountType::Investment` é "Guardado" (caixinha): fica fora do saldo disponível e do
  previsto; `saved`/`reserved` no relatório = transferências líquidas para reservas + aportes em metas.
- **Conferência de saldo:** `balance-observations` (tabela `account_balance_checkpoints`); a primeira conferência de uma conta sem saldo inicial
  conferido vira a abertura dela. `AccountBalanceHistory` reconstrói saldos por data.
- **Registros importados** (`import_batch_id`) e os **criados a partir do banco** ("A lançar") ficam travados
  em valor/data/conta/descrição; categoria, tags e notas podem mudar.
- **Datas "hoje"** sempre pelo fuso do usuário (`UserClock`), nunca `now()` cru.
- Consultas financeiras não escrevem dados; a manutenção fica nos comandos agendados.

### Domínio Tasks — regras que importam

- Concluir passa sempre por `CompleteTaskAction` (grava `completed_at`, fecha subtarefas, gera a próxima da rotina) e
  reabrir por `ReopenTaskAction`, inclusive quando o status vem no PUT ou do assistente.
- Rotina = série de tarefas com a mesma raiz (`parent_task_id`), lida por `Task::inSeriesOf`. A regra de repetição vale
  para a série inteira (`UpdateTaskAction`); excluir uma ocorrência é pular o dia, e `scope=series` encerra a rotina
  (`DeleteTaskAction`).
- `null` no PUT limpa o campo; campo ausente fica como está (`TaskDTO::$provided`).
- A interface agrupa só por **listas**. Labels e tags seguem na API, sem tela.

### Domínio Habits — regras que importam

- Tudo que depende da frequência (sequência, percentual, "é para hoje") sai de `HabitStreakService`, no fuso do usuário. Não
  recalcular em controller, resource ou tela. Listas usam `summarizeMany` (uma consulta para todos).
- `frequency_type`, `target_frequency` e `target_days` são uma regra só (`HabitService::scheduleAttributes`): trocar o tipo
  descarta o que era da regra antiga. `weekly` com dias sobrando seria lido como dias fixos.
- PUT parcial como em Tasks (`HabitDTO::$provided`); o assistente usa o mesmo caminho.
- Marcar e desmarcar só por `HabitService::log`/`unlog`: nem futuro, nem antes de `start_date`. Desmarcar é soft delete e o
  índice único enxerga a linha, então marcar de novo restaura.

## Padrões Obrigatórios

### Response Envelope
```json
{ "success": true, "data": {}, "message": "", "meta": {} }
{ "success": false, "message": "", "errors": {} }
```
Helpers do trait `ApiResponse`: `success()` 200 · `created()` 201 · `noContent()` 204 ·
`paginatedSuccess()` 200 com meta · `error($message, $code)` 4xx/5xx.

### Models
- UUID via `HasUuids` e `SoftDeletes` nas entidades principais
- Scopes no model: `scopeForUser()`, `scopeActive()` etc.
- Casts tipados: enums, decimal, boolean, array, datetime

### Controllers
- **Thin** — validar, autorizar, chamar service, retornar
- Injeção via construtor (`private readonly ServiceName $service`)
- `$this->authorize('action', $model)` para policies

### Services
- Orquestram Actions; retornam Models, Collections ou arrays de relatório já calculados
- Transações de banco (`DB::transaction`) quando o caso de uso grava em mais de uma tabela

### DTOs
```php
final readonly class ExampleDTO
{
    public function __construct(
        public string $field,
        public ?string $optional = null,
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(field: $data['field'], ...);
    }
}
```

### Requests
- Sempre extends `BaseFormRequest`; `authorize()` retorna `true` (autorização nas Policies)
- `'sometimes'` para updates parciais

### Migrations
- `$table->uuid('id')->primary()`; `$table->foreignUuid('user_id')->constrained()->cascadeOnDelete()`
- Índices compostos nas colunas filtradas juntas
- `decimal(15, 2)` para valores em reais; colunas `*_cents` (inteiro) nas tabelas novas de cartão/recuperação — nunca float
- **Toda migration nova precisa ir para `database/release-approved-migrations.txt`** para rodar em produção (ver Deploy)

### Policies
Registradas em `AppServiceProvider::boot()`. Nunca depender de auto-discovery (paths não-padrão).

## Comandos

```bash
# Local (a partir de expenses-control-backend)
../.runtime/php84/php.exe artisan serve --env=local --port=8001
../.runtime/php84/php.exe artisan migrate --env=local

# Testes (banco local isolado)
../.runtime/php84/php.exe vendor/bin/phpunit -c phpunit.recovery.xml [arquivo]
php artisan test --filter=NomeDoTeste        # phpunit.xml: banco productivy_test em 127.0.0.1

# Qualidade
./vendor/bin/pint          # formata
./vendor/bin/pint --test   # verifica sem alterar
```

### Comandos artisan do projeto

| Comando | O que faz |
|---|---|
| `finance:extend-recurrences [--prune]` | Mantém as séries fixas na janela rolante (agendado 03:00 UTC) |
| `finance:realize-card-charges` | Confirma compras/parcelas/assinaturas do cartão cuja data chegou (03:05 UTC) |
| `tasks:roll-recurrences` | Materializa a ocorrência de hoje das tarefas recorrentes (03:10 UTC) |
| `bank-sync:pull` | De hora em hora: pergunta à Pluggy se ela leu cada banco de novo e, se leu (ou se passaram 24 h), relê contas e transações |
| `reminders:send` | A cada 5 min: lembretes no celular que chegaram na hora (sem chaves VAPID, não faz nada) |
| `push:vapid` | Gera um par de chaves VAPID para colar no ambiente (não grava nada) |
| `app:release-migrate` | No deploy, roda só as migrations aprovadas |
| `finance:merge-duplicate-categories [--dry-run]` | Funde categorias duplicadas |
| `purchases:prune-orphan-items [--dry-run]` | Remove itens de compra órfãos |
| `finance:recover` / `finance:rollback-recovery` | Importação e reversão auditadas (ver `tools/recovery/README.md`) |

## Deploy (Railway, `Dockerfile`)

O container roda: `optimize` → `app:release-migrate` → catch-up (`finance:extend-recurrences`,
`finance:realize-card-charges`) → `schedule:work` em segundo plano → `artisan serve`.
O agendador roda no próprio container (não há cron separado).

Release com migration: (1) backup completo de produção e restauração conferida; (2) listar a migration em
`database/release-approved-migrations.txt` no mesmo commit; (3) publicar e conferir que rodou; (4) limpar a
lista na release seguinte.

## Rotas API — `/api/v1/`

Rotas autenticadas usam `auth:sanctum`. Lista completa em `docs/API.md`.

| Módulo | Prefixo |
|--------|---------|
| Auth | `/auth` (login, forgot/reset e Google públicos; register fechado por padrão; logout, me, profile, password, settings privados) |
| Dashboard | `/dashboard` |
| Finanças | `/finance` (accounts, cards, transactions, categories, tags, reports, budgets, goals, balance, bank-connections) |
| Tarefas | `/tasks`, `/task-labels`, `/task-lists`, `/task-tags` |
| Hábitos | `/habits` |
| Agenda | `/calendar` |
| Relatórios | `/reports` |
| Notas | `/notes`, `/note-tags` |
| Bookmarks | `/bookmarks` |
| Preços | `/prices` |
| Compras | `/purchases`, `/shopping` |
| Lembretes | `/push`, `/notifications/preferences`; `/push/actions` sem token, por link assinado |

## Adicionando um Novo Domínio

1. Criar estrutura em `app/Domains/NovoDominio/`
2. Criar migration com UUID PK e índices (e aprová-la para o deploy)
3. Registrar Policy em `AppServiceProvider`
4. Adicionar rotas em `routes/api.php` dentro do grupo `v1 + auth:sanctum`
5. Testes de feature (ver abaixo) e documentação (`README.md`, `docs/API.md`)

## TDD — Regras para Novas Features

**Toda nova feature de backend inclui testes de regressão no mesmo commit.**

1. Implementar a feature (migration, model, action, service, controller, resource)
2. Criar factory em `database/factories/` e `protected static function newFactory()` no model
   (Laravel não encontra factories de `app/Domains/*/Models/` sozinho)
3. Criar `tests/Feature/{Domain}/NomeTest.php` cobrindo:
   - Happy path
   - Isolamento entre usuários
   - Autorização (recurso de outro usuário → 403)
   - Validação (input inválido → 422)
   - Regra de negócio crítica (estado no banco)
4. Rodar os testes antes do commit

```php
namespace Tests\Feature\{Domain};

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class {Model}Test extends TestCase
{
    use RefreshDatabase;

    public function test_user_cannot_access_another_users_{model}(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $model = {Model}::factory()->create(['user_id' => $other->id]);
        $this->actingAs($user, 'sanctum')
            ->getJson("/api/v1/{endpoint}/{$model->id}")
            ->assertForbidden();
    }
}
```

### Banco de teste

- Só MySQL local (nunca SQLite; o driver não está disponível)
- `RefreshDatabase` em todos os testes de feature
- Testes financeiros em `tests/Feature/Finance/` (relatórios, cartões, faturas, reservas, recorrência, defeitos da auditoria)
- **Toda rota nova de Finanças que recebe um registro entra em `FinanceRoutesAccessTest`** (o dono consegue, outro usuário é recusado e nada muda). Os bugs de arquivar conta (500) e editar meta (403) passaram despercebidos porque nenhum teste fazia o caminho básico
