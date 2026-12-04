---
title: "python-slack-sdk — официальный Python SDK Slack: Socket Mode, Web API, стриминг, загрузка файлов"
type: repository
source: https://github.com/slackapi/python-slack-sdk
local: references/python-slack-sdk/
commit: 401d15c
reviewed: 2026-12-04
---

# python-slack-sdk — официальный Python SDK Slack

Формат ссылок: `<файл>:L<от>-L<до> (имя)` — сокращение от
`references/python-slack-sdk/slack_sdk/<файл>@401d15c:L<от>-L<до>`; в коде Меркурия ссылка пишется полностью, с
префиксом `ref:`. Документация Slack, на которую опираются выводы, скачана в `docs/slack-*.md` (ссылки — по строкам).
Репозиторий большой (Web API, OAuth, SCIM, Audit Logs, модели Block Kit, вебхуки); **Меркурию нужны пять мест**:
`socket_mode/`, `web/` (база клиента, стрим, загрузка файлов), `http_retry/`, `signature/` и пределы в
`models/blocks/`. Остальное не читалось.

## 1. Зачем Меркурию

Адаптер Slack в Меркурии пишется на PHP (AMPHP): Socket Mode, одно рабочее пространство, бесплатный план. Готовой
PHP-библиотеки уровня официального SDK нет, поэтому SDK — образец поведения, которое Slack ждёт от клиента: как
получать адрес WebSocket и переподключаться, как подтверждать конверты, как повторять запросы Web API, как
вести стрим ответа (`chat.startStream` → `appendStream` → `stopStream`) и как загружать файлы (v2). Образец
использования поверх SDK — [slack-support-agent.md](slack-support-agent.md); сводка возможностей мессенджеров —
[messengers-capabilities.md](messengers-capabilities.md).

## 2. Карта нужных модулей

| Что | Где | Зачем смотреть |
|---|---|---|
| Общая логика Socket Mode (async) | `socket_mode/async_client.py` (172 строки) | получение адреса, переподключение под замком, очередь и разбор сообщений, вызов слушателей |
| Общая логика Socket Mode (sync) | `socket_mode/client.py` (159) | то же на потоках; пул слушателей |
| Реализация на aiohttp | `socket_mode/aiohttp/__init__.py` (465) | **образец для AMPHP**: свой ping/pong, обнаружение «зависшего» соединения, монитор сессии |
| Реализация без зависимостей | `socket_mode/builtin/client.py` (294), `builtin/connection.py` | свой разбор кадров WebSocket, `check_state` |
| Реализация на `websockets` | `socket_mode/websockets/__init__.py` | то же, `ping_interval` по умолчанию 10 с (`L88`) |
| Конверт и ответ | `socket_mode/request.py` (57), `socket_mode/response.py` (28) | поля конверта и форма подтверждения |
| База Web API | `web/async_base_client.py`, `web/async_internal_utils.py`, `web/internal_utils.py` | адрес, заголовки, цикл повторов, проверка `ok` |
| Повторы | `http_retry/` | обработчики: соединение, 429, 5xx; интервалы и джиттер |
| Стрим ответа | `web/async_chat_stream.py`, `web/async_client.py:L3804-L3880 (chat_stream)` | буфер, порядок вызовов |
| Куски стрима | `models/messages/chunk.py` | `markdown_text`, `plan_update`, `task_update`, `blocks` |
| Загрузка файлов v2 | `web/async_client.py:L4982-L5134` | три шага |
| Подпись запросов | `signature/__init__.py` (95) | HMAC-SHA256 `v0:` |
| Пределы блоков | `models/blocks/block_elements.py`, `models/blocks/blocks.py` | проверка длин до отправки |

## 3. Socket Mode

### 3.1. Протокол (по документации Slack)

- Адрес WebSocket не постоянный: его выдаёт `apps.connections.open` по токену уровня приложения (`xapp-`), и он
  регулярно обновляется (`docs/slack-events-api-using-socket-mode.md:L19`, `L237-L245`).
- После подключения приходит `hello` с `num_connections` и `debug_info.approximate_connection_time` (сек) — сколько
  примерно проживёт соединение (`…socket-mode.md:L287-L305`). Параметр `&debug_reconnects=true` к адресу сокращает
  жизнь соединения до 360 с — для проверки переподключений (`L285`).
- До 10 соединений одновременно; конверт может прийти в любое из них (`L309-L311`).
- `disconnect` с `reason`: `link_disabled` — Socket Mode выключили в настройках (`L325-L336`); `warning` — примерно за
  10 с до разрыва (`L339-L349`); `refresh_requested` — плановое обновление, ждать его нужно «раз в несколько часов»
  даже без предупреждения (`L337`, `L351-L361`).
- Конверт: `type`, `envelope_id`, `payload`, `accepts_response_payload` (`L370-L380`); подтверждать нужно **каждый** конверт, иначе Slack повторит
  (`L382`); подтверждение — отправить в сокет `{"envelope_id": …}` и, если `accepts_response_payload`, `payload` с
  ответом (`L384-L395`). Проверять подпись в сокете не нужно — соединение уже аутентифицировано (`L386`). Срок
  на ответ в странице Socket Mode не назван; для HTTP-событий — 3 с, затем три повтора (`docs/slack-events-api.md:L305`),
  — берём его же.

### 3.2. Как это сделано в SDK

| Шаг | Где | Суть |
|---|---|---|
| Адрес | `socket_mode/async_client.py:L43-L58 (issue_new_wss_url)` | `apps.connections.open`; на `ratelimited` ждёт `Retry-After` (по умолчанию 30 — Tier 1) и повторяет, остальные ошибки пробрасывает |
| Переподключение | `async_client.py:L72-L92 (connect_to_new_endpoint)` | замок `connect_operation_lock` с ожиданием 5 с; новый адрес и `connect()` — только если `force` или замок взят и соединения нет. Защищает от двойного переподключения из монитора и приёмника |
| Разбор входящего | `async_client.py:L132-L138 (process_message)` | JSON, если начинается с `{`; **каждое сообщение — в отдельной задаче** (`asyncio.ensure_future`), чтобы медленный слушатель не держал очередь |
| `disconnect` | `async_client.py:L148-L150` | **любая** причина → `connect_to_new_endpoint(force=True)`; `reason` не различается, `warning` тоже ведёт к немедленной замене соединения |
| `hello` | — | SDK его не обрабатывает (поиск `hello` по `socket_mode/` пуст): сообщение уходит слушателям как есть |
| Слушатели | `async_client.py:L152-L165` | два вида: сырые сообщения и `SocketModeRequest` (только когда есть `type`, `envelope_id`, `payload` — `request.py:L40-L51`); исключение слушателя логируется и не ломает цикл |
| Подтверждение | `async_client.py:L101-L105`, `response.py:L24-L28` | `{"envelope_id", "payload"?}`; **SDK сам не подтверждает** — это делает слушатель (в Bolt — `ack()`) |
| Повтор доставки | `request.py:L11-L12`, `L47-L49` | `retry_attempt`, `retry_reason` из конверта — для отбрасывания дублей |
| Конкурентность (sync) | `socket_mode/client.py:L113-L120`, `builtin/client.py:L80`, `L135` | слушатели — в `ThreadPoolExecutor(concurrency=10)`; `disconnect` обрабатывается в потоке разбора, до пула |

### 3.3. Ping/pong и «зависшее» соединение (aiohttp — образец для AMPHP)

| Что | Где | Суть |
|---|---|---|
| Умолчания | `aiohttp/__init__.py:L71-L84` | `ping_interval=5` с, `auto_reconnect_enabled=True`; `aiohttp` с `autoping=False`, `heartbeat=ping_interval` (`L381-L387`) |
| Монитор | `L139-L212 (monitor_current_session)` | раз в `ping_interval`: ping с полезной нагрузкой `sdk-ping-pong:<время>`; если сессия закрыта или pong не приходил `≥ 4 × ping_interval` (`L315-L319 is_ping_pong_failing`) — `stale = True` и переподключение |
| Приёмник | `L214-L313 (receive_messages)` | TEXT → очередь; CLOSE → переподключение при `auto_reconnect`; PING → pong с теми же данными; PONG → разбор времени из `sdk-ping-pong:` в `last_ping_pong_time` |
| Ошибки приёма | `L303-L309` | ошибка соединения — пауза `ping_interval`; иная — пауза, растущая с числом подряд идущих ошибок (1, 2, 3… с) |
| Подключение | `L347-L417 (connect)` | **сначала закрыть старую сессию** (иначе `too_many_websockets`, `L358-L363`), затем новый адрес при необходимости, первый ping сразу, пересоздать монитор и приёмник; при неудаче — пауза `ping_interval` и снова |
| Привязка задач к сессии | `L140-L156`, `L215-L231` | монитор и приёмник запоминают свою сессию и выходят, когда текущая сменилась — защита от гонок между старой и новой |
| Отправка | `L425-L446 (send_message)` | при `ConnectionError` — одна повторная попытка под замком переподключения |
| Закрытие | `L448-L459 (close)` | `closed = True`, отменить разбор, монитор, приёмник |

Встроенная реализация повторяет ту же логику без aiohttp: `builtin/connection.py:L247-L290 (check_state)` — ping с
`session_id:время`, «зависло», если с последнего pong (или первого ping) прошло больше `4 × ping_interval` (`L276`).

## 4. Web API и повторы

| Что | Где | Суть |
|---|---|---|
| Адрес и таймаут | `web/async_base_client.py:L28-L34` | `https://slack.com/api/`, таймаут 30 с |
| Повторы по умолчанию | `async_base_client.py:L84`, `http_retry/builtin_async_handlers.py:L113-L114` | **только** обрыв соединения (`AsyncConnectionErrorRetryHandler`, одна попытка); 429 и 5xx — по желанию |
| Токен | `web/internal_utils.py:L104-L105`, `L166-L170` | `Authorization: Bearer <токен>`; поле `token` из параметров или JSON переносится в заголовок |
| JSON только в POST | `internal_utils.py:L148` | иначе `SlackRequestError` |
| Булевы параметры | `async_base_client.py:L199-L201` | `True/False` → `"1"/"0"` |
| Проверка ответа | `web/async_slack_response.py:L189-L202 (validate)` | успех — HTTP 200 и `ok: true` (или двоичное тело); иначе `SlackApiError` с ответом. Ошибки Slack приходят **с HTTP 200 и `ok: false`** |
| Цикл повторов | `web/async_internal_utils.py:L82-L215` | до 100 итераций «на всякий случай»; после ответа и после исключения перебираются обработчики, первый согласный готовит следующую попытку; заголовок `Authorization` в журнале скрыт (`L97-L99`) |
| Базовый обработчик | `http_retry/handler.py:L30-L82` | `max_retry_count=1`; пауза — от калькулятора интервалов |
| Интервал | `http_retry/builtin_interval_calculators.py:L23-L45`, `jitter.py:L21-L25` | `0.5 × 2^попытка` + случайно 0–1 с |
| 429 | `builtin_async_handlers.py:L52-L89` | ждать `Retry-After` + случайно 0–1 с (без заголовка — 1–2 с) |
| 5xx | `builtin_async_handlers.py:L92-L110` | повтор только на 500 и 503, одна попытка с backoff |
| Ошибки соединения | `builtin_async_handlers.py:L15-L49` | `ServerConnectionError`, `ServerDisconnectedError`, `ClientOSError` (сброс соединения); ошибка с ответом сервера не повторяется |
| Наборы | `http_retry/__init__.py:L22-L30` | `default_retry_handlers` — только соединение; `all_builtin_retry_handlers` — соединение и 429 |

Вывод для PHP: повторять 429 по `Retry-After` обязательно (бесплатный план и методы Tier 1–3), сетевые обрывы — один
раз, 500/503 — один раз с backoff; ошибку Slack определять по `ok`, а не по HTTP-коду. Для коммерчески распространяемых приложений вне Marketplace `conversations.history` и
`conversations.replies` ограничены 1 запросом в минуту и 15 объектами
(`docs/slack-changelog-2025-05-29-rate-limit-changes-for-non-marketplace-apps.md:L23`, `L35-L39`); приложение,
установленное в одно своё пространство, под это, по тексту, не попадает — но историю треда Меркурию лучше
хранить у себя, а не перечитывать.

## 5. Стриминг

| Что | Где | Суть |
|---|---|---|
| Фабрика | `web/async_client.py:L3804-L3880 (chat_stream)` | `buffer_size=256` по умолчанию; обязательны `channel`, `thread_ts` — стрим всегда ответ в треде |
| Состояние | `web/async_chat_stream.py:L70-L87` | буфер, состояние `starting → in_progress → completed`, `ts` сообщения |
| `append` | `async_chat_stream.py:L98-L152` | текст копится в буфере; сброс — когда буфер `≥ buffer_size` **или** переданы `chunks`; до сброса API не вызывается |
| Сброс | `async_chat_stream.py:L228-L253 (_flush_buffer)` | первый сброс — `chat.startStream` с `chunks` (буфер оборачивается в `MarkdownTextChunk`), дальше — `chat.appendStream` по `ts` |
| `stop` | `async_chat_stream.py:L154-L226` | если стрим ещё не начат — сначала `startStream`; затем `chat.stopStream` с остатком буфера, `chunks`, `blocks` (внизу итогового сообщения, например кнопки отзыва), `metadata`, `session_status`. После `completed` любые вызовы — `SlackRequestError` |
| Падение стрима | `async_chat_stream.py:L89-L96 (ts)` | `ts` пригоден для `chat.update`, если стрим истёк на стороне Slack |
| Предел текста | `async_chat_stream.py:L112-L113` | в SDK — «до 12 000 символов» в `markdown_text`; по документации Slack 12 000 — предел **всего стрима**, а не вызова (`docs/slack-method-chat-appendstream.md:L176`) |
| Срок жизни | `docs/slack-method-chat-startstream.md:L223-L225`, `L276` | стрим живёт не дольше 10 минут с `startStream`, `appendStream` срок не продлевает; длинный ответ — закрыть `stopStream(session_status="processing")` и открыть новый стрим в том же треде. SDK этого не делает |
| Пределы скорости | `docs/slack-method-chat-startstream.md:L62`, `docs/slack-method-chat-appendstream.md:L62` | `startStream` — Tier 2 (20+/мин), `appendStream` — Tier 4 (100+/мин); отсюда смысл буфера |
| В канале | `async_chat_stream.py:L58-L60` | `recipient_team_id` и `recipient_user_id` обязательны при стриме в канал |
| Вид задач | `async_client.py:L3745` | `task_display_mode`: `timeline` (по одной) или `plan` (все вместе) |
| Куски | `models/messages/chunk.py:L51-L159` | `markdown_text`; `plan_update` (`title`); `task_update` (`id`, `title`, `status` ∈ `pending`/`in_progress`/`complete`/`error`, `details`, `output`, `sources`); `blocks` |
| Статус треда | `web/async_client.py:L2833-L2861 (assistant_threads_setStatus)` | `status` и `loading_messages` (сменяющиеся строки) — индикатор «думает» до первого текста |

## 6. Загрузка файлов (v2)

`web/async_client.py:L4982-L5084 (files_upload_v2)`:

1. Для каждого файла — `files.getUploadURLExternal` (`filename`, `length`, `alt_txt`, `snippet_type`; параметры
   формы, не JSON — `L5086-L5107`) → `file_id`, `upload_url` (`L5042-L5052`).
2. Для каждого — `POST` сырых байтов на `upload_url` тем же циклом повторов (`web/async_base_client.py:L229-L247`);
   статус не 200 — ошибка (`L5055-L5071`).
3. Один `files.completeUploadExternal` на все файлы: `files` — JSON-строка `[{id, title}]`, `channel_id`,
   `initial_comment`, `thread_ts` (`L5074-L5084`, `L5109-L5134`). Без канала файл остаётся приватным.

Предел размера в SDK — 1 ГБ (`web/internal_utils.py:L321`); проверяется только для пути к файлу (`L329-L336`).
`filetype` больше не поддерживается (`async_client.py:L5018-L5021`).

## 7. Проверка подписи

Для HTTP-событий; в Socket Mode подписи нет, но модуль нужен, если адаптер перейдёт на HTTP. `signature/__init__.py`:
заголовки `X-Slack-Request-Timestamp`, `X-Slack-Signature` без учёта регистра (`L44-L57`); отметка времени не старше
5 минут (`L69-L70`); подпись — `v0=` + hex HMAC-SHA256 секрета подписи над `v0:<timestamp>:<тело>` (`L77-L90`);
сравнение за постоянное время (`L75`). Совпадает с `docs/slack-authentication-verifying-requests.md`.

## 8. Пределы Block Kit в моделях

SDK проверяет длины до отправки валидаторами `@JsonValidator`. Нужные адаптеру:

| Элемент | Где | Предел |
|---|---|---|
| `action_id` любого интерактивного элемента | `models/blocks/block_elements.py:L102`, `L130-L132` | 255 |
| Кнопка: текст / `url` / `value` / `agent_prompt` | `block_elements.py:L186-L191`, `L274-L296` | 75 / 3000 / 2000 / 4000 |
| `placeholder` | `block_elements.py:L137` | 150 |
| `block_id` | `models/blocks/blocks.py:L44`, `L70-L72` | 255 |
| `section`: текст / поля | `blocks.py:L146-L147` | 3000 / 10 |
| `actions`: элементов | `blocks.py:L321-L323` | 25 |

## 9. Что берём / от чего отступаем

**Берём:**

- Получение адреса через `apps.connections.open` с ожиданием `Retry-After` на `ratelimited`
  (`socket_mode/async_client.py:L43-L58`).
- Один замок на переподключение с проверкой «ещё не подключены», чтобы монитор и приёмник не открыли два соединения
  (`async_client.py:L72-L92`); закрывать старое соединение до открытия нового (`aiohttp/__init__.py:L358-L370`).
- Свой ping с отметкой времени и признак «зависло» при тишине дольше `4 × ping_interval` (`aiohttp/__init__.py:L170-L199`,
  `L315-L319`); задачи монитора и приёмника привязаны к своей сессии.
- Каждый конверт — в отдельной задаче (`async_client.py:L138`); ошибка обработчика не роняет цикл.
- Набор повторов Web API: обрыв — 1 раз, 429 — по `Retry-After` с джиттером, 500/503 — 1 раз с backoff; успех — по `ok`.
- Стрим с буфером и ленивым `startStream`; `stopStream` с блоками отзыва; запасной `chat.update` по `ts`.
- Трёхшаговая загрузка файлов и единый `completeUploadExternal` на пачку.

**Отступаем:**

- **Подтверждение конверта — сразу при получении, до обработки,** в самом адаптере, а не в слушателе: в SDK это
  обязанность слушателя (`async_client.py:L101-L105`), и медленная обработка рискует сроком 3 с. Ответная полезная
  нагрузка (`accepts_response_payload`) Меркурию не нужна — ответы идут через Web API.
- **`disconnect` различается по причине:** на `warning` и `refresh_requested` — открыть новое соединение и только
  потом закрыть старое (до 10 одновременно — `…socket-mode.md:L309`), чтобы не терять конверты; на `link_disabled` —
  остановиться и сообщить владельцу. SDK на любую причину рвёт и переподключается (`async_client.py:L148-L150`).
- **`hello` используем:** `approximate_connection_time` — ожидаемое время замены, `num_connections` — в журнал.
- **Дубли по `retry_attempt`** отбрасываются по `event_id` в адаптере; SDK их только передаёт.
- Без потоков и пула: на AMPHP — `async()` на конверт и лимит одновременных задач в коде.
- **Стрим с переходом:** счётчик символов и времени стрима в адаптере; у 12 000 символов или 10 минут — закрыть
  текущий стрим с `session_status=processing` и открыть следующий в том же треде (`docs/slack-method-chat-startstream.md:L276`).
  SDK лишь буферизует и об этих пределах не знает.
- **Буфер по времени, а не только по размеру:** SDK сбрасывает буфер только при 256 символах или кусках
  (`async_chat_stream.py:L141-L142`), и медленная модель долго ничего не показывает; добавить сброс по таймеру
  (порядка секунды), не чаще предела `appendStream`.
