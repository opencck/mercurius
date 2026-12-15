---
title: "Slack для агента — Socket Mode, Events API, агентский интерфейс, потоковый ответ, Block Kit, лимиты, манифест"
type: articles
source: https://docs.slack.dev/ai/developing-agents, https://docs.slack.dev/ai/agent-sessions, https://docs.slack.dev/apis/events-api, https://docs.slack.dev/apis/events-api/using-socket-mode, https://docs.slack.dev/reference/methods (chat.*, agents.sessions.*, assistant.threads.*, files.*), https://docs.slack.dev/reference/block-kit, https://docs.slack.dev/reference/app-manifest, https://docs.slack.dev/changelog (2025-05 … 2026-11)
fetched: 2026-12-04
reviewed: 2026-12-04
---

# Slack для агента

Конспект 71 страницы документации Slack из `docs/` (скачаны 2026-12-04): `slack-ai-*.md` — руководства по агентам,
`slack-events-api*.md` — доставка событий, `slack-event-*.md` — справка по событиям, `slack-method-*.md` — методы Web API,
`slack-block-*.md` и `slack-element-*.md` — Block Kit, `slack-messaging-*.md` — отправка и разметка,
`slack-changelog-*.md` — изменения платформы. Ссылки — `<файл>:L<строки>`. Bolt не используем: всё ниже — протокол
и HTTP-методы, которые адаптер на PHP вызывает сам.

## 1. Зачем Меркурию

Slack — второй мессенджер после Telegram: один экземпляр Меркурия ставится в одно рабочее пространство (workspace),
события приходят через Socket Mode (без публичного адреса), ответ — через Web API. У Slack есть свой «агентский»
интерфейс: сессии со статусом и кнопкой остановки, потоковый ответ с карточками задач, предложенные запросы,
контекст того, что пользователь сейчас смотрит. Конспект собирает то, что нужно адаптеру: транспорт, события,
методы ответа и их лимиты, Block Kit для кнопок и подтверждений, файлы, токены, scopes, манифест — и отдельно то, что
в документации не сказано о бесплатном плане (Free), на котором мы будем работать.

## 2. Транспорт

### 2.1. Socket Mode

| Что | Как | Ссылка |
|---|---|---|
| Суть | События и интерактив идут по WebSocket вместо публичного Request URL; адрес не постоянный, его выдаёт `apps.connections.open`, и он регулярно обновляется | `slack-events-api-using-socket-mode.md:L15-L19` |
| Ограничения | Только для приложений с granular permissions; приложения в Socket Mode нельзя публиковать в Marketplace | `slack-events-api-using-socket-mode.md:L27-L31`, `L51` |
| Включение | Пока Socket Mode включён, события и интерактив приходят **только** по WebSocket; при переключении на ходу события могут потеряться до подключения | `slack-events-api-using-socket-mode.md:L120-L128` |
| Токен | App-level token (`xapp-…`) создаётся в **Basic Information → App-level tokens**; нужен только для `apps.connections.open` | `slack-events-api-using-socket-mode.md:L130-L136`, `slack-authentication-tokens.md:L128-L135` |
| `apps.connections.open` | `POST https://slack.com/api/apps.connections.open`, токен **только** в заголовке `Authorization: Bearer xapp-…` (в теле — ошибка); scopes «не требуются»; Tier 3; ответ `{"ok":true,"url":"wss://…"}` | `slack-method-apps-connections-open.md:L30`, `L57-L65`, `L79-L93`; `slack-events-api-using-socket-mode.md:L239-L256` |
| Ошибки открытия | `invalid_auth` — неверный app-level token; `missing_args` — токен не передан; `ratelimited` + `Retry-After` | `slack-method-apps-connections-open.md:L156-L158`, `L176-L178`, `L208-L210` |
| `hello` | После подключения приходит `{"type":"hello","num_connections":…,"debug_info":{"approximate_connection_time":3600}}` — примерная жизнь соединения в секундах | `slack-events-api-using-socket-mode.md:L287-L305` |
| Отладка | `&debug_reconnects=true` в адресе укорачивает жизнь соединения до 360 с | `slack-events-api-using-socket-mode.md:L285` |
| Несколько соединений | До 10 одновременно; каждое сообщение может прийти в **любое** из них | `slack-events-api-using-socket-mode.md:L307-L317`, `slack-events-api-comparing-http-socket-mode.md:L41-L45` |
| Разрывы | `{"type":"disconnect","reason":"link_disabled"}` — Socket Mode выключили; `"warning"` — примерно за 10 с до разрыва; `"refresh_requested"` — плановое обновление; обновление «раз в несколько часов» обязательно | `slack-events-api-using-socket-mode.md:L321-L363` |
| Конверт | `{"payload":…,"envelope_id":"…","type":"events_api"\|"interactive"\|"slash_commands","accepts_response_payload":bool}`; `payload` события совпадает с телом Events API | `slack-events-api-using-socket-mode.md:L367-L382`, `L440`, `L526`, `L574` |
| Подтверждение | На **каждый** конверт ответить `{"envelope_id":"…","payload":…}` (payload необязателен); подпись проверять не нужно — сокет уже аутентифицирован | `slack-events-api-using-socket-mode.md:L382-L395` |
| Ответ в подтверждении | Для `slash_commands` и интерактива (`accepts_response_payload: true`) в `payload` подтверждения можно сразу вернуть сообщение или `response_action` модалки | `slack-events-api-using-socket-mode.md:L445-L469`, `L624-L648` |
| Надёжность | Slack сам называет Socket Mode менее надёжным: «backend recycles containers … occasional reliability issues»; для продакшена советует HTTP, Socket Mode — для разработки и работы за файрволом | `slack-events-api-comparing-http-socket-mode.md:L73-L79` |

**Срок подтверждения в Socket Mode в документации не назван** — сказано только, что подтверждение нужно, «so that Slack
knows whether to retry» (`slack-events-api-using-socket-mode.md:L382`). Для HTTP это 3 с (ниже); подтверждать
конверт сразу по приходу, до обработки, — наш вывод.

### 2.2. HTTP Events API

| Что | Как | Ссылка |
|---|---|---|
| Подтверждение | HTTP 2xx **в течение 3 с**, иначе доставка считается неудачной; советуют очередь и обработку вне приёмника | `slack-events-api.md:L305-L310` |
| Повторы | До 3 раз: почти сразу, через 1 мин, через 5 мин; заголовок `x-slack-retry-num` (1–3) и `x-slack-retry-reason`: `http_timeout`, `too_many_redirects`, `connection_failed`, `ssl_error`, `http_error`, `unknown_error` | `slack-events-api.md:L503-L520` |
| Отказ от повтора | В не-200 ответе заголовок `x-slack-no-retry: 1` — это событие больше не пришлют | `slack-events-api.md:L535-L543` |
| Отключение | Если более 95 % доставок за 60 мин неудачны (SSL, > 3 с, > 2 редиректов, не-2xx) — подписка временно выключается, владельцу письмо; приложения с < 1000 событий в час автоматически не выключают | `slack-events-api.md:L499-L501`, `L522-L533` |
| Delayed Events | Опция в **Event Subscriptions**: после трёх повторов — повторы каждый час 24 ч; без неё событие старше 2 ч не доставляется | `slack-events-api.md:L549-L553`, `slack-changelog-2026-02-05-retry-events-feature.md:L15-L17` |
| `url_verification` | При вводе адреса приходит `{"type":"url_verification","challenge":…}`; ответ 200 с `challenge` (text/plain, form или JSON) | `slack-events-api-using-http-request-urls.md:L35-L83` |
| Подпись | Заголовки `X-Slack-Signature` и `X-Slack-Request-Timestamp` (имена без учёта регистра); строка `v0:<timestamp>:<сырое тело>`; HMAC-SHA256 с signing secret, hex, префикс `v0=`; сравнение — постоянного времени; запрос старше 5 мин отбросить (повтор) | `slack-authentication-verifying-requests.md:L36-L38`, `L62-L131` |
| Где подпись | Events API, shortcuts, slash commands (и устаревшие интерактивные сообщения) | `slack-authentication-verifying-requests.md:L181-L193` |
| mTLS | Альтернатива подписи: клиентский сертификат Slack, SAN `platform-tls-client.slack.com` | `slack-authentication-verifying-requests.md:L195-L220` |

### 2.3. Конверт события

```json
{"type":"event_callback","team_id":"T…","api_app_id":"A…","event":{"type":"…","event_ts":"…","user":"U…"},
 "event_context":"EC…","event_id":"Ev…","event_time":1234567890,
 "authorizations":[{"team_id":"T…","user_id":"U…","is_bot":false,"is_enterprise_install":false}],
 "is_ext_shared_channel":false,"context_team_id":"T…"}
```
(`slack-events-api.md:L114-L144`)

- `event_id` — глобально уникален; `event_time` — секунды эпохи отправки; `authorizations` — **одна** из установок,
  которой событие видно (`slack-events-api.md:L192-L208`).
- `token` в конверте устарел — проверять подписью (`slack-events-api.md:L162-L166`).
- Комбинация `event_ts`/`ts` с `team_id`, `user_id` или `channel_id` «intended to be unique» (`slack-events-api.md:L240-L256`).
- Структура событий может пополняться новыми полями — разбирать терпимо (`slack-events-api.md:L224`).
- **Про дедупликацию документация прямо не пишет.** Раз есть повторы (`slack-events-api.md:L503-L511`) и
  `event_id` уникален, отбрасывать повтор по `event_id` (и по `envelope_id` в Socket Mode) — наш вывод.

## 3. События для агента

| Событие | Когда | Scope | Ссылка |
|---|---|---|---|
| `message.im` | Сообщение в личке с ботом; `channel_type: "im"`, канал `D…` | `im:history` | `slack-event-message-im.md:L19-L21`, `L31-L61` |
| `message.channels` | Сообщение в публичном канале, где есть бот; `channel_type: "channel"`; только упоминания — лучше `app_mention` | `channels:history` | `slack-event-message-channels.md:L19-L21`, `L61-L63` |
| `message.groups` / `message.mpim` | Приватные каналы / групповые лички | `groups:history` / `mpim:history` | `slack-event-message.md:L19-L27`, `L114-L123` |
| `app_mention` | Упоминание бота в канале; при упоминании вне канала — событие о приглашении; **в личке не приходит**, там только `message.im` | `app_mentions:read` | `slack-event-app-mention.md:L19-L21`, `L58-L68`, `L81-L111` |
| `app_home_opened` | Пользователь открыл App Home; `tab: "messages"` — открыл личку (замена `assistant_thread_started`); приходит **каждый раз** | не нужен | `slack-event-app-home-opened.md:L19-L21`, `L79`, `L110-L114`; `slack-ai-developing-agents.md:L215` |
| `agent_session_stopped` | Пользователь нажал «стоп» в сессии; `streaming_message_ts` — остановленные потоки (пустой массив, если потока не было); `team_id` — только в конверте | `chat:write` | `slack-event-agent-session-stopped.md:L19-L50` |
| `agent_session_title_changed` | Пользователь переименовал сессию; `previous_title` нет, если названия не было | `chat:write` | `slack-event-agent-session-title-changed.md:L19-L46` |
| `app_context_changed` | Сменилось то, что пользователь смотрит; `context.entities` по убыванию значимости; пусто — `"context": {}`; нужен `agent_view` | `assistant:write` | `slack-event-app-context-changed.md:L19-L63` |
| `assistant_thread_started` | Устарело: при `agent_view` больше не значит «открыл личку» | не нужен | `slack-event-assistant-thread-started.md:L19-L35` |
| `app_rate_limited` | Превышены 30 000 событий в час от одного пространства; приходит каждую минуту ограничения | не нужен | `slack-event-app-rate-limited.md:L19-L69` |
| `reaction_added` | Можно собирать отзыв реакциями | — | `slack-ai-developing-agents.md:L524` |

**Подтипы `message`** (`slack-event-message.md:L127-L277`): не все доставляются через Events API (`L125`). Для агента важны:

| Подтип | Что делать | Ссылка |
|---|---|---|
| `bot_message` | Сообщение интеграции — свои и чужие ответы ботов, фильтр от петель | `slack-event-message.md:L151-L153` |
| `message_changed` | Правка; у сообщения поле `edited` (кто и когда), исходный текст недоступен | `slack-event-message.md:L73`, `L247-L249` |
| `message_deleted` | Удаление; скрытое (`hidden: true`, `deleted_ts`) | `slack-event-message.md:L251-L253`, `L279-L295` |
| `file_share` | Файл в канале | `slack-event-message.md:L211-L213` |
| `thread_broadcast` | Ответ в треде, показанный и в канале (`reply_broadcast` устарел) | `slack-event-message.md:L267-L273` |
| `assistant_app_thread` | Корень треда старого ассистента; при `agent_view` корень приходит от пользователя без этого подтипа | `slack-event-message.md:L147-L149`, `slack-ai-migrating-to-agent-messaging.md:L39` |

Подписка на `app_context_changed` добавляет поле `app_context` в `message.im` (и `context` в `app_home_opened`)
(`slack-event-message.md:L91-L112`, `slack-ai-developing-agents.md:L511-L513`). Руководство велит подписаться на
`app_context_changed`, `agent_session_stopped`, `agent_session_title_changed` (`slack-ai-developing-agents.md:L29`).
Пришедшие по подписке события ограничены выданными scopes; новые scopes требуют переустановки
(`slack-events-api.md:L565-L585`, `slack-app-manifests.md:L39`).

## 4. Агентский интерфейс

### 4.1. Два вида: `agent_view` и `assistant_view`

| | `agent_view` (Agent messaging) | `assistant_view` (Assistant, устаревает) |
|---|---|---|
| Где идёт разговор | Обычная вкладка **Messages**, треды — лентой над полем ввода | Отдельные вкладки Chat и History |
| Новые приложения | Только этот вид | Нельзя |
| Открытие лички | `app_home_opened` с `tab: "messages"` | `assistant_thread_started` |
| Предложенные запросы | Наверху вкладки Messages, `thread_ts` не нужен | В треде |
| Вкладка Tasks | Есть (2026-11-18) | Нет |
| Ссылки | `slack-changelog-2026-06-30-agent-messages-tab.md:L17-L28`, `slack-reference-app-manifest.md:L745-L747` | `slack-changelog-2026-08-20-agent-updates.md:L21` |

- `assistant_view` устаревает **в феврале 2027**; `agents.sessions.setStatus`/`rename` заменяют
  `assistant.threads.setStatus`/`setTitle`, старые вызовы пока работают через «compatibility bridge»
  (`slack-changelog-2026-08-20-agent-updates.md:L21-L23`).
- Переход на `agent_view` **необратим**; пользователям нужен жёсткий перезапуск Slack
  (`slack-ai-migrating-to-agent-messaging.md:L54-L56`).
- Вкладка **Tasks** (повторяющиеся задачи пользователя, «утренний дайджест») включена по умолчанию; выключается
  `features.app_home.agent_tasks_enabled: false`; требует `agent_view` и `assistant:write`; выключение
  приостанавливает задачи всех пользователей (`slack-changelog-2026-11-18-agent-tasks-tab.md:L17-L26`).
- `assistant:write` даёт вход в верхней навигации и пометку «агент» в интерфейсе
  (`slack-ai-developing-agents.md:L25`); объявление приложения агентом добавляет этот scope
  (`slack-ai-agent-sessions.md:L19`).
- Гости рабочего пространства к приложениям с функцией Agents доступа не имеют (`slack-concepts-agent-design.md:L319-L321`).

### 4.2. Сессии (`agents.sessions.*`)

- Сессия привязана к **одному треду** канала или лички; статусы `processing`, `active`, `suspended`, `closed`
  (`slack-ai-agent-sessions.md:L15-L17`, `L39-L46`).
- `agents.sessions.setStatus` создаёт сессию, если её нет; scope `chat:write` (bot token); лимит «special»
  (`slack-method-agents-sessions-setstatus.md:L57-L69`, `L121`).

| Аргумент | Правило | Ссылка |
|---|---|---|
| `status` | `active` \| `processing` \| `suspended` \| `closed`; иначе `invalid_status` | `slack-method-agents-sessions-setstatus.md:L81-L85`, `L336-L338` |
| `channel_id` | Обязателен для публичных каналов; бот должен быть участником канала | `slack-method-agents-sessions-setstatus.md:L89-L91`, `L127` |
| `thread_ts` | Обязателен для тредов в каналах и личках (`thread_ts_required`); запрещён для «session channels» (`thread_ts_not_allowed`) | `slack-method-agents-sessions-setstatus.md:L93-L95`, `L396-L402` |
| `title` | До 200 символов, только при создании; потом — `agents.sessions.rename` | `slack-method-agents-sessions-setstatus.md:L99-L101` |
| `initiator_user_id` | Только при создании, участник канала | `slack-method-agents-sessions-setstatus.md:L103-L105` |
| `icon_emoji`, `icon_url`, `username` | Нужен `chat:write.customize`; действуют до сброса `null`; вызов, задающий хоть одно, заменяет весь набор; влияют только на индикатор и сессию, не на сообщения | `slack-method-agents-sessions-setstatus.md:L107-L117`, `L196-L200`; `slack-ai-agent-sessions.md:L58-L64` |

- Смысл статусов: `processing` — работает; `active` — ждёт следующего запроса; `suspended` — ждёт решения
  пользователя (вопрос, подтверждение инструмента): «агент, задавший вопрос, — `suspended`, а не `active`»;
  `closed` — больше не ответит (`slack-method-agents-sessions-setstatus.md:L142-L164`).
- Ответ: `status` — статус сессии по всем агентам (`suspended` > `processing` > `active` > `closed`),
  `agent_status` — свой (`slack-method-agents-sessions-setstatus.md:L140`, `L168`).
- Пока `processing` — стандартный «Working…» и кнопка «стоп» **только при подписке** на `agent_session_stopped`;
  без подписки ответ несёт предупреждение `missing_agent_session_stopped_event_subscription`. Свой текст статуса
  **не поддерживается** (`slack-ai-agent-sessions.md:L50-L52`, `L110-L114`; `slack-method-agents-sessions-setstatus.md:L420-L430`).
- `processing` сам переходит в `active` через **1 ч**; повторный `processing` перезапускает таймер
  (`slack-ai-agent-sessions.md:L54-L56`). Индикатор **не снимается** сам при ответе — нужно явно `active`
  (`slack-ai-developing-agents.md:L487-L493`).
- По «стопу» статус сам не меняется: остановить работу, сказать пользователю, перевести статус через `setStatus`
  или `chat.stopStream` (`slack-ai-agent-sessions.md:L116-L122`).
- `agents.sessions.rename`: `title` 1–200, Tier 3; ошибки `session_not_found`, `not_authorized` (не агент этой
  сессии) (`slack-method-agents-sessions-rename.md:L69-L83`, `L253-L255`, `L273-L275`).
- **`feature_disabled`** у обоих методов: «The agent tasks feature is not enabled for this workspace»
  (`slack-method-agents-sessions-setstatus.md:L300-L302`, `slack-method-agents-sessions-rename.md:L177-L179`) —
  единственный задокументированный признак, что функция недоступна в пространстве.
- Видимость: сессию видят инициатор и участники треда; все участники канала видят статус и название и могут
  переименовать (`slack-ai-agent-sessions.md:L158-L170`).

### 4.3. Старые `assistant.threads.*` (через мост)

| Метод | Scope и лимит | Особенности | Ссылка |
|---|---|---|---|
| `assistant.threads.setStatus` | `chat:write` (или пока `assistant:write`); 600 запросов в минуту на приложение и команду | Свободный текст статуса («is thinking…», выводится как `<App Name> <status>`), `loading_messages` до 10, сам снимается при ответе или пустой строкой, таймаут 2 мин без сообщения; при `agent_view` открывает тред у пользователя | `slack-method-assistant-threads-setstatus.md:L57-L61`, `L81-L101`, `L127-L139`, `L158-L160`; `slack-changelog-2026-03-05-set-status-scope-update.md:L17` |
| `assistant.threads.setTitle` | `assistant:write`, Tier 4 | Название треда | `slack-method-assistant-threads-settitle.md:L57-L69`, `L89-L99` |
| `assistant.threads.setSuggestedPrompts` | `assistant:write`, Tier 4 | До 4 запросов (`title`, `message`) и общий `title`; при `agent_view` `thread_ts` передавать **нельзя** — вызов молча не сработает | `slack-method-assistant-threads-setsuggestedprompts.md:L57-L69`, `L85-L107` |

Мост: непустой `status` → `processing`, пустой → `active`; `setTitle` → название сессии; потоковые методы создают
сессии сами (`slack-ai-migrating-to-agent-messaging.md:L66-L95`).

### 4.4. Ход ответа по руководству

1. Сразу `agents.sessions.setStatus(processing)` (`slack-ai-developing-agents.md:L229-L233`). Ответ в треде — по
   `thread_ts`; вызов `processing` на треде открывает его у пользователя — делать, только если отвечаем в треде
   (`L217`).
2. Быстрый ответ — `chat.postMessage`, затем `active`; поток — если модель медленная и укладывается в 10 мин;
   долгая задача — сообщение с plan-блоком, правка `chat.update` по шагам, `processing` раз в час, в конце результат
   и `active` или `suspended` (`slack-ai-developing-agents.md:L320-L382`).
3. Название сессии — `agents.sessions.rename`; переименование пользователем — событие
   (`slack-ai-developing-agents.md:L659-L663`).
4. Отзыв — `context_actions` с `feedback_buttons` или реакции (`slack-ai-developing-agents.md:L515-L534`).

Советы дизайна (`slack-concepts-agent-design.md`): отвечать в тредах, уведомления объединять (`L181-L187`);
сначала статус или реакция (`L120-L127`); подтверждение перед действиями с последствиями — кнопками
(`L157-L163`); не хранить данные Slack, хранить метаданные (`L315-L317`); подпись «сгенерировано LLM» —
context-блоком (`L261-L283`); источники — ссылками и context-блоком (`L287-L311`); prompt injection (`L323-L325`).
Governance: метрики на каждый ответ (`total_latency_ms`, `outcome`, `tools_called`, `model`, `total_tokens`,
`error_type`…) (`slack-ai-agent-governance.md:L33-L77`), детерминированные запасные сообщения вместо сырого ответа
модели (`L100`), команды вида `/agent state`, `/agent settings` (`L134-L141`), начинать с узких прав и подтверждений,
кнопка «Always allow» снимает их по классу действий (`L156-L199`).

Контекст (`slack-ai-agent-context-management.md`): не перечитывать треды целиком, держать состояние
`{goal, constraints, decisions, artifacts}` (`L17-L25`, `L79-L91`); `conversations.replies` — `messages[0]` корень
(`L46-L57`); `assistant.search.context` требует `action_token` события (`L29-L44`).

## 5. Ответ

### 5.1. `chat.postMessage`

| Что | Правило | Ссылка |
|---|---|---|
| Scope, лимит | `chat:write`; «special»: около 1 сообщения в секунду на канал, всплески допускаются, общий лимит на пространство — «несколько сотен в минуту» | `slack-method-chat-postmessage.md:L57-L73`, `L294-L296` |
| `text` | Без `blocks` — тело (mrkdwn), с `blocks` — запасной текст уведомлений; рекомендуют всегда давать; читалки экрана читают `text` | `slack-method-chat-postmessage.md:L205-L216` |
| Длина `text` | Лучше ≤ 4000 символов; длиннее может разбиться на сообщения ~4000; > 40 000 обрезается с предупреждением `message_truncated`; для `blocks` — лимиты блоков | `slack-method-chat-postmessage.md:L242-L246`, `L662` |
| `markdown_text` | Обычный markdown, ≤ 12 000 символов, нельзя вместе с `text` или `blocks` (`markdown_text_conflict`) | `slack-method-chat-postmessage.md:L133-L135`, `L498-L500` |
| `mrkdwn`, `parse` | `mrkdwn: false` выключает разметку; `parse: none` убирает автоссылки, `full` — игнорирует mrkdwn | `slack-method-chat-postmessage.md:L145-L157`, `L226-L232` |
| Треды | `thread_ts` — `ts` **корня** (не ответа); `reply_broadcast: true` — показать и в канале, «sparingly» | `slack-method-chat-postmessage.md:L159-L173`, `L248-L252` |
| Развёртки | По умолчанию ссылки разворачиваются; `unfurl_links`/`unfurl_media: false` выключают | `slack-method-chat-postmessage.md:L175-L197`, `L234-L240` |
| Лички | `channel` = ID пользователя открывает личку с ботом; бот не пишет в личку двух людей; нет права — `channel_not_found`; для `chat.update` нужен ID лички `D…` | `slack-method-chat-postmessage.md:L270-L282`; `slack-method-chat-update.md:L85-L87` |
| Публичные каналы | Писать во все публичные каналы без приглашения — `chat:write.public` | `slack-method-chat-postmessage.md:L298-L302` |
| Имя и иконка | `username`, `icon_url`, `icon_emoji` — `chat:write.customize` | `slack-method-chat-postmessage.md:L306-L322` |
| Ошибки | `messages_tab_disabled` — у приложения выключена вкладка Messages; `message_limit_exceeded` — «Members on this team are sending too many messages» со ссылкой на лимиты бесплатных пространств; `msg_blocks_too_long`, `not_in_channel`, `is_archived` | `slack-method-chat-postmessage.md:L494`, `L502-L508`, `L538`, `L558` |

### 5.2. Правка, удаление, эфемерные

- `chat.update` — Tier 3; только свои сообщения (иначе `cant_update_message`); эфемерные не правятся; без `blocks`
  при наличии `text` старые блоки **удаляются**, пустой массив — тоже; `markdown_text` до 12 000; `parse` по
  умолчанию `client` и сбрасывается, если не передан; `edit_window_closed` — настройки пространства запрещают
  правку (`slack-method-chat-update.md:L73`, `L121-L123`, `L139-L141`, `L169`, `L177-L187`, `L271-L273`).
  Метка «(edited)» на сообщениях с `bot_id` не показывается (`slack-messaging-modifying.md:L31`).
- Руководство: правка длинного сообщения — не чаще раза в 3 с (`slack-concepts-agent-design.md:L93`).
- `chat.delete` — Tier 3; с bot token — только сообщения этого бота (`slack-method-chat-delete.md:L73`, `L109`).
- `chat.postEphemeral` — Tier 4; обязательны `channel` и `user`; доставка не гарантирована (пользователь должен быть
  активен и в канале), не переживает перезагрузку; в треде показывается, только если тред уже активен;
  «не больше 4000 байт»; `user_not_in_channel` (`slack-method-chat-postephemeral.md:L73`, `L85-L91`, `L133-L135`,
  `L159-L161`, `L171-L175`, `L191`, `L225`).

### 5.3. Потоковый ответ

| | `chat.startStream` | `chat.appendStream` | `chat.stopStream` |
|---|---|---|---|
| Scope | `chat:write` | `chat:write` | `chat:write` |
| Лимит | Tier 2 (20+/мин) | Tier 4 (100+/мин) | Tier 2 |
| Ссылка | `slack-method-chat-startstream.md:L50-L62` | `slack-method-chat-appendstream.md:L50-L62` | `slack-method-chat-stopstream.md:L50-L62` |

- `startStream`: `channel`; `thread_ts` обязателен везде, кроме каналов-сессий (иначе `invalid_thread_ts`); в канале
  (не в личке) обязательны `recipient_user_id` и `recipient_team_id` (`missing_recipient_*`); возвращает `ts`
  (`slack-method-chat-startstream.md:L72-L100`, `L289-L295`, `L456-L462`; `slack-ai-agent-sessions.md:L82`).
- Содержимое — либо `markdown_text`, либо `chunks`, **одно на весь поток** (`streaming_mode_mismatch`,
  `cannot_provide_both_markdown_text_and_chunks`) (`slack-method-chat-startstream.md:L282`, `L328-L330`).
- Типы `chunks`: `markdown_text` (`text`); `task_update` (`id`, `title`, `status`: `pending`/`in_progress`/
  `complete`/`error`, `details`, `output`, `sources`, `icon`, `hide_title`); `plan_update` (`title` плана);
  `blocks` (до 50 блоков) (`slack-method-chat-startstream.md:L138-L212`).
- `task_display_mode`: `timeline` (по умолчанию; карточки между текстом, `pending` не показываются) или `plan`
  (одна plan-карточка) (`slack-method-chat-startstream.md:L104-L112`, `L214-L221`).
- **Окно 10 мин** от `startStream`, а не простоя; `appendStream` его не продлевает. По истечении Slack сам
  завершает сообщение, незавершённые задачи → `error`, сессия → `active`, дальнейшие вызовы —
  `message_not_in_streaming_state` (`slack-method-chat-startstream.md:L223-L234`).
- Лимиты на весь поток: markdown 12 000 символов суммарно (`msg_too_long`); 50 уникальных задач; 50 источников на
  задачу (`invalid_arguments`); `details`/`output` по 12 000 (лишнее молча не показывается); 50 блоков через
  `chunks` (лишние отбрасываются с предупреждением). Долгий ответ — закрыть поток и открыть новый в том же треде,
  `stopStream` с `session_status: processing` (`slack-method-chat-startstream.md:L236-L276`).
- Поток может дописывать и закрывать только начавшее его приложение (`message_not_owned_by_app`); развёртки ссылок
  в потоке выключены (`slack-method-chat-startstream.md:L278-L283`).
- `stopStream`: `blocks` — до 50 **отдельно** от `chunks`, выводятся внизу итогового сообщения — сюда кладут кнопки
  отзыва и действия; `metadata`; `session_status` (по умолчанию `active`)
  (`slack-method-chat-stopstream.md:L92-L110`, `L192-L196`; `slack-ai-developing-agents.md:L902`).
- `message_truncated` — предупреждение при `text` > 40 000 (`slack-method-chat-startstream.md:L576-L586`).

### 5.4. Разметка

| Что | Синтаксис (mrkdwn) | Ссылка |
|---|---|---|
| Два диалекта | `mrkdwn` — свой синтаксис Slack, по умолчанию для `text`; `markdown_text` и блок `markdown` — обычный markdown | `slack-messaging-formatting-text.md:L23-L35` |
| Стили | `_курсив_`, `*жирный*`, `~зачёркнутый~` | `slack-messaging-formatting-text.md:L37-L43` |
| Цитата, код | `>` в начале строки; `` `код` ``; блок — тройные обратные кавычки | `slack-messaging-formatting-text.md:L60-L86` |
| Списки | Своего синтаксиса нет — строки с `-`/`•` | `slack-messaging-formatting-text.md:L90-L96` |
| Ссылки | `<https://…>`, `<https://…\|текст>`, `<mailto:…\|текст>`; в полученных сообщениях автоссылки приходят как `<url>` или `<url\|url>` | `slack-messaging-formatting-text.md:L100-L160` |
| Эмодзи | Отправленные приходят обратно в виде `:tada:` | `slack-messaging-formatting-text.md:L162-L176` |
| Экранирование | Только `&` → `&amp;`, `<` → `&lt;`, `>` → `&gt;`; остальной текст не кодировать | `slack-messaging-formatting-text.md:L178-L200` |
| Упоминания | Канал `<#C…>`, пользователь `<@U…>`, группа `<!subteam^ID>`, `<!here>`/`<!channel>`/`<!everyone>` | `slack-messaging-formatting-text.md:L206-L280` |
| Даты | `<!date^unix^{date} {time}\|запасной текст>` в часовом поясе читателя | `slack-messaging-formatting-text.md:L282-L333` |
| Автоподстановка | Не включать (`link_names` не передавать, `verbatim: true`): чужой текст с `@everyone` иначе станет упоминанием | `slack-messaging-formatting-text.md:L335-L367` |

LLM по умолчанию пишет обычный markdown, который в mrkdwn ломается; для него — блок `markdown` или `markdown_text`
(`slack-concepts-agent-design.md:L97`). Блок `markdown` понимает жирный, курсив, ссылки, списки, заголовки (все одного
размера), код с подсветкой, цитаты, `---`, таблицы, списки задач; картинки превращаются в ссылки; суммарно
12 000 символов на все markdown-блоки сообщения; `block_id` не сохраняется; один блок может превратиться в несколько
(`slack-block-markdown.md:L37-L45`, `L49-L182`, `L205`).

## 6. Block Kit

| Блок / элемент | Лимиты и правила | Ссылка |
|---|---|---|
| Сообщение | 50 блоков на сообщение (`msg_blocks_too_many`); при потоке ещё 50 в `stopStream` | `slack-method-chat-startstream.md:L472-L474`, `slack-method-chat-stopstream.md:L192` |
| `block_id` | До 255 символов; при правке сообщения — новый `block_id` | `slack-block-actions.md:L45`, `slack-block-plan.md:L53` |
| `actions` | До 25 элементов: кнопки, меню, overflow, дата | `slack-block-actions.md:L37` |
| `button` | `text` — только `plain_text`, до 75 (обрезается около 30); `action_id` до 255, уникален в блоке; **`value` до 2000**; `url` до 3000 (всё равно приходит payload, нужно подтверждение); `style` `primary`/`danger`; `accessibility_label` до 75; только в `section` или `actions` | `slack-element-button.md:L41-L89`, `L320` |
| `button.agent_prompt` | Запрос к Slackbot до 4000 символов при клике, если у пользователя есть Slackbot AI; без него — обычный `block_actions` | `slack-element-button.md:L93-L105`, `L314-L318` |
| `context_actions` | До 5 элементов: `feedback_buttons` и `icon_button` | `slack-block-context-actions.md:L37` |
| `feedback_buttons` | Обязательны `positive_button` и `negative_button`; `text` до 75, `value` до 2000, `action_id` до 255; только внутри `context_actions` | `slack-element-feedback-buttons.md:L33-L95` |
| `plan` | `title`, `tasks` (до 50, уникальные `task_id`) | `slack-block-plan.md:L33-L47`, `L59-L61` |
| `task_card` | `task_id`, `title`, `status` (`in_progress`/`complete`/`error`), `details`/`output` — по одному `rich_text`, `sources`, `icon`, `hide_title` | `slack-block-task-card.md:L25-L107` |
| `table` | До 100 строк по 20 ячеек (`rich_text`, `raw_text`, `raw_number`); `column_settings` до 20; не более 10 000 символов на таблицу **и на сообщение** | `slack-block-table.md:L45-L53`, `L85-L87` |
| `markdown` | См. 5.4 | `slack-block-markdown.md:L37` |
| Прочее | Список блоков: alert, card, carousel, data table, data visualization, section, context, header, image, rich text, video и др. | `slack-block-kit-blocks.md:L17-L41` |

Запасной вариант: при `blocks` текст `text` показывается в уведомлениях и читалкам экрана
(`slack-method-chat-postmessage.md:L205-L216`). У `section` есть `expand: true` — длинный текст без «see more»
(`slack-concepts-agent-design.md:L95`). Лимит блоков в модалках (часто называемые 100) в скачанных страницах не указан.

## 7. Интерактив

- Payload интерактива по HTTP — `application/x-www-form-urlencoded` с параметром `payload` (JSON); тип по `type`:
  `block_actions`, `shortcut`/`message_actions`, `view_submission`, `view_closed`
  (`slack-interactivity-handling.md:L61-L70`). В Socket Mode — конверт `type: "interactive"`, внутри `block_actions` с
  `user`, `channel`, `container.message_ts`, `message`, `response_url`, `trigger_id`, `actions[]` (`action_id`,
  `block_id`, `value`, `action_ts`); подтверждение — только `envelope_id` (`slack-events-api-using-socket-mode.md:L471-L537`).
- Подтверждение **в течение 3 с**, иначе пользователь видит ошибку (`slack-interactivity-handling.md:L89-L93`;
  `slack-element-button.md:L316`).
- `response_url`: до 5 ответов за 30 мин; по умолчанию эфемерно; `response_type: in_channel`; в тред — `in_channel`,
  `thread_ts`, `replace_original: false`; `replace_original: true` — заменить исходное; `delete_original: true` —
  удалить; обходит права публикации в канале; дольше 30 мин — обычным `chat.postMessage`
  (`slack-interactivity-handling.md:L95-L204`).
- `trigger_id` живёт 3 с и одноразовый (`trigger_expired`, `trigger_exchanged`) (`slack-interactivity-handling.md:L206-L214`).
- Slash-команды: payload `command`, `text`, `user_id`, `channel_id`, `team_id`, `response_url`, `trigger_id`,
  `api_app_id` (`slack-interactivity-slash-commands.md:L118-L179`); подтверждение за 3000 мс, иначе
  `operation_timeout` (`L197-L203`); в теле подтверждения можно сразу ответить текстом или блоками,
  `response_type` по умолчанию `ephemeral`, `in_channel` покажет и команду (`L205-L253`); ошибки — сообщением, не
  HTTP 500 (`L365-L378`); команды не имеют пространства имён — при совпадении вызывается установленная последней
  (`L102-L110`); «Escape channels, users, and links» превращает упоминания в `<@U…>`/`<#C…>` (`L79-L99`).
  В Socket Mode команда приходит конвертом `slash_commands`, ответ — в `payload` подтверждения
  (`slack-events-api-using-socket-mode.md:L420-L469`). В манифесте до 50 команд, имя до 32 символов с `/`,
  `url` необязателен (`slack-reference-app-manifest.md:L1119-L1163`).

## 8. Файлы

1. `files.getUploadURLExternal` (`files:write`, Tier 4, только form-urlencoded): `filename`, `length` (байты),
   необязательно `snippet_type`, `alt_txt` (до 1000) → `upload_url`, `file_id`
   (`slack-method-files-getuploadurlexternal.md:L57-L105`, `L125-L133`, `L164-L166`).
2. POST байтов (сырых или multipart) на `upload_url`; 200 — успех (`slack-method-files-getuploadurlexternal.md:L113-L117`).
3. `files.completeUploadExternal` (`files:write`, Tier 4): `files: [{id, title}]`, `channel_id` (без него файл
   приватный), `thread_ts` (корня, один канал), `initial_comment` (тогда `blocks` игнорируется); вызывается **один
   раз**, без него загрузка отбрасывается; ждать обработки не нужно — метод дождётся сам
   (`slack-method-files-completeuploadexternal.md:L85-L117`, `L139-L147`; `slack-method-files-getuploadurlexternal.md:L118-L119`).

Ошибки: `file_upload_size_restricted`, `file_uploads_disabled`, `file_uploads_except_images_disabled`,
`file_type_not_allowed` (`slack-method-files-getuploadurlexternal.md:L184-L198`). Для длинного текста Slack советует
сниппет-файл (`slack-method-chat-postmessage.md:L246`). **Скачивание файлов пользователя (`url_private` с bot token,
`files:read`) и предельный размер файла в скачанных страницах не описаны.**

## 9. Лимиты

- Лимиты — «на метод, на пространство, на приложение», окно — минута; уровни: Tier 1 — 1+/мин, Tier 2 — 20+,
  Tier 3 — 50+, Tier 4 — 100+, Special — свои; одинаковы для всех планов
  (`slack-web-api-rate-limits.md:L21-L57`, `L109-L117`).
- Превышение — HTTP 429 и `Retry-After` в секундах; блокируется только этот метод для этого пространства
  (`slack-web-api-rate-limits.md:L123-L136`). Проектировать под 1 запрос в секунду на метод, всплески временно
  допускаются (`L99-L103`).
- Сообщения — 1 в секунду на канал; при длительном превышении — ограничение, а всплески могут быть не показаны
  пользователю (`slack-web-api-rate-limits.md:L59-L63`, `L138-L142`).
- События — 30 000 доставок на пространство на приложение за 60 мин → `app_rate_limited`
  (`slack-web-api-rate-limits.md:L71-L75`, `L150-L166`).
- Методы без курсора получают более строгие лимиты (`slack-web-api-rate-limits.md:L119-L121`).

| Метод | Уровень | Ссылка |
|---|---|---|
| `chat.postMessage` | Special (~1/с на канал) | `slack-method-chat-postmessage.md:L73`, `L294-L296` |
| `chat.update`, `chat.delete` | Tier 3 | `slack-method-chat-update.md:L73`, `slack-method-chat-delete.md:L73` |
| `chat.postEphemeral` | Tier 4 | `slack-method-chat-postephemeral.md:L73` |
| `chat.startStream` / `appendStream` / `stopStream` | Tier 2 / Tier 4 / Tier 2 | `slack-method-chat-startstream.md:L62`, `slack-method-chat-appendstream.md:L62`, `slack-method-chat-stopstream.md:L62` |
| `agents.sessions.setStatus` / `rename` | Special / Tier 3 | `slack-method-agents-sessions-setstatus.md:L69`, `slack-method-agents-sessions-rename.md:L69` |
| `assistant.threads.setStatus` | 600/мин на приложение и команду | `slack-method-assistant-threads-setstatus.md:L158-L160` |
| `assistant.threads.setTitle` / `setSuggestedPrompts` | Tier 4 | `slack-method-assistant-threads-settitle.md:L69`, `slack-method-assistant-threads-setsuggestedprompts.md:L69` |
| `reactions.add` | Tier 3; `already_reacted`, `too_many_reactions` | `slack-method-reactions-add.md:L73`, `L150`, `L306` |
| `users.info` | Tier 4 | `slack-method-users-info.md:L71` |
| `auth.test` | Special, «сотни в минуту» | `slack-method-auth-test.md:L65`, `L134-L136` |
| `conversations.replies` | Tier 3, `limit` по умолчанию 1000 | `slack-method-conversations-replies.md:L71`, `L121-L125` |
| `files.getUploadURLExternal`, `files.completeUploadExternal` | Tier 4 | `slack-method-files-getuploadurlexternal.md:L71`, `slack-method-files-completeuploadexternal.md:L73` |
| `apps.connections.open` | Tier 3 | `slack-method-apps-connections-open.md:L65` |

**`conversations.history` и `conversations.replies` для коммерчески распространяемых приложений вне Marketplace**
(созданных после 2025-05-29 или новых установок) — Tier 1: 1 запрос в минуту и не больше 15 объектов. **Внутренние
приложения, сделанные для своего пространства, не затронуты**: 50+ запросов в минуту и до 1000 объектов
(`slack-changelog-2025-05-29-rate-limit-changes-for-non-marketplace-apps.md:L23-L42`, `L84-L88`). Меркурий ставится
владельцем в своё пространство — это внутреннее приложение.

## 10. Токены, scopes и манифест

### 10.1. Токены

| Токен | Префикс | Для чего | Ссылка |
|---|---|---|---|
| Bot token | `xoxb-` | Все вызовы Web API от имени бота; не привязан к человеку, переживает деактивацию установившего | `slack-authentication-tokens.md:L67-L72` |
| App-level token | `xapp-` (с ротацией — `xoxe.xapp-`) | `apps.connections.open`; по умолчанию не истекает; ротация включается `settings.app_level_token_rotation_enabled` и выключиться не может; значения показываются один раз | `slack-authentication-tokens.md:L59-L61`, `L128-L149` |
| User token | `xoxp-` | Действия от имени пользователя — нам не нужен | `slack-authentication-tokens.md:L95-L101` |
| Config token | `xoxe.xoxp-` | `apps.manifest.*`; живёт 12 ч, обновляется `tooling.tokens.rotate` | `slack-app-manifests.md:L53-L95` |
| Signing secret | — | Только для HTTP-режима | `slack-authentication-verifying-requests.md:L62-L64` |

`auth.test` без scopes проверяет токен и возвращает, кто «я» (`slack-method-auth-test.md:L57`, `L77-L81`).

### 10.2. Scopes

| Scope | Что даёт | Ссылка |
|---|---|---|
| `chat:write` | `chat.postMessage`/`update`/`delete`/`postEphemeral`, потоки, `agents.sessions.*`, события сессий | `slack-method-chat-postmessage.md:L57-L61`, `slack-method-chat-startstream.md:L50-L54`, `slack-ai-agent-sessions.md:L19` |
| `im:history` | `message.im`, `conversations.replies` в личке | `slack-event-message-im.md:L21`, `slack-method-conversations-replies.md:L61` |
| `channels:history`, `groups:history`, `mpim:history` | `message.channels`/`groups`/`mpim` и история | `slack-event-message.md:L19-L27` |
| `app_mentions:read` | `app_mention` (на странице события написано `app_mentions.read`) | `slack-event-app-mention.md:L21`, `slack-events-api-using-socket-mode.md:L55`, `L104-L107` |
| `users:read` | `users.info`; e-mail — ещё `users:read.email` | `slack-method-users-info.md:L61`, `L166-L172` |
| `files:write` | Загрузка файлов | `slack-method-files-getuploadurlexternal.md:L61` |
| `reactions:write` | `reactions.add` | `slack-method-reactions-add.md:L61` |
| `commands` | Slash-команды (есть в образце манифеста) | `slack-reference-app-manifest.md:L122-L130` |
| `assistant:write` | Агент: верхняя навигация, пометка, `app_context_changed`, `setTitle`/`setSuggestedPrompts`, вкладка Tasks | `slack-ai-developing-agents.md:L25`, `slack-event-app-context-changed.md:L21`, `slack-changelog-2026-11-18-agent-tasks-tab.md:L26` |
| `chat:write.customize` (по желанию) | Своё имя и иконка в сообщениях, файлах и сессиях | `slack-method-chat-postmessage.md:L306-L318`, `slack-method-agents-sessions-setstatus.md:L107-L117` |
| `chat:write.public` (по желанию) | Писать в публичные каналы без приглашения | `slack-method-chat-postmessage.md:L298-L302` |
| `files:read`, `im:read`, `im:write` | **В скачанных страницах не описаны** (`files:read` — только пример в руководстве по событиям) | `slack-events-api.md:L65` |

### 10.3. Манифест

Поля, нужные Меркурию (все из `slack-reference-app-manifest.md`):

| Поле | Правило | Ссылка |
|---|---|---|
| `features.agent_view.agent_description` | Обязательно, если есть `agent_view`; до 300 символов | `L819-L847` |
| `features.agent_view.suggested_prompts` | До 4, `title` + `message` | `L849-L857` |
| `features.app_home.messages_tab_enabled` / `messages_tab_read_only_enabled` | Вкладка Messages и возможность писать в неё | `L789-L807` |
| `features.app_home.agent_tasks_enabled` | Вкладка Tasks; включена, пока не `false` | `L809-L817` |
| `features.bot_user.display_name` | До 80 символов; username выводится из него (до 21 символа) | `L899-L927` |
| `features.slash_commands[]` | До 50; `command` до 32; `url` необязателен | `L1119-L1177` |
| `oauth_config.scopes.bot` | До 255 | `L1301-L1309` |
| `settings.event_subscriptions.bot_events` | До 100 событий; `request_url` не нужен в Socket Mode | `L1393-L1421` |
| `settings.interactivity.is_enabled` | Обязательно при блоке `interactivity` | `L1453-L1471` |
| `settings.socket_mode_enabled` | Socket Mode | `L1503-L1511` |
| `settings.token_rotation_enabled`, `app_level_token_rotation_enabled` | Ротация токенов | `L1383-L1391`, `L1513-L1521` |

Проверка манифеста: «Event Subscription requires either Request URL or Socket Mode Enabled», «Interactivity requires
Socket Mode enabled» (`slack-app-manifests.md:L129-L150`). Новые scopes применяются к установке только после
переустановки (`slack-app-manifests.md:L39`).

Минимальный скелет — собран только из полей выше и образца Socket Mode (`slack-events-api-using-socket-mode.md:L95-L116`):

```yaml
_metadata:
  major_version: 1
display_information:
  name: Mercurius
features:
  app_home:
    home_tab_enabled: false
    messages_tab_enabled: true
    messages_tab_read_only_enabled: false
    agent_tasks_enabled: false        # вкладку Tasks пока не поддерживаем
  agent_view:
    agent_description: "Personal assistant of the owner"   # ≤ 300
    suggested_prompts:                                     # ≤ 4
      - title: "What can you do?"
        message: "What can you do?"
  bot_user:
    display_name: Mercurius
    always_online: true
  slash_commands:
    - command: /mercurius                                  # ≤ 32, url не нужен в Socket Mode
      description: "Commands of the assistant"
      should_escape: true
oauth_config:
  scopes:
    bot:
      - chat:write
      - im:history
      - app_mentions:read
      - channels:history
      - groups:history
      - mpim:history
      - users:read
      - files:write
      - reactions:write
      - commands
      - assistant:write
settings:
  event_subscriptions:
    bot_events:
      - message.im
      - message.channels
      - message.groups
      - message.mpim
      - app_mention
      - app_home_opened
      - agent_session_stopped
      - agent_session_title_changed
      - app_context_changed
  interactivity:
    is_enabled: true
  org_deploy_enabled: false
  socket_mode_enabled: true
  token_rotation_enabled: false
```

`files:read` (скачивание вложений) и `chat:write.customize` добавляются, если понадобятся; первое — проверить вживую
(раздел 13).

## 11. Бесплатный план и песочница

Что сказано **дословно**:

- «Developing and using some AI features require a paid plan, despite being visible in the app settings on any plan»;
  без платного плана — Developer Program и бесплатная «fully-featured sandbox» (`slack-ai-developing-agents.md:L15-L17`).
  **Какие именно функции платные — не перечислено** ни здесь, ни в других скачанных страницах.
- Песочница — Enterprise-окружение без доплаты; базовую может создать любой участник Developer Program, расширенные
  функции — при платном плане (пространство старше 30 дней) или после ввода карты (списаний нет)
  (`slack-developer-sandboxes.md:L15-L17`, `L96`, `L199-L207`).
- Лимиты песочницы: до 10 за 30 дней, 2 активных, полгода жизни (базовая — месяц), до 5 пространств (базовая — 2),
  8 полноправных участников, 20 интеграций на пространство, нельзя распространять сторонние приложения; **политика
  сообщений и файлов — как у Free** (`slack-developer-sandboxes.md:L106-L143`, `L147-L159`). Slackbot AI — уровня
  Enterprise (`L50-L52`).
- Лимиты Web API одинаковы для всех планов (`slack-web-api-rate-limits.md:L115`).
- `message_limit_exceeded`: «Members on this team are sending too many messages» со ссылкой на «Usage limits for free
  workspaces» — числа в документации API нет (`slack-method-chat-postmessage.md:L502-L504`,
  `slack-method-chat-startstream.md:L424-L426`).
- `feature_disabled` у `agents.sessions.*`: «The agent tasks feature is not enabled for this workspace»
  (`slack-method-agents-sessions-setstatus.md:L300-L302`).

**Чего нет:** доступны ли на Free `agent_view`, сессии, потоковые методы, блоки `plan`/`task_card`,
`app_context_changed`, вкладка Tasks; какие ошибки вернут методы, если функция платная (кроме `feature_disabled`);
лимиты сообщений и хранения истории на Free. Значит, адаптер не может полагаться на список возможностей: каждая
«агентская» функция включается по факту — первый вызов, при `feature_disabled`, `missing_scope`,
`messages_tab_disabled`, `invalid_chunks`, `invalid_blocks`, `channel_type_not_supported` и неизвестной ошибке —
запоминаем, что функция недоступна в пространстве, и переходим на запасной путь: поток → `chat.postMessage` и
`chat.update`; сессия → реакция или `assistant.threads.setStatus`; `markdown_text` → mrkdwn в `text`; plan-блок →
текстовый список.

## 12. Выводы для Меркурия

| Наша абстракция | Slack | Ссылка |
|---|---|---|
| Транспорт | Socket Mode: `apps.connections.open` с `xapp-`, подтверждать конверт сразу, держать 2 соединения на время `warning`/`refresh_requested`, переподключение без потерь; HTTP — запасной | разделы 2.1–2.2 |
| Идентификатор чата | `team_id` + ID канала (`D…` личка, `C…` канал, `G…` группа) | `slack-events-api.md:L168-L172`, `slack-method-chat-update.md:L85-L87` |
| Тред | `thread_ts` корня; ответ в треде — по `thread_ts`, корень — `thread_ts == ts` | `slack-messaging-retrieving.md:L445-L453`, `slack-method-chat-postmessage.md:L171-L173` |
| Дедупликация | `event_id` / `envelope_id`, свои сообщения — по `bot_id`/`bot_message` | разделы 2.3, 3 |
| Максимальная длина | `text` ≤ 4000 надёжно (40 000 — обрезка), `markdown_text` и markdown-блоки ≤ 12 000, поток ≤ 12 000 суммарно | `slack-method-chat-postmessage.md:L242-L246`, `L133-L135`; `slack-method-chat-startstream.md:L246-L250` |
| Диалект разметки | Ответ модели — `markdown_text` (обычный markdown); запасной — mrkdwn с экранированием `& < >`; упоминания `<@U…>`, ссылки `<url\|текст>` | раздел 5.4 |
| Данные кнопки | `value` ≤ 2000, `action_id` ≤ 255, текст ≤ 75 | `slack-element-button.md:L41-L65` |
| Нативный поток | Есть: 10 мин, 12 000 символов, `startStream`/`stopStream` Tier 2 — один поток на ответ, без частых новых | раздел 5.3 |
| Статус «думаю» | `agents.sessions.setStatus(processing)` без своего текста, явно снимать; или `assistant.threads.setStatus` со своим текстом через мост; или реакция | разделы 4.2–4.3 |
| Остановка | `agent_session_stopped` → отмена задачи агента | `slack-event-agent-session-stopped.md:L29-L37` |
| Ожидание ответа человека | `suspended` при вопросе и подтверждении | `slack-method-agents-sessions-setstatus.md:L156-L164` |
| Реакции | `reactions.add`, Tier 3 | `slack-method-reactions-add.md:L61-L91` |
| Эфемерные | `chat.postEphemeral` (не гарантирована доставка) — подтверждения и ошибки в каналах | `slack-method-chat-postephemeral.md:L171-L175` |
| Правка и удаление | Только свои; правку не чаще раза в 3 с | раздел 5.2 |
| Файлы | Трёхшаговая загрузка; приём — проверить | раздел 8 |
| Подтверждения | `actions` с кнопками `primary`/`danger`; ответ на клик — подтверждение ≤ 3 с, дальше `chat.update` | разделы 6–7 |
| Отзыв | `context_actions` + `feedback_buttons` в `blocks` `stopStream` | `slack-method-chat-stopstream.md:L92-L94`, `slack-ai-developing-agents.md:L534-L564` |
| Контекст | `app_context` в `message.im` — что пользователь смотрит | `slack-ai-developing-agents.md:L495-L513` |

**Проверить вживую** (на пространстве Free и в базовой песочнице): доступны ли `agent_view`, сессии, потоки и
plan/task-блоки или приходит `feature_disabled`/иное; срок подтверждения конверта Socket Mode и повторы при его
пропуске; приходят ли повторы с тем же `event_id`; рендер таблиц и заголовков `markdown_text`; скачивание
`url_private` bot token-ом и нужен ли `files:read`; кнопки отзыва в `stopStream`; поведение `chat.postMessage` с ID
пользователя в `channel`; порог `message_limit_exceeded` на Free.

## 13. Чего в документации нет, противоречия

**Нет в скачанных страницах:**

- Scope app-level token для Socket Mode (`connections:write`) — нигде не назван; `apps.connections.open` пишет «No scopes
  required» (`slack-method-apps-connections-open.md:L57`).
- Срок подтверждения конверта в Socket Mode и правила повторов для него (`slack-events-api-using-socket-mode.md:L382-L395`).
- Совет по дедупликации — есть только уникальность `event_id` (`slack-events-api.md:L192-L196`).
- Скачивание файлов (`url_private`), предельный размер файла, scopes `files:read`, `im:read`, `im:write`.
- Лимит блоков в модалках; общий лимит 50 блоков на сообщение назван только в ошибках потоковых методов.
- Перечень платных AI-функций и поведение API на Free (раздел 11).

**Противоречия и неточности:**

1. Тип задачи в потоке: в полном примере `{"type":"task","id":…,"text":…}` (`slack-ai-developing-agents.md:L797-L799`),
   в справке — `{"type":"task_update","id":…,"title":…}` (`slack-method-chat-startstream.md:L153-L180`). Верить справке.
2. Статус `pending`: есть у `task_update` в `startStream` (`slack-method-chat-startstream.md:L169`) и в примере
   plan-блока (`slack-ai-developing-agents.md:L369-L371`), но нет у `appendStream` (`slack-method-chat-appendstream.md:L129`)
   и у `task_card` (`slack-block-task-card.md:L53`).
3. `chat.stopStream` в примере получает `text` (`slack-ai-developing-agents.md:L902`), а в списке аргументов `text` нет
   (`slack-method-chat-stopstream.md:L64-L110`).
4. Предложенные запросы: пример руководства передаёт `thread_ts` (`slack-ai-developing-agents.md:L101-L120`), справка
   говорит, что с `thread_ts` вызов агентского приложения молча не сработает
   (`slack-method-assistant-threads-setsuggestedprompts.md:L105`).
5. Статус: у `assistant.threads.setStatus` — снимается сам при ответе, таймаут 2 мин
   (`slack-method-assistant-threads-setstatus.md:L91`, `L133`); у сессий — не снимается, таймаут 1 ч
   (`slack-ai-agent-sessions.md:L54-L56`, `slack-ai-developing-agents.md:L491-L493`); мост делает пустой статус
   `active` (`slack-ai-migrating-to-agent-messaging.md:L70`).
6. `agents.sessions.create` упомянут в обзоре (`slack-concepts-agent-design.md:L25`), но нигде не описан; руководство
   по сессиям называет методы `agent_sessions.*` (`slack-ai-agent-sessions.md:L15`), справка — `agents.sessions.*`.
7. `chat.postMessage` с ID пользователя `U…`: одно место — сообщение в App Home (личка с ботом)
   (`slack-method-chat-postmessage.md:L288-L292`, `L274`), другое — в личку пользователя со Slackbot (`USLACK`)
   (`L320`, `slack-messaging-sending.md:L523`). Писать в `D…` из события.
8. Scope `app_mentions.read` на странице события (`slack-event-app-mention.md:L21`) против `app_mentions:read` в
   манифесте (`slack-events-api-using-socket-mode.md:L107`).
9. `team_id`: у `agent_session_stopped` — только в конверте (`slack-ai-agent-sessions.md:L136`), у
   `agent_session_title_changed` — и в самом событии (`slack-ai-agent-sessions.md:L148`).
10. Базовая песочница: «живёт месяц» (`slack-developer-sandboxes.md:L110`, `L239`) против «архивируется после месяца
    бездействия» (`L151`).
11. Socket Mode Slack советует для разработки, а для продакшена — HTTP (`slack-events-api-comparing-http-socket-mode.md:L73-L79`);
    наш выбор Socket Mode упирается в отсутствие публичного адреса и принимает этот риск.
12. Длина эфемерного сообщения — «4000 байт» (`slack-method-chat-postephemeral.md:L191`), обычного — «4000 символов»
    (`slack-method-chat-postmessage.md:L244`).
13. `feature_disabled` объяснён как «agent tasks feature» (`slack-method-agents-sessions-setstatus.md:L302`) — неясно,
    речь о вкладке Tasks или о сессиях вообще.
14. Версии манифеста: образец Socket Mode — `major_version: 1` (`slack-events-api-using-socket-mode.md:L96-L97`),
    справка — `major_version: 2, minor_version: 1` (`slack-reference-app-manifest.md:L25-L27`).

## Скачано с набором, строк не цитирует

Ревизия 2026-12-15: эти статьи набора `slack-*` — обзорные и заметки журнала изменений; построчно конспект опирается
на руководства по сессиям, событиям и методам. Остаются как вход в документацию и след новых возможностей.

- `docs/slack-ai-overview.md`, `docs/slack-ai-agents.md`, `docs/slack-ai-agent-quickstart.md` — обзор агентов в
  Slack, как их строить, первый агент.
- `docs/slack-changelog-2026-02-11-task-cards-plan-blocks.md` — шаги размышления агента карточками задач и блоками
  плана (у нас шаги идут в стрим ответа `chat.startStream`).
- `docs/slack-changelog-2026-07-02-app-context.md` — контекст агента (`app context`): то, что Slack сам передаёт агенту
  о месте разговора.
