---
title: "Возможности мессенджеров для общей модели канала: Telegram, Slack, WhatsApp Cloud API, MAX"
type: comparison
sources:
  - packages/messenger/src/ (наша модель и адаптер Telegram)
  - docs/notes/hermes-agent-gateway-security.md (Telegram в hermes-agent, e96221fa)
  - docs/slack-*.md (документация Slack, скачана)
  - references/hermes-agent/plugins/platforms/whatsapp_cloud/adapter.py@e96221fa
  - references/hermes-agent/gateway/platforms/whatsapp_common.py@e96221fa
  - https://developers.facebook.com/docs/whatsapp/cloud-api/ (и разделы documentation/business-messaging/whatsapp/)
  - https://dev.max.ru/docs-api
fetched: 2026-12-04
reviewed: 2026-12-04
---

# Возможности мессенджеров для общей модели канала

Сравнение того, что должна описывать общая модель канала `packages/messenger` (`Channel`, `Capabilities`,
необязательные интерфейсы), для четырёх платформ: Telegram Bot API (уже есть), Slack (Socket Mode, следующий),
WhatsApp Cloud API и MAX Bot API (отдельные пакеты-адаптеры позже).

**Обозначения источников в ячейках:**

- **Наш код** — `packages/messenger/src/<файл>:L…`.
- **TG-h** — `docs/notes/hermes-agent-gateway-security.md:L…` (конспект Telegram-адаптера hermes, факты там со ссылками
  на `references/hermes-agent@e96221fa`).
- **Slack** — `docs/slack-<страница>.md:L…`; разборы: [python-slack-sdk.md](python-slack-sdk.md),
  [slack-support-agent.md](slack-support-agent.md), [hermes-agent-slack.md](hermes-agent-slack.md).
- **WA-h** — `references/hermes-agent/plugins/platforms/whatsapp_cloud/adapter.py@e96221fa:L…`; **WA-c** —
  `references/hermes-agent/gateway/platforms/whatsapp_common.py@e96221fa:L…`.
- **WA-doc** — официальная документация Meta, прочитана 2026-12-04; адрес указан коротко:
  `…/cloud-api/<путь>` = `https://developers.facebook.com/docs/whatsapp/cloud-api/<путь>`,
  `…/bm/<путь>` = `https://developers.facebook.com/documentation/business-messaging/whatsapp/<путь>`.
- **MAX** — `https://dev.max.ru/docs-api/<путь>`, прочитано 2026-12-04.

## 1. Сводная таблица

### 1.1. Текст и сообщения

| Возможность | Telegram | Slack | WhatsApp Cloud API | MAX |
|---|---|---|---|---|
| **Длина текста** | 4096 единиц UTF-16 (`Telegram/TelegramChannel.php:L45`); подпись к медиа — 1024 (TG-h `L206`) | `text` — рекомендуется ≤ 4000 символов, после 40 000 обрезается (`slack-method-chat-postmessage.md:L244`); `chat.update` — ошибка после 4000 (`slack-method-chat-update.md:L409`); блоки `markdown` — 12 000 суммарно (`slack-block-markdown.md:L37`) | 4096 символов (`…/cloud-api/messages/text-messages`; WA-c `L58`); тело интерактивного — 1024 (`…/messages/interactive-reply-buttons-messages`, WA-h `L461-L462`) | 4000 символов (`methods/POST/messages`) |
| **Разметка** | HTML; Markdown модели переводится в HTML (`ParseMode.php:L7-L19`, `Telegram/MarkdownToTelegramHtml.php`) | `mrkdwn`: `*жирный*`, `_курсив_`, `~зачёркнутый~` (`slack-messaging-formatting-text.md:L35-L43`); в блоке `markdown` и стриме — обычный Markdown (`slack-block-markdown.md:L37`) | В документации — «Emojis and markdown are supported» без синтаксиса (`…/cloud-api/reference/messages`); hermes переводит в `*жирный*`, `_курсив_`, `~зачёркнутый~`, ссылки — «текст (url)» (WA-c `L270-L288`) | `format: markdown` или `html`: `**жирный**`, `*курсив*`, `~~зачёркнутый~~`, `++подчёркнутый++`, `^^выделение^^`, заголовки, цитаты, упоминание `max://user/<id>` (`use-cases/sending-messages/text-formatting/`) |
| **Правка** | Есть (`Telegram/TelegramChannel.php:L87`) | `chat.update`, Tier 3; эфемерные — только через `response_url` (`slack-method-chat-update.md:L73`, `slack-messaging-modifying.md:L23-L37`) | **Нет** метода правки (в справочнике только `POST …/messages` — `…/cloud-api/reference/messages`) | `PUT /messages`: в личке ≤ 7 дней, с клавиатурой и в группах — без срока; 2/с на чат (`methods/PUT/messages/`) |
| **Удаление** | Есть (`Channel.php:L46-L49`) | `chat.delete`, ботом — только свои (`slack-method-chat-delete.md:L109`) | **Нет** (удаляются только медиафайлы — `…/cloud-api/reference/media`) | `DELETE /messages`: в личке — свои, в группах — любые при праве админа (`methods/DELETE/messages/`) |
| **Нативный стрим** | `sendMessageDraft`, только в личке; в группах — правки (TG-h `L215`, `L880`) | `chat.startStream/appendStream/stopStream`: 12 000 символов и 10 минут на стрим (`slack-method-chat-appendstream.md:L176`, `slack-method-chat-startstream.md:L223-L225`) | Нет (и правок нет — только новые сообщения) | Нет; правка возможна (2/с) |
| **Индикатор «печатает»** | `sendChatAction`, ~5 с, без текста (TG-h `L216`; `Telegram/TelegramChannel.php:L188-L194`) | Сессия агента `processing` — «Working…» без своего текста, до 1 ч (`slack-ai-agent-sessions.md:L52-L56`); `assistant.threads.setStatus` — **с текстом** и сменяющимися строками (`slack-method-assistant-threads-setstatus.md:L89-L95`, `L133-L141`) | `typing_indicator` в запросе «прочитано» к **конкретному входящему `wamid`**; до ответа или 25 с; без текста (`…/cloud-api/typing-indicators`; WA-h `L412-L433`) | `POST /chats/{id}/actions`: `typing_on`, `sending_photo/video/audio/file`; длительность не указана (`methods/POST/chats/-chatId-/actions/`) |
| **Ответ на сообщение** | `reply_to` (`OutgoingMessage.php:L19`) | Тред `thread_ts` (`slack-messaging-sending.md:L375`) | `context.message_id` (`…/cloud-api/reference/messages`) | `link: {type: reply\|forward, mid}` (`methods/POST/messages`) |
| **Эфемерные** | Нет | `chat.postEphemeral` — видно одному участнику, Tier 4 (`slack-messaging-sending.md:L527-L531`, `slack-method-chat-postephemeral.md:L73`) | Нет | Не найдено |
| **Реакции** | Есть, hermes — как статус обработки (TG-h `L217`) | `reactions.add`, Tier 3 (`slack-method-reactions-add.md:L73`) | Отправка `type: reaction` к сообщению не старше 30 дней (`…/cloud-api/messages/reaction-messages`); приём — тип вебхука `reaction` (`…/cloud-api/webhooks/components`, WA-h `L95-L97`) | Не найдено |

### 1.2. Кнопки и формы

| Возможность | Telegram | Slack | WhatsApp Cloud API | MAX |
|---|---|---|---|---|
| **Кнопки: виды** | Инлайн с `data` → `IncomingCallback` (`Button.php:L7-L11`) | `button` (`value`, `url`), `feedback_buttons`, меню, флажки (`slack-block-actions.md:L37`) | Ответные `reply` (`…/messages/interactive-reply-buttons-messages`); кнопка-ссылка CTA URL упомянута, не прочитана (`…/bm/messages/send-messages`) | `callback`, `link`, `request_contact`, `request_geo_location`, `open_app`, `message`, `clipboard` (`use-cases/sending-messages/keyboard/`) |
| **Кнопки: число** | Не проверено | До 25 элементов в блоке `actions` (`slack-block-actions.md:L37`) | **До 3** (`…/messages/interactive-reply-buttons-messages`) | До 210: ≤ 30 рядов, ≤ 7 в ряду; ряд со ссылкой/контактом/геолокацией/приложением — ≤ 3 (`use-cases/sending-messages/keyboard/`) |
| **Кнопки: данные** | 1–64 байта (`Button.php:L13-L22`) | `value` ≤ 2000, `action_id` ≤ 255, текст ≤ 75 (≈30 видно) (`slack-element-button.md:L41-L65`) | `id` ≤ 256, **заголовок ≤ 20**, уникален (`…/messages/interactive-reply-buttons-messages`; WA-h `L455-L473`) | `payload` ≤ 1024, текст 1–128; видимая часть режется: 20 символов при одной в ряду … 3 при четырёх (`use-cases/sending-messages/keyboard/`) |
| **Ответ на нажатие** | `answerCallback` с уведомлением (`Channel.php:L41-L44`) | Подтвердить за 3 с (`slack-interactivity-handling.md:L93`); ответ — `response_url` (30 мин, ≤ 5 раз) или Web API | Нажатие приходит **обычным входящим сообщением** `interactive.button_reply` / `list_reply` с `id` и `title`; отвечать не нужно (`…/messages/interactive-reply-buttons-messages`; WA-h `L112-L115`) | `POST /answers?callback_id=…` с новым телом сообщения; одноразовое уведомление упомянуто, поле не найдено (`methods/POST/answers/`) |
| **Списки / выбор** | Нет (кнопки) | `static_select` и другие меню (`slack-block-actions.md:L37`, `L68`) | Список: ≤ 10 разделов, ≤ 10 строк всего; строка: заголовок ≤ 24, описание ≤ 72, `id` ≤ 200; кнопка ≤ 20 (`…/messages/interactive-list-messages`) | Нет (кнопки) |
| **Формы** | Нет | Модальные окна `views.open` по `trigger_id` (живёт 3 с, одноразовый) (`slack-interactivity-handling.md:L208-L212`, `L69-L70`) | Flows (`interactive.type = flow`), не изучались (`…/cloud-api/reference/messages`) | Нет; есть мини-приложения `open_app` |

### 1.3. Чаты, файлы, доставка

| Возможность | Telegram | Slack | WhatsApp Cloud API | MAX |
|---|---|---|---|---|
| **Треды / темы** | Темы форума (`ForumChannel.php:L8-L29`) | Треды `thread_ts`; ответ агента — всегда в треде (`slack-method-chat-startstream.md:L276`; [slack-support-agent.md](slack-support-agent.md), разд. 4) | Нет | Только ответ/пересылка и комментарии (`methods/POST/messages`) |
| **Файлы: отправка** | 50 МБ облачный сервер, 2 ГБ свой (`Telegram/TelegramApi.php:L264-L265`; `FileUploads.php:L8-L17`) | Три шага v2, до 1 ГБ в SDK ([python-slack-sdk.md](python-slack-sdk.md), разд. 6) | Загрузка `POST …/media` (хранится 30 дней); изображение 5 МБ, видео и аудио 16 МБ, документ 100 МБ, стикер 100/500 КБ (`…/cloud-api/reference/media`; WA-h `L74-L75`) | `POST /uploads?type=…` → адрес → загрузка → `token`; изображение 50 МБ, видео 250 МБ, аудио 256 МБ/60 мин, файл 4 ГБ; до готовности — `attachment.not.ready` (`methods/POST/uploads/`) |
| **Файлы: приём** | Скачивание ботом до 20 МБ (`Channel.php:L66-L70`) | По `url_private` с токеном — не проверено | До 100 МБ; ссылка на скачивание живёт 5 минут, `media_id` из вебхука — 7 дней (`…/cloud-api/reference/media`; WA-h `L691-L692`) | Не проверено |
| **Голос и медиа** | Фото, аудио, видео, голос, анимация (`MediaKind.php:L8-L17`) | Только файлы | Голос — аудио OGG/Opus моно (`…/cloud-api/reference/media`); hermes перекодирует MP3 → Opus (WA-h `L641-L677`) | `image`, `video`, `audio`, `file`, `sticker` (`methods/POST/messages`) |
| **Опросы, контакт, место** | Все три (`PollChannel.php:L8-L13`, `ContactChannel.php:L8-L10`, `LocationChannel.php:L8-L10`) | Нет | Контакт и место — есть; опросов в справочнике нет (`…/cloud-api/reference/messages`) | Контакт и место — вложения `contact`, `location`; опросов не найдено (`methods/POST/messages`) |
| **Бот пишет первым** | Не проверено (по опыту — только после `/start`) | Да: `conversations.open` + `chat.postMessage` (`references/bolt-python-support-agent/claude-agent-sdk/listeners/views/issue_modal.py@113837e:L31-L44`) | **Только в окне 24 ч** после сообщения пользователя; вне окна — только одобренные **шаблоны** (`…/bm/messages/send-messages`, `…/bm/templates/overview`) | Документировано не прямо: 403 советует попросить пользователя начать диалог; есть событие `bot_started` (`methods/POST/messages`, `methods/GET/updates/`) |
| **Группы и упоминания** | Режим приватности бота должен быть выключен, иначе видны только обращения (TG-h `L199`) | `app_mention` в каналах; `message.channels` — всё в каналах, где бот (`slack-event-app-mention.md`; [slack-support-agent.md](slack-support-agent.md), разд. 3) | Группы — `recipient_type: group`, Groups API не изучался (`…/bm/messages/send-messages`); упоминания — по шаблонам hermes (WA-c `L90-L91`, `L183-L220`) | События групп и каналов приходят, **только если бот — админ** (`methods/GET/updates/`) |
| **Доставка событий** | Long polling или вебхук с секретом (`Telegram/LongPolling.php:L20-L25`, `Telegram/WebhookProcessor.php:L24-L30`) | Socket Mode (WebSocket по `apps.connections.open`) или HTTP с подписью (`slack-events-api-using-socket-mode.md:L19`, `L122`) | **Только вебхук** (HTTPS, подпись `X-Hub-Signature-256`, проверка `hub.verify_token`) (`…/cloud-api/overview`; WA-h `L6-L9`, `L782-L788`) | Вебхук (HTTPS 443, доверенный сертификат, секрет `X-Max-Bot-Api-Secret`, ответ за 30 с, повторы до 8 ч) или long polling «не для production»; вместе нельзя (`methods/POST/subscriptions/`, `methods/GET/updates/`) |
| **Пределы скорости** | Наш интервал — 1 с на чат, после 429 чат закрыт до `retry_after` (`Telegram/TelegramChannel.php:L32-L37`, `L72`) | ~1 сообщение/с на канал, всплески допускаются (`slack-web-api-rate-limits.md:L140`); остальное — по Tier (Tier 1–4) | 80 сообщений/с на номер; **1 сообщение в 6 с одному пользователю** (всплеск до 45 за 6 с), ошибка 131056 (`…/cloud-api/overview`) | 2/с на чат для отправки, правки, удаления, ответов; загрузка — 30 запросов/с (`methods/POST/messages`, `methods/POST/uploads/`) |
| **Идентификаторы** | Числа (`IncomingMessage.php:L26-L37` хранит строками) | `U…`/`W…` пользователь (`slack-method-users-info.md:L107`), канал + `ts` сообщения | `wa_id` (номер без «+»), переход на **BSUID** вида `US.1349…` — телефон может отсутствовать (`…/cloud-api/webhooks/components`; WA-h `L94`, `L109`) | `user_id`, `chat_id` — int64; сообщение — строка `mid` (`methods/POST/messages`) |

## 2. Что это значит для модели возможностей

Сейчас `Capabilities` — три поля (`canEdit`, `maxMessageLength`, `supportsButtons` — `Capabilities.php:L16-L20`),
`Button` жёстко проверяет 64 байта Telegram (`Button.php:L13-L22`), а `typing()` и `edit()` обязательны в `Channel`
(`Channel.php:L33-L39`, `L72-L75`). По таблице:

**Поля `Capabilities` (данные, не интерфейсы):**

| Поле | Зачем | Значения |
|---|---|---|
| `maxMessageLength` + `lengthUnit` (UTF-16 / символы / байты) | разные единицы | TG 4096 UTF-16; Slack 4000; WA 4096; MAX 4000 |
| `canEdit`, `canDelete` | WhatsApp не умеет ни того, ни другого | вызывающий шлёт новое сообщение / не удаляет секрет, а предупреждает |
| `maxButtons`, `maxButtonsPerRow`, `maxButtonTextLength`, `maxButtonDataLength` | от 3 кнопок по 20 символов (WA) до 210 по 128 (MAX) | `Button` проверяет длину не сам, а по возможностям канала; данные кнопки — короткий ключ (≤ 64 байт годится всем) |
| `supportsList` (+ `maxListRows`) | WA: 4–10 вариантов — список вместо кнопок | иначе нумерованный текст |
| `minSendInterval` на чат | 1 с (TG, Slack), 0,5 с (MAX), **6 с (WA)** | у WA разбиение длинного ответа на части упирается в предел; лучше реже и крупнее, длинное — файлом |
| `typingCarriesText` | Slack (`assistant.threads.setStatus`) может показать «Ищу в почте…» | остальные — только значок |
| `formatting` (диалект) | HTML / mrkdwn / WA-разметка / MAX markdown | уже решено через `ParseMode` + конвертер в адаптере |
| `uploadLimit(kind)` | у WA и MAX пределы разные по видам | `FileUploads::uploadLimit()` сейчас один на всё (`FileUploads.php:L16-L17`) |

**Необязательные интерфейсы (поведение):**

- **`StreamingChannel`** — `startStream / append / stop` с границей по символам и времени: Slack (стрим) и Telegram
  (черновик в личке); остальным — правка (MAX) или одно итоговое сообщение (WA).
- **`ReactionChannel`** — `react(chatId, messageId, emoji)`: Telegram, Slack, WhatsApp.
- **`EphemeralChannel`** — `sendEphemeral(chatId, userId, …)`: только Slack; подтверждения владельцу в общем канале.
- **`SessionStatusChannel`** (или расширение `typing`) — `working / idle / waitingForUser / stopped`: в Slack это
  `agents.sessions.setStatus` с кнопкой «Стоп» и событием остановки; остальные сводят к «печатает».
- **`ConversationWindow`** — `canInitiate(chatId): bool` и `sendTemplate(...)`: WhatsApp (24 ч и шаблоны), MAX
  (нужен `bot_started`). Ответ вне окна — новый вид ошибки `SendErrorKind` (например, `WindowClosed`), а
  напоминания и задачи по расписанию должны его учитывать.
- **`ModalChannel`** — не обобщать: формы есть только в Slack (и Flows в WA); держать в адаптере Slack.
- **`ForumChannel`** остаётся Telegram-специфичным; Slack-треды — это `threadId` в `OutgoingMessage` (уже есть), но в
  Slack ответ агента **всегда** идёт в тред, т.е. адаптер подставляет `thread_ts` сам.

**Изменения в обязательном контракте:**

- `typing(chatId)` для WhatsApp требует `wamid` последнего входящего (WA-h `L216-L219`, `L412-L419`) — адаптер
  хранит его сам, контракт можно не менять.
- `answerCallback` — в WA нажатие приходит сообщением, ответ не нужен (no-op); в Slack подтверждение конверта —
  обязанность адаптера в течение 3 с, а `answerCallback` — это эфемерное сообщение или ничего.
- `edit()` при `canEdit = false` должен вернуть отказ, а не отправить новое молча — решение за вызывающим.
- **Доставка:** WhatsApp — только вебхук, MAX — вебхук в production; Меркурий не публикует портов и стоит за прокси
  владельца (см. CLAUDE.md, раздел о сервере) — для этих адаптеров нужен входящий HTTPS-путь через прокси.
  Slack (Socket Mode) и Telegram (long polling) без этого обходятся.
- **Идентификаторы пользователей** не считать номером телефона (WA переходит на BSUID, приходят события смены
  идентификатора — WA-h `L94`).

## 3. Не проверено

- Telegram: предел числа инлайн-кнопок; может ли бот написать пользователю до `/start` (в наших источниках не
  описано, сведение — по опыту); реакции у нас не реализованы, детали API не читались.
- Slack: скачивание входящих файлов (`url_private`) и голосовые клипы; какие функции агента (`agent_view`, стрим,
  сессии) недоступны на **бесплатном плане** — документация говорит лишь, что «some AI features require a paid plan»
  (`slack-ai-developing-agents.md:L15`).
- WhatsApp: синтаксис разметки в официальной документации не найден (только «markdown supported»); предел подписи к
  медиа; страницы CTA URL, Flows, голосовых сообщений, местоположения и Groups API не загружались; приём реакций
  описан только в hermes. Страница `https://developers.facebook.com/docs/whatsapp/message-templates` отдала чужое
  содержимое (уведомление об отключении On-Premises API), шаблоны прочитаны по
  `…/bm/templates/overview`; `…/cloud-api/guides/send-message-templates` — только «страница перенесена». Пропускная
  способность: в обзоре — 80/с, на странице On-Premises — «до 1000/с»; принято 80/с по умолчанию.
- MAX: объекты `Update`, `NewMessageBody`, виды вложений и OpenAPI-схема (`github.com/max-messenger/api-schema`) не
  читались; реакции, опросы, эфемерные сообщения, темы — в прочитанных страницах не найдены; как отправить
  одноразовое уведомление в ответ на нажатие — не найдено; приём файлов не изучался. Обзор советует получать список
  групп через `POST /subscriptions` — выглядит как ошибка документации, проверить.
