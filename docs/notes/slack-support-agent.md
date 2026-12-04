---
title: "bolt-python-support-agent — образец агента Slack: сессии, стрим, остановка, отзывы, подтверждения"
type: repository
source: https://github.com/slack-samples/bolt-python-support-agent
local: references/bolt-python-support-agent/
commit: 113837e
reviewed: 2026-12-04
---

# bolt-python-support-agent — образец агента Slack (Casey)

Формат ссылок: `<файл>:L<от>-L<до> (имя)` — сокращение от
`references/bolt-python-support-agent/claude-agent-sdk/<файл>@113837e:L<от>-L<до>`; в коде Меркурия ссылка пишется
полностью, с префиксом `ref:`. Репозиторий — официальный образец Slack: агент службы поддержки «Casey» на Bolt for
Python в трёх вариантах — `claude-agent-sdk/`, `openai-agents-sdk/`, `pydantic-ai/` (MIT). Разобран вариант
`claude-agent-sdk/`. Низкоуровневые вызовы, на которые он опирается, — в [python-slack-sdk.md](python-slack-sdk.md).

**Чем отличаются варианты** (проверено `diff -r --strip-trailing-cr`): слушатели, представления и манифест у трёх
вариантов одинаковы по логике; различия — (1) `openai-agents-sdk` и `pydantic-ai` написаны на **синхронном** Bolt
(`App`, `WebClient`, `threading.Event`/`CancellationToken` вместо `asyncio.Event`), (2) вместо `SessionStore` с
идентификатором сессии Claude хранят **историю переписки** (`ConversationStore.get_history/set_history`,
`openai-agents-sdk/thread_context/store.py:L5-L56`), потому что их SDK держат историю на стороне клиента, (3) имя в
манифесте, (4) слой агента (`agent/support_agent.py`, `pydantic-ai/agent/casey.py`).

## 1. Зачем Меркурию

Это эталон того, **как Slack хочет видеть агента**: манифест с `agent_view`, сессии агента
(`agents.sessions.setStatus` с кнопкой «Стоп»), ответ стримом в треде, кнопки отзыва под ответом, подсказки во
вкладке сообщений, модальное окно как вход в агента. Меркурию нужен адаптер Slack с тем же поведением на PHP;
образец показывает минимальный набор событий, областей доступа и последовательность вызовов. Две справки скилла
`block-kit` (`.claude/skills/block-kit/references/`) — сжатые правила Slack о показе хода работы и подтверждениях;
они близки к нашим [подтверждениям](../../brief/agent-loop.md#подтверждения-и-запреты) и показу статуса.

## 2. Карта

| Что | Где |
|---|---|
| Манифест | `manifest.json` (81 строка) |
| Запуск, Socket Mode | `app.py:L16-L32` |
| Регистрация | `listeners/events/__init__.py:L9-L13`, `listeners/actions/__init__.py:L9-L11`, `listeners/views/__init__.py:L7` |
| Сообщение в личке и треде | `listeners/events/message.py` (126) |
| Упоминание в канале | `listeners/events/app_mentioned.py` (103) |
| Остановка | `listeners/events/agent_session_stopped.py` (15) |
| Вкладки «Главная» и «Сообщения» | `listeners/events/app_home_opened.py` (55), `listeners/views/app_home_builder.py` (160) |
| Отзыв | `listeners/actions/feedback_buttons.py` (43), `listeners/views/feedback_builder.py` (29) |
| Кнопки категорий и модальное окно | `listeners/actions/issue_buttons.py` (21), `listeners/views/issue_modal_builder.py` (60), `listeners/views/issue_modal.py` (47) |
| Состояние треда | `thread_context/store.py` (63), `thread_context/runs.py` (28) |
| Агент | `agent/casey.py` (208), инструменты `agent/tools/` |
| Правила Slack | `.claude/skills/block-kit/references/agent-progress-design.md` (162), `human-in-the-loop.md` (223) |

## 3. Манифест

```json
"features": {
  "agent_view": { "agent_description": "Hi, I am an agent built using Bolt for Python. …", "suggested_prompts": [] },
  "app_home": { "home_tab_enabled": true, "messages_tab_enabled": true, "messages_tab_read_only_enabled": false },
  "bot_user": { "display_name": "Casey - Claude Agent SDK (Python)", "always_online": true }
}
```
(`manifest.json:L5-L19`)

- **`agent_view`** вместо прежнего `assistant_view`: включает «агентский» опыт (вкладка сообщений, сессии). Переход
  необратим (`docs/slack-ai-migrating-to-agent-messaging.md:L19-L21`, `L54-L56`).
- **Боту** (`L45-L57`): `app_mentions:read`, `channels:history`, `groups:history`, `im:history`, `im:read`, `im:write`,
  `chat:write`, `reactions:read`, `reactions:write`, `users:read`, `assistant:write`. Пользовательские области
  (`L25-L44`, поиск, канвасы) нужны только для Slack MCP от имени пользователя через OAuth — Меркурию не нужны.
- **События** (`L63-L70`): `agent_session_stopped`, `app_home_opened`, `app_mention`, `message.channels`,
  `message.groups`, `message.im`.
- **Настройки** (`L72-L79`): `interactivity.is_enabled`, `socket_mode_enabled: true`, `token_rotation_enabled: false`,
  `is_mcp_enabled: true`, `org_deploy_enabled: true`. Адреса `request_url` при Socket Mode не используются.
- Запуск: `AsyncApp(token=SLACK_BOT_TOKEN, ignoring_self_events_enabled=False)` и
  `AsyncSocketModeHandler(app, SLACK_APP_TOKEN)` (`app.py:L16-L32`). Свои сообщения бота **не отбрасываются** —
  чтобы сообщение, опубликованное ботом из модального окна, запустило агента (`app.py:L22-L24`).

**Оговорка о плане:** «Developing and using some AI features require a paid plan, despite being visible in the app
settings on any plan» (`docs/slack-ai-developing-agents.md:L15`); бесплатный путь — песочница Developer Program
(`L17`, `docs/slack-developer-sandboxes.md:L205-L207`). Какие именно функции (`agent_view`, стрим, сессии) недоступны
на бесплатном плане обычного пространства — в скачанных страницах не сказано, проверять вживую.

## 4. Цикл сообщения → ответ

`listeners/events/message.py:L13-L126 (handle_message)` и `app_mentioned.py:L14-L103 (handle_app_mentioned)`:

| Шаг | Где | Суть |
|---|---|---|
| Фильтр | `message.py:L22-L33` | пропустить любой `subtype` (правки, удаления) и сообщения ботов, кроме своих с `metadata.event_type == "issue_submission"` |
| Где отвечаем | `message.py:L35-L50` | личка (`channel_type == "im"`) — всегда; ответ в треде канала — только если в треде уже есть **своя сессия этого пользователя** и в тексте нет упоминания бота (упоминание обработает `app_mention`); сообщения верхнего уровня в канале — только через `app_mention` |
| Регистрация запуска | `message.py:L52-L54`, `app_mentioned.py:L23-L25` | `run_store.start(канал, тред, ts сообщения)` → событие остановки |
| Тред | `message.py:L58` | `thread_ts` или `ts` — ответ всегда в треде |
| Автор | `message.py:L62-L65` | для сообщения из модального окна — `user_id` из `metadata.event_payload` |
| Упоминание | `app_mentioned.py:L32-L39` | вырезать `<@U…>`; пустой текст — короткое приглашение, без агента |
| Реакция 👀 | `message.py:L70-L77`, `app_mentioned.py:L42-L47` | только на первое сообщение (в личке — когда сессии ещё нет; в канале — на сообщение верхнего уровня) |
| Статус | `message.py:L79-L81` | `agents.sessions.setStatus(status="processing")` |
| Агент | `message.py:L84-L94`, `agent/casey.py:L133-L196` | контекст (канал, тред, ts, токен пользователя) → инструменты; `resume` по сохранённой сессии |
| Остановлен? | `message.py:L95-L96` | после работы агента — ничего не публиковать |
| Ответ | `message.py:L99-L102` | `say_stream()` → `append(весь текст)` → `stop(blocks=кнопки отзыва)` |
| Сессия | `message.py:L105-L106` | сохранить идентификатор сессии агента по (канал, тред, пользователь) |
| Ошибка | `message.py:L108-L122` | если не остановлен — «:warning: Something went wrong!» в тред и `setStatus("active")` |
| Итог | `message.py:L123-L126` | `run_store.finish` |

Важно: **стрим здесь — не потоковый ответ модели.** Агент отрабатывает целиком (`casey.py:L180-L193` собирает
`TextBlock` в список), и только потом весь текст одним `append` уходит в стрим. Стрим используется ради сессии
(`chat.startStream` сам создаёт сессию и ставит `processing`, `stopStream` возвращает `active` —
`docs/slack-ai-agent-sessions.md:L82`, `L95`) и блоков под ответом. Куски `task_update`/`plan_update` образец не
шлёт.

## 5. Статус, стрим, план

- **Сессия агента** — `agents.sessions.setStatus` со статусами `processing` / `active` / `suspended` / `closed`
  (`docs/slack-ai-agent-sessions.md:L15`, `L40-L47`). При `processing` Slack сам показывает «Working…» и кнопку «Стоп»,
  если приложение подписано на `agent_session_stopped`; **своего текста статуса нет** (`L52`). `processing`
  истекает через час, его можно продлевать повтором (`L56`). Без подписки на событие метод возвращает
  предупреждение `missing_agent_session_stopped_event_subscription` (`L114`).
- Старый `assistant.threads.setStatus` (с текстом и `loading_messages`) остаётся в SDK
  ([python-slack-sdk.md](python-slack-sdk.md), раздел 5), но образец его не использует.
- Без стрима можно `setStatus` + `chat.postMessage`/`chat.update`, но тогда статус и заголовок ведёт приложение
  (`docs/slack-ai-agent-sessions.md:L108`).
- **Статус после ошибки** возвращается в `active` (`message.py:L117-L122`); после успеха это делает `stopStream`.
- Как показывать ход работы (`task_update`, `plan`) — раздел 10.

## 6. Остановка сессии

`listeners/events/agent_session_stopped.py:L6-L15`: событие несёт `channel`, `thread_ts`, `event_ts`
(`docs/slack-event-agent-session-stopped.md:L42-L45`).

1. `run_store.stop_before(канал, тред, event_ts)` — остановить **все запуски в треде, начатые раньше нажатия**
   (`thread_context/runs.py:L20-L28`): сравнение `ts` сообщения с `event_ts` как чисел. Запуск по сообщению, пришедшему
   после нажатия, не трогается.
2. `setStatus("active")` — Slack сам статус не меняет (`docs/slack-ai-agent-sessions.md:L116-L122`).
3. «Stopped.» в тред.

Сам агент прерывается фоновой задачей, которая ждёт событие и вызывает `client.interrupt()`
(`agent/casey.py:L182`, `L199-L208 (_interrupt_when_stopped)`); проверка `stopped` до запуска (`L150-L151`) и после
(`message.py:L95-L96`, `L109-L110`) не даёт опубликовать ответ или ошибку остановленного запуска.

## 7. Вкладка сообщений и приветствие

`listeners/events/app_home_opened.py:L17-L55`: при `agent_view` событие `app_home_opened` приходит и для вкладки
«Главная», и для вкладки «Сообщения»; различать по `event.tab` (`L20-L26`).

- `tab == "messages"` → `assistant.threads.setSuggestedPrompts(channel_id, title="How can I help you today?",
  prompts=[{title, message}…])` (`L10-L14`, `L28-L35`) — подсказки закрепляются вверху лички. Отметка `TODO` о
  `app_context_changed` (`L34`) — событие пока не поддержано Bolt.
- `tab == "home"` → `views.publish` с видом «Главной» (`L37-L53`): кнопки категорий обращений
  (`app_home_builder.py:L1-L25`, `action_id` вида `category_*`, `L75`) и, при OAuth, ссылка на подключение.
- В манифесте `agent_view.suggested_prompts` пуст (`manifest.json:L8`) — подсказки задаются кодом.

## 8. Обратная связь и кнопки

- **Отзыв:** блок `context_actions` с элементом `feedback_buttons` (`action_id="feedback"`, кнопки «Good/Bad
  Response» со значениями `good-feedback`/`bad-feedback` и `accessibility_label`) — `listeners/views/feedback_builder.py:L9-L29`;
  передаётся в `stopStream(blocks=…)` и встаёт под ответом.
- Обработчик (`listeners/actions/feedback_buttons.py:L8-L43`): **сначала `ack()`** (`L16`), затем значение из
  `body.actions[0].value` и `chat.postEphemeral` в тред — благодарность или предложение переформулировать.
- **Кнопки категорий → модальное окно** (`listeners/actions/issue_buttons.py:L9-L21`, регистрация по
  `re.compile("^category_")` — `actions/__init__.py:L10`): `ack()`, затем `views.open(trigger_id, view)`.
  `trigger_id` живёт 3 с и одноразовый (`docs/slack-interactivity-handling.md:L208-L212`).
- **Отправка окна** (`listeners/views/issue_modal.py:L8-L47`, `callback_id="issue_submission"` —
  `issue_modal_builder.py:L25`): `ack()`, значения из `view.state.values[block_id][action_id]` (`L24-L28`),
  `conversations.open` с пользователем, `chat.postMessage` в личку **с `metadata`** `{event_type:
  "issue_submission", event_payload: {user_id}}` (`L31-L44`). Это сообщение бота приходит событием `message` и
  запускает агента от имени пользователя (раздел 4). Приём: вход из UI превращается в обычное сообщение треда, и
  дальше работает один цикл.
- **Реакции как инструменты агента:** `add_emoji_reaction` (`agent/tools/emoji_reaction.py:L29-L74`) — модель
  выбирает эмодзи по теме сообщения; 15 % вызовов намеренно пропускаются, «чтобы не перебарщивать» (`L48-L57`);
  `eyes` и `white_check_mark` запрещены описанием (`L25`), второй — у `mark_resolved`, который ставит ✅ на
  **корневое** сообщение треда (`agent/tools/mark_resolved.py:L20-L39`). Ошибка Slack возвращается модели текстом,
  а не исключением.

## 9. Состояние треда

| Хранилище | Где | Ключ | Суть |
|---|---|---|---|
| Сессии | `thread_context/store.py:L5-L63 (SessionStore)` | (канал, `thread_ts`, пользователь) | идентификатор сессии Claude для `resume`; TTL 24 ч и не больше 1000 записей (`L13`), при переполнении удаляются самые старые (`L46-L63`); в памяти, с замком |
| Запуски | `thread_context/runs.py:L4-L28 (RunStore)` | `канал:thread_ts` | для каждого запуска — событие остановки и `ts` сообщения; `finish` убирает, `stop_before` останавливает более ранние |

Ключ сессии включает пользователя: в общем треде у каждого участника своя сессия, и ответ в тред без упоминания
продолжается только для того, у кого сессия уже есть (`message.py:L43-L47`). Хранение в памяти — упрощение образца:
после перезапуска сессии теряются.

## 10. Рекомендации Slack по показу хода работы

Из `.claude/skills/block-kit/references/agent-progress-design.md` (сводка; ссылки — по строкам файла):

- **Самый лёгкий достаточный сигнал** (`L14-L36`): разговор без ответа — ничего или одна реакция; быстрая работа —
  только статус; несколько шагов — `task_update` в режиме `timeline`; многошаговая работа с решениями агента —
  `plan`. План — для решений, не для выборки данных; ответ важнее плана и стоит после него. Сразу подтвердить
  получение (статус или 👀, убрать её с ответом). У каждой реакции — одно значение.
- **Стрим** (`L38-L59`): ход работы — кусками `task_update` (обновление — тот же `id`), заголовок плана —
  `plan_update`; **каждый такой кусок — до 256 символов**. `details` задачи **дописываются**, а не заменяются —
  отправлять один раз. Открывать стрим, когда есть что показать. Обновления — по одному, по порядку, и дождаться
  всех до `stopStream`, иначе задача «крутится» вечно. Без стрима — блок `plan` и `chat.update` не чаще раза в ~3 с.
  Не рисовать ход работы текстом.
- **Тексты** (`L61-L86`): заголовок плана — где сейчас («Searching Linear» → «Worked for 12s» / «Error» /
  «Stopped»); заголовок задачи — действие в настоящем, по завершении в прошедшем; факты — в `details`/`output`.
  Система — человеческим языком, не именем API. Пишущие действия — явно. Никакого сырого вывода и JSON. Повтор
  подписывать как повтор.
- **Статусы** (`L88-L104`): `in_progress` — только когда задача реально началась; не закрывать всё разом в конце;
  весь план сразу — только если шаги известны; `sources` — у задачи, которая их использовала.
- **Голос** (`L106-L110`): один на всё; у Slack — нейтральный, без чувств и извинений.
- **Ошибки** (`L112-L129`): `error` — у упавшей задачи, не у всего плана; причина и способ исправить (переподключить,
  подождать лимит, ошибка у нас); 2–3 кнопки выхода; **сбросить статус** при любом завершении — `active`, или
  `suspended`, если ждём ответа пользователя.
- **Остановка** (`L131-L140`): по `agent_session_stopped` — отменить работу, заголовок плана «Stopped», одна строка
  «Okay, I stopped.»; **новое сообщение посреди работы — тихо начать заново** без «остановлено»; отменить ожидающие
  подтверждения вместе с запуском.
- **Конец** (`L142-L150`): заголовок — итог («Worked for 12s»), короткий отчёт со ссылками; `feedback_buttons` — в
  `context_actions` после ответа, не внутри плана.

Подтверждения (`human-in-the-loop.md`):

- **Когда спрашивать** (`L11-L31`): всегда — разрушительные действия и действия, которые дойдут до других людей;
  никогда — дешёвые, обратимые и «для себя» (реакция, черновик, заметка); инструменты MCP — по глаголам в имени
  (`send`, `delete`…). Не спрашивать обо всём — люди начинают жать не читая.
- **Шаблоны** (`L33-L57`, `L128-L156`): шлюз (предпросмотр + «Отправить» / «Изменить» / «Отмена»), набор действий
  одним сообщением с флажками (`L59-L126`), уточняющий выбор 2–4 кнопками, правка в модальном окне, запрос
  другому утверждающему. Первая строка — действие и охват; цель — по имени, не по ID; глаголы на кнопках; `primary`
  только у одобрения, `danger` + `confirm` — у разрушительного.
- **Закрыть петлю** (`L158-L181`): после решения заменить кнопки записью; каждое ожидание заканчивается ровно один
  раз — одобрено / отклонено / истекло / запуск остановлен; `response_url` живёт 30 минут и до 5 раз — дольше только
  `chat.update`.
- **Безопасность** (`L183-L200`): сомнение — не выполнять; **проверять, кто нажал**; решение идемпотентно по ID
  запроса в `value`; одобряется ровно показанное (новая версия — новый `block_id`); показывать, от чьего имени
  действие; личные подтверждения в общем канале — эфемерными сообщениями.
- **Доверие** (`L202-L210`): «Отменить» после обратимых действий, «Всегда разрешать» для класса действий с местом,
  где это отозвать.

## 11. Что берём

- **Манифест** — `agent_view`, `app_home` с вкладкой сообщений, Socket Mode, бот-области из раздела 3 (без
  пользовательских и без MCP Slack), события `app_mention`, `message.im`, `message.channels`, `message.groups`,
  `app_home_opened`, `agent_session_stopped`. Работу на бесплатном плане проверить вживую до кода.
- **Правила ответа:** личка — всегда; канал — по упоминанию; продолжение в треде без упоминания — если тред уже
  начат с ботом. Совпадает с нашим правилом упоминаний в группах.
- **Сессия агента** вместо своего «печатает»: `processing` в начале, `active` в конце и после ошибки, `suspended`,
  когда ждём ответа (вопрос или подтверждение); продление `processing` при работе дольше часа.
- **Остановка** через `agent_session_stopped`: отменить запуски треда, начатые до `event_ts`, вернуть `active`,
  одна строка. На нашей стороне — та же отмена, что у команды остановки в Telegram.
- **Стрим ответа** с `feedback_buttons` в `stopStream(blocks)`; в отличие от образца — потоковый текст модели и
  `task_update` для шагов инструментов по правилам раздела 10 (до 256 символов, `details` один раз, дождаться всех
  обновлений до `stopStream`).
- **Подтверждения** — по `human-in-the-loop.md`: проверка нажавшего, идемпотентность по ID в `value`, замена кнопок
  записью, отмена вместе с запуском, эфемерные подтверждения в каналах.
- **Вход из UI как сообщение с `metadata`** — пригодится для кнопок «Главной» и подсказок.
- **Не берём:** хранение сессий в памяти (у нас — база), случайный пропуск реакций, Slack MCP от имени
  пользователя, OAuth-вариант `app_oauth.py` (одно пространство — токены из `.env`).
