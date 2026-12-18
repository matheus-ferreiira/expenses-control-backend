# Lembretes no celular (web push)

O VaultOS avisa no celular mesmo com o app fechado. Funciona no Android (Chrome e o app instalado) e nos
navegadores de computador. No iPhone, só com o app adicionado à tela de início. É web push padrão (VAPID,
pacote `minishlink/web-push`): não há app nativo nem Firebase no projeto.

Domínio: `app/Domains/Notifications`. Tela: Configurações → Lembretes (frontend,
`features/notifications/`). O que o celular faz com a mensagem: `public/push-sw.js` do frontend.

## O que chega e quando

Horários no fuso do perfil (`users.timezone`). Preferências em `users.settings.notifications`
(`NotificationPreferences`, padrões abaixo).

| Lembrete | Quando | Tocar abre | Padrão |
|---|---|---|---|
| Tarefa com horário | Na hora marcada (`has_due_time`), com os botões **Concluir** e **Adiar 1h** | `/tasks?task=<id>` | ligado |
| Evento da agenda | `events_minutes_before` antes (1 a 240 min); dia inteiro não avisa | `/calendar?event=<id da ocorrência>` | ligado, 15 min |
| Resumo da manhã | `morning_summary_time`: tarefas e eventos do dia | `/dashboard` | desligado, 07:30 |
| Fechar o dia | `evening_review_time`: feitas e abertas, "A lançar", contas de amanhã | `/dashboard?ritual=evening` | ligado, 21:00 |
| Revisão da semana | `weekly_review_day` (0 = domingo) às `weekly_review_time` | `/dashboard?ritual=weekly` | ligado, domingo 18:00 |

- Módulo oculto em Configurações (`User::moduleEnabled`): Tarefas oculto não avisa tarefas, Agenda oculta não
  avisa eventos, e os dois saem dos resumos.
- Na Hoje, `?ritual=` destaca o atalho do assistente ("Fechar o dia" ou "Planejar a semana"). Nada é enviado à
  OpenAI sem o toque do usuário.

## Como funciona

1. **Ligar** (em cada aparelho): o navegador pede a permissão, se inscreve com a chave pública
   (`GET push/public-key`) e manda a inscrição (`POST push/subscriptions`). O `endpoint` precisa ser de um
   serviço de push conhecido (`push.allowed_endpoint_hosts`), porque o servidor faz POST nesse endereço.
2. **Enviar**: `reminders:send` roda a cada 5 minutos no agendador do container e chama
   `ReminderService::sendDue` para cada usuário com aparelho. Antes de sair, o lembrete reserva uma linha em
   `reminder_deliveries` (chave única usuário + tipo + referência + horário), então nunca sai duas vezes. Se
   nenhum aparelho aceitar, a reserva é desfeita e a rodada seguinte tenta de novo. O atraso tolerado é de
   30 minutos (`push.catch_up_minutes`): um deploy no meio não perde lembretes.
3. **Aparelhos**: `PushNotifier` manda para todos os aparelhos do usuário. Resposta 404/410 apaga a inscrição.
4. **Botões**: "Concluir" e "Adiar 1h" fazem POST em links assinados (`TaskActionLinks`, `signed:relative`,
   24 h), sem token de sessão. O controller confere o dono da tarefa. Concluir usa `TaskService::complete`
   (gera a próxima da rotina); adiar muda o horário para agora + 1 h no fuso do usuário, e o lembrete volta.
5. **Conta**: ao abrir, o app reenvia a inscrição (ela passa para a conta que entrou no aparelho). Sair da conta
   apaga a inscrição do aparelho.

## Ativar em produção

1. Gere o par uma vez: `php artisan push:vapid` (no Windows, com
   `OPENSSL_CONF=../.runtime/php84/extras/ssl/openssl.cnf`). Trocar o par depois desliga todos os aparelhos.
2. No Railway (backend): `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY` e `VAPID_SUBJECT=mailto:…`. A chave privada
   fica só no backend: nunca no frontend nem no Git.
3. `APP_URL` precisa ser o endereço público da API (`https://vault-api.matheus-dev.com`); se não for, defina
   `PUSH_ACTION_BASE_URL`. Os botões da notificação chamam esse endereço.
4. `FRONTEND_URL` precisa ser o endereço do app: o service worker chama a API a partir dele (CORS).
5. Migrations `2026_11_19_000001_create_push_subscriptions_table` e
   `2026_11_19_000002_create_reminder_deliveries_table`, pelo procedimento de release (backup conferido e
   lista de aprovadas).

Sem as chaves, `reminders:send` não envia nada e a tela mostra "ainda não foram ativadas no servidor".

## Testar

- Backend: `tests/Feature/Notifications` (envio simulado por `FakePushSender`, sem rede).
- No celular: Configurações → Lembretes → **Ligar** → **Enviar teste**.
- Local: o `npm run dev` não tem service worker. Teste com o build (`npm run build` e
  `npx vite preview --port 5176`). As chaves do `.env.local` servem só para o local.
