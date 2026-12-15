---
title: "NVIDIA NIM (build.nvidia.com) — API моделей: чат, рассуждение, медиа, эмбеддинги, картинки, условия"
type: articles
source: https://docs.api.nvidia.com/nim/reference, https://build.nvidia.com
fetched: 2026-12-12
---

# NVIDIA NIM — API каталога build.nvidia.com

Конспект статей из `docs/` (скачаны 2026-12-12): `nvidia-nim-*.md` — справки `docs.api.nvidia.com` и страницы
моделей `build.nvidia.com` (обе отдают Markdown по адресу страницы с `.md`), `nvidia-build-*.md` — каталог речи.
Ссылки — `<файл>:L<строки>`. Как это легло в Меркуриус —
[Совместимые провайдеры](../../packages/llm/BRIEF.md#совместимые-провайдеры); что делает hermes —
[hermes-agent.md](hermes-agent.md), раздел о NVIDIA NIM.

## Кратко

Один ключ `nvapi-…` (программа разработчиков NVIDIA) открывает каталог из сотен моделей разных авторов по
API, похожему на OpenAI. Чат и эмбеддинги — на `integrate.api.nvidia.com/v1`, ранжирование и картинки — на
`ai.api.nvidia.com/v1` со своими путями на каждую модель. Схема тела у каждой модели своя и строгая, управление
рассуждением у каждого семейства своё. Доступ по ключу программы — для прототипов, не для продуктива.

## 1. Адреса и вход

| Что | Адрес | Где |
|---|---|---|
| Чат | `POST https://integrate.api.nvidia.com/v1/chat/completions` | `nvidia-nim-llm-apis.md:L13-L17`, `nvidia-nim-chat-nemotron-3-5-super-vl.md:L39-L60` |
| Эмбеддинги | `POST https://integrate.api.nvidia.com/v1/embeddings` | `nvidia-nim-embed-nemotron-3.md:L28-L32` |
| Ранжирование | `POST https://ai.api.nvidia.com/v1/retrieval/nvidia/llama-nemotron-rerank-1b-v2/reranking` — путь на каждую модель свой | `nvidia-nim-rerank-llama-nemotron.md:L33-L37` |
| Картинки | `POST https://ai.api.nvidia.com/v1/genai/black-forest-labs/flux.3-image-klein` — путь на каждую модель свой | `nvidia-nim-image-flux-3-klein.md:L32-L36` |
| Отложенный результат | `GET https://integrate.api.nvidia.com/v1/status/{requestId}` | `nvidia-nim-status-polling.md:L28-L42` |
| Речь | HTTP-справки нет: модели речи — контейнеры Riva (gRPC) | `nvidia-build-speech-catalog.md`, `nvidia-build-nemotron-transcribe.md:L50-L69` |

Вход везде один: `Authorization: Bearer <ключ>` (схема `Token`, `http` / `bearer`) —
`nvidia-nim-chat-nemotron-3-5-super-vl.md:L59-L78`. Списка моделей (`GET /v1/models`) в справке нет — он есть у
hermes (`doctor_connectivity.py`) и проверяется вживую.

## 2. Тело запроса чата: схема строгая и у каждой модели своя

`additionalProperties: false` у запроса и у сообщения — неизвестное поле нарушает схему
(`nvidia-nim-chat-nemotron-3-5-super-vl.md:L399-L403`, `L724-L728`). Общие поля: `model`, `messages`,
`temperature`, `top_p`, `max_tokens`, `seed`, `stream`, `stop`, `tools`, `tool_choice`, `parallel_tool_calls`,
`response_format`, `stream_options`.

| Модель | Усилие и рассуждение | `max_tokens` (умолчание / предел) | Где |
|---|---|---|---|
| `nvidia/nemotron-3.5-super-vl-120b-a12b` | `reasoning_effort`: `none` / `low` / `high`, умолчание `high`; `chat_template_kwargs` — запасной путь | 16 384 / 131 072 | `nvidia-nim-chat-nemotron-3-5-super-vl.md:L449-L466`, `L607-L610` |
| `nvidia/nemotron-3-ultra-550b-a55b` | `reasoning_effort`: `none` / `medium` / `high`, умолчание `high`; `reasoning_budget` (−1…32 768, умолчание 16 384) | 16 384 / 32 768 | `nvidia-nim-chat-nemotron-3-ultra.md:L319-L345` |
| `nvidia/nemotron-3.5-lightning-30b-a3b` | поля усилия нет: `chat_template_kwargs: {enable_thinking: false}` и `reasoning_budget` | 16 384 / 32 768 | `nvidia-nim-chat-nemotron-3-5-lightning.md:L102-L106`, `L407-L422` |
| `nvidia/nemotron-3-nano-omni-30b-a3b-reasoning` | только `reasoning_budget` | 65 536 / 65 536 | `nvidia-nim-chat-nemotron-3-nano-omni.md:L626-L648` |
| `deepseek-ai/deepseek-v4-pro` | `reasoning_effort`: `none` / `high` / `max`, умолчание `high` | 8 192 / 16 384 | `nvidia-nim-chat-deepseek-v4-pro.md:L314-L331` |
| `moonshotai/kimi-k3` | `reasoning_effort`: `low` / `high` / `max`, умолчание `max`; выключить нельзя | 16 384 / 65 536 | `nvidia-nim-chat-kimi-k3.md:L680-L693`, `L750-L758` |
| `z-ai/glm-5.3` | поля усилия в схеме нет | 1 024 по умолчанию | `nvidia-nim-chat-glm-5-3.md:L134-L141` |

Выводы:

- одного набора уровней на провайдера нет: уровень, которого нет в перечислении модели, — нарушение схемы; нужны
  правила по семействам (как у `nebius` и `zai` в наших пресетах);
- умолчание везде — полное рассуждение; агенту для дешёвых ролей его надо снижать явно;
- `max_tokens` по умолчанию у GLM — 1 024: без своего потолка ответ обрежется; потолки моделей разные, и запрос
  выше предела — нарушение схемы;
- `stream` у Super VL по умолчанию **true** (`nvidia-nim-chat-nemotron-3-5-super-vl.md:L486-L488`) — полный ответ
  запрашивается явным `stream: false`;
- usage в потоке — `stream_options.include_usage` (`L598`); в usage есть `prompt_tokens_details.cached_tokens` и
  `completion_tokens_details.reasoning_tokens` (`L806-L860`).

## 3. Сообщения, инструменты, рассуждение в ответе

- Роли: `developer`, `system`, `user`, `assistant`, `tool`, `function`; у сообщения — `content` (строка, список
  частей или `null`), `name`, `tool_call_id`, `tool_calls`, `reasoning_content` (`…super-vl.md:L724-L804`).
- `reasoning_content` приходит в ответе и в дельте потока (`L1025-L1107`) и допустим во входном сообщении — возврат
  рассуждения схемой разрешён; обязателен ли он — проверяется вживую.
- Инструменты: `tools[].function{name, description, parameters, strict}`, `tool_choice` — `auto` / `none` /
  `required` / функция, `parallel_tool_calls` по умолчанию `true` (`L927-L997`).
- `response_format`: `text`, `json_object`, `json_schema{name, strict, schema}`.
- `finish_reason`: `stop`, `length`, `tool_calls` (`L623-L678`).

## 4. Медиа в чате

| Часть | Форма | Где |
|---|---|---|
| Картинка | `{"type":"image_url","image_url":{"url","detail"}}`; про `data:` и пределы справка молчит | `…super-vl.md:L870-L905` |
| Видео | `{"type":"video_url","video_url":{"url"}}` — ссылка или data URI, MP4 и MOV с H.264 | `…super-vl.md:L906-L910` |
| Звук | только у `nemotron-3-nano-omni`: части `audio_url` и `input_audio` | `nvidia-nim-chat-nemotron-3-nano-omni.md:L715-L748` |

## 5. Ответы и ошибки

- **202** — «Result is pending»: заголовки `NVCF-REQID` (UUID) и `NVCF-STATUS`; результат забирается
  `GET /v1/status/{requestId}`, который сам может ответить 202 (`…super-vl.md:L150-L175`,
  `nvidia-nim-status-polling.md:L42-L100`). Интервала опроса справка не называет.
- **400** — `{message, type, code}` (`…super-vl.md:L999-L1023`).
- **422** и **500** — problem-details `{type, title, status, detail, instance, requestId}` (`L254-L296`).
- 401, 402, 403, 404, 429, кредиты и лимит частоты в справках не названы — раздел 8 (вживую).

## 6. Эмбеддинги, ранжирование, картинки

- **Эмбеддинги** (`nvidia/nemotron-3-embed-1b`): тело OpenAI плюс обязательное `input_type` — `passage` при
  индексации, `query` при поиске («failure to do so will result in large drops in retrieval accuracy»),
  `encoding_format`, `truncate` (`nvidia-nim-embed-nemotron-3.md:L46-L100`). Без `input_type` общий клиент
  эмбеддингов OpenAI с этими моделями не работает.
- **Ранжирование**: `{model, query: {text}, passages: [{text}], truncate}` → `rankings: [{index, logit}]`
  (`nvidia-nim-rerank-llama-nemotron.md:L150-L215`).
- **Картинки** (`flux.3-image-klein`): `{prompt, mode, width, height, cfg_scale, steps, seed, samples, image}` →
  `artifacts: [{base64, finishReason, seed}]`, `finishReason` — `SUCCESS` / `ERROR` / `CONTENT_FILTERED`; размеры
  — из перечисления, `samples` только 1 (`nvidia-nim-image-flux-3-klein.md:L160-L320`). Это не
  `POST /images/generations`: у каждой модели свой путь и свои поля (`nvidia-nim-visual-models-apis.md:L17-L108`).

## 7. Условия доступа

`nvidia-nim-product-faq.md:L68-L89`:

- участники программы разработчиков NVIDIA получают бесплатный доступ к адресам NIM «for prototyping»;
- доступ по программе — «for prototyping, research, development and testing purposes only»;
- продуктив — «any use of NIM for purposes other than development, testing, research or evaluation … including
  activity serving real end-users» — требует лицензии NVIDIA AI Enterprise.

Для Меркуриуса: ключ программы годится для проверки и личных опытов владельца агента; постоянная работа агента на
людей по этому ключу условиями не покрыта. Это говорится владельцу агента в `self_info` словами NVIDIA.

## 8. Проверено вживую

Разведка ключом программы разработчиков 2026-12-12, простыми запросами с сервера (выход — Германия), без прокси.
Где справка и ответ расходятся, верен ответ.

### 8.1. Каталог

- `GET /v1/models` отвечает **и без ключа**: 33 записи вида `{id, object, created, owned_by}` — ни окон, ни цен, ни
  модальностей. Ключ этим запросом не проверяется.
- В списке вперемешку чат, эмбеддинги (`nvidia/nemotron-3.5-embed-1b`, `…-embed-8b`, `nvidia/embed-qa-4`,
  `snowflake/arctic-embed-l`, `nvidia/nvclip`), модели безопасности (`…content-safety`, `…safety-guard…`,
  `…topic-control`), перевод (`nvidia/riva-translate-4b-instruct-v2`), детекторы и расчётные модели.
- Чат: `nvidia/nemotron-3.5-super-vl-120b-a12b`, `nvidia/nemotron-3-ultra-550b-a55b`,
  `nvidia/nemotron-3.5-lightning-30b-a3b`, `nvidia/nemotron-3.5-bolt-e4b`,
  `nvidia/nemotron-3-nano-omni-30b-a3b-reasoning`, `z-ai/glm-5.3-flash`, `moonshotai/kimi-k3.1-pro`,
  `minimaxai/minimax-m3.1-flash`, `mistralai/mistral-large-4-1t-a52b`, `stepfun-ai/step-5-preview`,
  `google/gemma-3-12b-it`, `google/gemma-3-4b-it`, `thinkingmachines/inkling-2-mini`, `…inkling-2-small`,
  `poolside/laguna-xs-2.1`, `nvidia/cosmos-reason2-8b`, `bigcode/starcoder2-15b`.
- Справка отстаёт от каталога: `deepseek-ai/deepseek-v4-pro` и `moonshotai/kimi-k3` в справке есть, в списке их
  нет (первая отвечает 410). Статический список hermes тоже устарел. Верить надо только `/v1/models`.
- В ответе поле `model` — внутреннее имя (`private/nvidia/nemotron-3.5-super-120b-a12b`), не то, что просили.

### 8.2. Тело запроса (Super VL, если не сказано иное)

| Что | Ответ |
|---|---|
| Без `stream` | полный ответ JSON — умолчание `false`, а не `true`, как в справке |
| Без `max_tokens` | обычный ответ (пустого `choices[]`, о котором пишет hermes, нет) |
| `max_tokens: 200000` (выше предела справки) | принят |
| `reasoning_effort: medium` (нет в перечислении Super VL) | принят, модель рассуждала |
| `reasoning_effort: low` у Ultra (нет в перечислении) | принят |
| Рассуждение и `max_tokens` | рассуждение **входит** в потолок: при `max_tokens: 20` — `content: null`, `finish_reason: length`, все 20 токенов — `reasoning_tokens` |
| Неизвестные поля `provider`, `usage` | **400** `{"message":"Validation: Unsupported parameter(s): `provider`, `usage`","type":"Bad Request","code":400}` |
| Объект `reasoning: {effort}` (форма OpenRouter) | не отвергнут |
| `cache_control` в части содержимого | не отвергнут |
| usage в потоке | приходит последним фрагментом с пустым `choices` и без `stream_options` |
| `response_format: json_schema` со `strict` | работает |

### 8.3. Усилие по моделям

| Модель | Что проверено |
|---|---|
| Super VL | `none` — без рассуждения (`reasoning_tokens: 0`), `low` и `high` — рассуждает |
| Lightning | `reasoning_effort: none` и `chat_template_kwargs: {enable_thinking: false}` — оба выключают; по умолчанию рассуждает (4 с вместо 0,4 с) |
| Bolt | `none` принят |
| `z-ai/glm-5.3-flash` | `reasoning_effort: none` принят, но **не выключил** рассуждение; ответ шёл 45 с |
| `stepfun-ai/step-5-preview` | `low` принят, рассуждает |
| `mistralai/mistral-large-4-1t-a52b` | с `reasoning_effort` — **400** `{"message":"Invalid request"}` без имени поля: чужим семействам усилие слать нельзя |
| `nvidia/nemotron-3-nano-omni…` | `none` принят; в ответе нет заголовков `Nvcf-*`, имя модели с префиксом-идентификатором |

### 8.4. Инструменты и история

- Параллельные вызовы в потоке: два вызова с `index` 0 и 1, каждый одним фрагментом с именем и целыми
  аргументами; идентификаторы вида `call-<uuid>`. У `minimaxai/minimax-m3.1-flash` — так же, имя не повторялось.
- Ход ассистента с вызовами **без** `reasoning_content` принят; с `reasoning_content` и пустой строкой `content` —
  принят. Возврат рассуждения не обязателен.
- Сообщение инструмента с полем `name` принято; со списком частей вместо строки — принято (Super VL). Отказы, о
  которых пишет hermes, относятся к другим моделям каталога — строгую форму держим для всех.

### 8.5. Медиа

- Картинка `data:image/png;base64,…` — принята (Super VL). Картинка ссылкой на сторонний сайт — **422**
  `{"error":{"message":"media could not be downloaded"}}`: слать только data URI.
- Видео `data:video/mp4;base64,…` (H.264, 2 с) — принято Super VL и Nano Omni; ролик 320×240 в 20 кадров стоил
  около 1 600 токенов.
- Картинка модели без зрения (Lightning) — **400** «Received multimodal data but multimodal processing is not
  enabled».

### 8.6. Ошибки

| Случай | Ответ |
|---|---|
| Неверный ключ | **403** `application/problem+json` `{"status":403,"title":"Forbidden","detail":"Authorization failed"}` |
| Неизвестная модель, имя без автора | **404** `text/plain` «404 page not found» |
| Модель снята | **410** `{"title":"Gone","detail":"The model '…' has reached its end of life on … and is no longer available."}` |
| Адрес модели не открыт аккаунту | **404** `{"title":"Not Found","detail":"Function '<uuid>': Not found for account '…'"}` |
| Очередь модели переполнена | **503** `{"message":"router policy class \"default\" queue max_wait_ms limit reached (current=15000, limit=15000)","type":"Overloaded","code":503}` — через 15 с ожидания (`moonshotai/kimi-k3.1-pro`) |
| Частота | **429** `application/problem+json` `{"status":429,"title":"Too Many Requests"}`, заголовок `Nvcf-Error-Source: upstream_status`; **`Retry-After` нет** |
| Пустые `messages` | **400** `{"message":"Validation: The 'messages' field cannot be empty…","type":"Bad Request","code":400}` |
| Ссылка на медиа не скачалась | **422** `{"error":{"message":…}}` — третий вид тела ошибки |

Ответ 202 не встретился ни разу. Заголовки ответа: `Nvcf-Reqid`, `Nvcf-Status` (`fulfilled` / `errored`),
`X-Request-Id`; заголовков остатка лимита или кредитов нет.

### 8.7. Лимит частоты

- 60 одновременных запросов к одной модели: 16 прошли, 44 — 429. После всплеска модель отвечала 429 ещё около
  полутора минут (каждая попытка в это время тоже 429), затем отпустила.
- Блокировка — **на модель**: другая модель тем же ключом в ту же минуту отвечала.
- 70 запросов подряд по одному (75 в минуту) — ни одного 429. Ограничена одновременность и всплеск, а не
  минутный счёт.
- Стоимость и остаток кредитов API не сообщает ни в теле, ни в заголовках.

### 8.8. Заголовки клиента

`User-Agent: Mercurius/dev`, `HTTP-Referer`, `X-Title` и `X-BILLING-INVOKE-ORIGIN: Mercurius` приняты; разницы в
ответах с заголовком учёта и без него нет.

### 8.9. Эмбеддинги, ранжирование, картинки, речь

- **Эмбеддинги** `POST integrate…/v1/embeddings`: `nvidia/nemotron-3.5-embed-1b` — 2 048 измерений,
  `…-embed-8b` — 4 096; `input_type` (`query` / `passage`) обязателен — без него 400; `dimensions: 256` работает.
  `snowflake/arctic-embed-l` есть в списке, но аккаунту не открыт (404).
- **Ранжирование**: `llama-nemotron-rerank-1b-v2` и `…-vl-1b-v2` из справки сняты (410). Работают
  `POST ai.api.nvidia.com/v1/retrieval/nvidia/nemotron-3.5-rerank-1b/reranking` и `…-rerank-8b/reranking`:
  `{model, query: {text}, passages: [{text}]}` → `{rankings: [{index, logit}], usage}`.
- **Картинки**: путь справки (`flux.3-image-klein`, с точкой) — 404; работает
  `POST ai.api.nvidia.com/v1/genai/black-forest-labs/flux-3-image-klein` с телом `{"prompt": …}` →
  `{artifacts: [{base64, finishReason: "SUCCESS"}]}` (JPEG). Поле `seed` из справки отвергнуто: **422**
  `{"detail":[{"type":"extra_forbidden","loc":["body","seed"],…}]}`. Так же работает `flux.2-klein-4b`;
  `flux.1-schnell` и `flux.1-dev` сняты (410), `stable-diffusion-xl` и `qwen-image` аккаунту не открыты (404).
- **Речь**: `/v1/audio/transcriptions`, `/v1/audio/speech`, `/v1/images/generations` на `integrate…` — 404. Речи по
  HTTP с ключом у каталога нет (модели речи — контейнеры Riva с gRPC).

### 8.10. Выводы для кода

1. Каталог — только из `/v1/models`, описание — из открытого каталога OpenRouter; статический список не нужен.
2. Усилие — по семействам: Nemotron получает `reasoning_effort` (`none` выключает), прочим оно не шлётся.
3. Потолок ответа поднимается при включённом рассуждении: оно входит в `max_tokens`.
4. Ошибки: 403 — неверный ключ; 404 `text/plain` — нет модели; 410 — снята; 503 `Overloaded` — повторить или
   перейти на запасную; 429 без `Retry-After` — пауза модели, а не провайдера.
5. Проверка ключа — не списком моделей, а вызовом, требующим входа.
6. Медиа — только data URI.
7. Тел ошибок три вида: `{message, type, code}`, problem-details и `{error: {message}}` (плюс `{detail: [...]}` у
   картинок).

## Под какие вопросы открывать

- какие поля принимает модель NVIDIA и как ей задать усилие — раздел 2;
- что делать с ответом 202 — раздел 5;
- почему эмбеддинги NVIDIA не работают общим клиентом — раздел 6;
- можно ли держать агента на бесплатном ключе — раздел 7.

## Оценка

Первоисточник по схемам; справки точны для своей модели и молчат о лимитах, окнах и ошибках входа. Каталог
`llm-apis` отстаёт от build.nvidia.com (Super VL в нём нет).

## Скачано с набором, строк не цитирует

Ревизия 2026-12-15: эти статьи набора `nvidia-nim-*` — обзорные; построчно конспект опирается на справочные
страницы методов. Остаются как вход в документацию.

- `docs/nvidia-nim-api-quickstart.md` — первые шаги: ключ `nvapi-…`, первый запрос.
- `docs/nvidia-nim-multimodal-apis.md` — обзор входов для картинок, речи и видео.
- `docs/nvidia-nim-retrieval-apis.md` — обзор эмбеддингов и переранжирования.
