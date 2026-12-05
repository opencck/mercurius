---
title: "Computer use у провайдеров — Anthropic, OpenAI, Gemini, OpenRouter и интерфейс Cua Driver"
type: articles
sources:
  - docs/anthropic-computer-use-tool.md
  - docs/openai-computer-use.md
  - docs/openai-computer-use-integration.md
  - docs/openai-computer-use-sdk-drivers.md
  - docs/gemini-computer-use.md
  - docs/openrouter-tool-results-images.md
  - docs/cua-computer-interface.md
source: https://platform.claude.com/docs/en/agents-and-tools/tool-use/computer-use-tool, https://developers.openai.com/api/docs/guides/tools-computer-use, https://developers.openai.com/api/docs/guides/tools-computer-use-integration, https://developers.openai.com/api/docs/guides/tools-computer-use-sdk-drivers, https://ai.google.dev/gemini-api/docs/computer-use, https://openrouter.ai/docs/api_reference/responses/tool-calling, https://cua.ai/docs/cua-driver/reference/mcp-tools
fetched: 2026-12-05
reviewed: 2026-12-05
---

# Computer use у провайдеров

Конспект семи файлов из `docs/` (скачаны 2026-12-05). Ссылки — `docs/<файл>.md:L<от>-L<до> (fetched 2026-12-05)`;
в таблицах дата опущена, она одна для всех файлов. Номера строк привязаны к сохранённым файлам.

## Кратко

- У трёх провайдеров есть свой инструмент управления компьютером, и все три — **клиентские**: модель возвращает
  действие, приложение само делает снимок экрана и ввод и возвращает результат. Отличаются имена действий, параметры
  и система координат.
- **Anthropic** — набор `computer_toolset_20260801` из 17 инструментов-участников (`screenshot`, `zoom`, `left_click`,
  …); координаты — пиксели того снимка, который мы вернули; размеров экрана инструмент не принимает, а снимок больше
  лимита модели API **отклоняет**, а не уменьшает.
- **OpenAI** — инструмент `computer` Responses API: `computer_call` с массивом `actions[]`, ответ —
  `computer_call_output` со снимком; координаты — пиксели отправленного снимка. Для своей старшей модели OpenAI
  советует не его, а обычный function tool с исполнением кода, и прямо разрешает оставить свой набор UI-инструментов.
- **Gemini** — инструмент `computer_use` Interactions API с окружением `browser` / `mobile` / `desktop`; координаты
  **нормированы к 0–999**, размер снимка модель не интересует; у действия есть `intent` и может быть
  `safety_decision`.
- **Картинка в результате обычного function tool** описана у всех трёх и в OpenRouter (Responses — прямо в тексте,
  Chat Completions и Messages — в схемах). Нативный computer use Anthropic через OpenRouter **не проходит**.
- Вывод для Connections: свой function tool с единым набором действий и снимком в результате — основной путь;
  нативные инструменты — необязательная надстройка над тем же набором действий для прямых Anthropic и OpenAI.

## Навигация по источникам

### `docs/anthropic-computer-use-tool.md` (2323 строки)

| Раздел | Строки |
|---|---|
| Frontmatter оригинала: beta-заголовки, модели, платформы | L11-L50 |
| Что такое набор, 17 участников, `toolset_name` | L57-L63 |
| Security considerations | L65-L84 |
| Quick start (запрос с `computer_toolset_20260801`) | L86-L326 |
| How computer use works | L330-L357 |
| Batch actions: порядок, остановка на ошибке, текст отказа | L359-L449 |
| The computing environment | L451-L472 |
| Agent loop (примеры кода) | L484-L719 |
| Prompting, системный промпт инструмента | L721-L742 |
| Available actions (таблица 17 действий, координаты, примеры) | L744-L851 |
| Tool parameters (`configs`, запрещённые поля) | L853-L884 |
| Implement the computer use tool, обработчики | L912-L1589 |
| Handle errors | L1591-L1612 |
| Size screenshots to fit image limits | L1614-L1830 |
| Manage screenshot history | L1832-L1848 |
| Diagnose click issues | L1850-L1863 |
| Best practices: задержки, проверка действий, журнал | L1865-L2129 |
| Migrate from `computer_20251124` | L2133-L2192 |
| Earlier tool versions | L2194-L2207 |
| Limitations, Data retention, Pricing | L2211-L2248 |
| Availability: модели, платформы, beta-заголовки | L2278-L2323 |

### `docs/openai-computer-use.md` (2026 строк)

| Раздел | Строки |
|---|---|
| Примеры-витрина: code execution, запрос `computer`, возврат снимка | L13-L778 |
| Выбор пути (ComputerToolset, BrowserToolset, hosted) | L780-L790 |
| Use the SDK: окружения партнёров, первый запуск | L792-L1249 |
| Check model access, cost, and data | L1251-L1255 |
| Adapt the driver | L1265-L1269 |
| Use the API directly: code execution против `computer` | L1277-L1296 |
| Use code execution (function tool со скриптом) | L1298-L1663 |
| Use the computer tool: запрос, `actions[]`, возврат снимка | L1668-L1989 |
| Run safely | L1995-L2017 |

### `docs/openai-computer-use-integration.md` (6113 строк)

| Раздел | Строки |
|---|---|
| Watch and control a local desktop | L23-L412 |
| Prepare an environment (браузер, Docker) | L414-L1054 |
| Implement action handlers, Supported actions | L1056-L1076 |
| Normalization helpers, обработчики Playwright и xdotool | L1078-L3300 |
| Modifier-key mouse actions (`keys`) | L3302-L4742 |
| Repeat the computer-use loop | L4744-L5217 |
| Capture screenshots, `detail: "original"`, размеры | L5219-L5403 |
| Use your own UI tools, code-execution tool | L5407-L5838 |
| Handle user confirmation and consent | L5840-L5969 |
| Migration from computer-use-preview | L5971-L6113 |

### `docs/openai-computer-use-sdk-drivers.md` (337 строк)

| Раздел | Строки |
|---|---|
| Configure common controls, подтверждения | L15-L70 |
| Browser driver contract; Return browser images, `zoom` браузерного драйвера | L72-L215; L129-L133 |
| Computer driver contract (методы, `computer_screenshot`) | L217-L251 |
| Handle failures, Fix missed clicks | L269-L331; L289-L291 |

### `docs/gemini-computer-use.md` (2298 строк)

| Раздел | Строки |
|---|---|
| Обзор, минимальный пример | L14-L160 |
| How Computer Use works (цикл из четырёх шагов) | L162-L199 |
| Настройка Playwright, размер экрана примера | L214-L249 |
| 1. Send a request (инструмент `computer_use`) | L251-L407 |
| 2. Receive the model response (`function_call`, `intent`) | L409-L428 |
| 3. Execute the received actions (денормализация координат) | L430-L733 |
| 4. Capture the new environment state (`function_result` со снимком) | L735-L902 |
| Build an agent loop | L904-L1312 |
| Supported environments: таблицы действий browser / mobile / desktop | L1314-L1385 |
| Custom user-defined functions, `excluded_predefined_functions` | L1387-L1584 |
| Safety policies, overrides | L1590-L1741 |
| Prompt injection detection | L1743-L1888 |
| Acknowledge safety decision | L1890-L1934 |
| Safety best practices | L1936-L2275 |
| Model versions | L2277-L2290 |

### `docs/openrouter-tool-results-images.md` (4645 строк, сборник)

| Раздел | Строки |
|---|---|
| Страница 1. Responses API — Tool Calling | L20-L2507 |
| — Tool Responses in Conversation, **Multimodal tool outputs** | L1783-L2130 |
| Страница 2. Client Tools (Chat Completions: `role: "tool"`) | L2511-L3943 |
| Страница 3. Claude 5.5 Migration Guide; **Computer Use** | L3947-L4284; L4047-L4049, L4100, L4243, L4254 |
| Страница 4. Схемы API: `ChatToolMessage`, `ChatContentItems`, `ChatContentImage` | L4292-L4394 |
| — Messages API: `AnthropicImageBlockParam`, блок `tool_result` | L4396-L4479 |
| — Responses API: `FunctionCallOutputItem`, `InputImage`, `ComputerUseServerTool`, `OutputComputerCallItem` | L4481-L4645 |

### `docs/cua-computer-interface.md` (3364 строки, сборник)

| Раздел | Строки |
|---|---|
| Страница 1. How Cua Driver works: наблюдение, цель действия, «лестница» доставки, механизмы платформ | L20-L263 |
| Страница 2. Platform support: ОС, оконные системы Linux | L265-L432 |
| Страница 3. All tools: общие параметры, поля результата, списки инструментов | L434-L667 |
| Страница 4. Apps, windows and screen: `get_window_state`, `get_desktop_state`, `get_screen_size`, `zoom` | L669-L1712 |
| Страница 5. Click and type: `click`, `double_click`, `right_click`, `type_text`, `press_key`, `hotkey`, буфер обмена | L1714-L2535 |
| Страница 6. Pointer, cursor and browser: `drag`, `scroll`, `move_cursor`, кнопки мыши, браузер | L2537-L3364 |

## Ключевые идеи

### Сравнение нативных инструментов

| | Anthropic | OpenAI | Gemini |
|---|---|---|---|
| **Инструмент и версия** | `{"type": "computer_toolset_20260801"}` в `tools`, без beta-заголовка; набор из 17 участников, вызов — `tool_use` с именем участника и `"toolset_name": "computer"` (`anthropic-computer-use-tool.md:L59`, `L88`). Старые версии: `computer_20251124` (заголовок `computer-use-2025-11-24`) и `computer_20250124` (`computer-use-2025-01-24`) (`L2194-L2201`) | `tools: [{ type: "computer" }]` в Responses API; старый вариант — `computer_use_preview` с моделью `computer-use-preview` (`openai-computer-use.md:L1688`, `openai-computer-use-integration.md:L5971-L5980`) | `{"type": "computer_use", "environment": "browser" \| "mobile" \| "desktop"}` в Interactions API (`POST /v1/interactions`) (`gemini-computer-use.md:L263-L273`, `L386-L402`, `L1316-L1317`) |
| **Модели** | Набор: Claude Fable 5.2, Mythos 5.2, Opus 5.5, Sonnet 5.5, Haiku 5.5 и другие из списка; чужую версию инструмента модель отклоняет ошибкой 400. Opus 4.7/4.6, Sonnet 4.6, Opus 4.5 — только `computer_20251124` (`anthropic-computer-use-tool.md:L20-L49`, `L2282-L2295`) | В примерах `gpt-6.2-sol` для `computer`, `gpt-6-astra` для исполнения кода; в таблице миграции — `gpt-6.1-sol`. Точный список — раздел Tools в каталоге моделей (`openai-computer-use.md:L540`, `L1253`, `L1286`; `openai-computer-use-integration.md:L5977`) | `gemini-4-carbon`, `gemini-4-argon`, `gemini-4-neon`, `gemini-4-hydrogen`, `gemini-3.8-flash`, `gemini-3.5-flash-lite`, `gemini-3-flash-preview` (`gemini-computer-use.md:L2277-L2290`) |
| **Действия и параметры** | `screenshot` `{}`; `zoom` `region: [x0, y0, x1, y1]`; `left_click`, `right_click`, `middle_click`, `double_click`, `triple_click` — `coordinate: [x, y]` (необязателен), `text` — модификаторы `shift`/`ctrl`/`alt`/`super` через `+`; `left_click_drag` — `start_coordinate`, `coordinate`, `text`; `mouse_move` — `coordinate`; `left_mouse_down`, `left_mouse_up` `{}`; `cursor_position` `{}`; `scroll` — `scroll_direction` (`up`/`down`/`left`/`right`), `scroll_amount` (щелчки колеса), `coordinate`, `text`; `type` — `text`; `key` — `text` (`"Return"`, `"ctrl+s"`), `repeat` 1–100; `hold_key` — `text`, `duration` до 300 с; `wait` — `duration` до 300 с. Поля `action` во входе нет (`anthropic-computer-use-tool.md:L744-L762`) | `click` (`x`, `y`, `button`), `double_click` (`x`, `y`), `drag` (`path` — точки `{x, y}`), `move` (`x`, `y`), `scroll` (`x`, `y`, `scroll_x`, `scroll_y`), `keypress` (`keys` — массив), `type` (`text`), `wait`, `screenshot`; у действий мыши необязательный массив `keys` — удерживаемые модификаторы (`openai-computer-use-integration.md:L1062-L1076`, `L2112-L2158`, `L3302-L3308`; `openai-computer-use-sdk-drivers.md:L217-L231`) | Desktop: `click`, `double_click`, `triple_click`, `middle_click`, `right_click`, `mouse_down`, `mouse_up`, `move` — `x`, `y`; `type` — `text`, `press_enter`; `drag_and_drop` — `start_x`, `start_y`, `end_x`, `end_y`; `wait` — `seconds` (по умолчанию 1); `press_key`, `key_down`, `key_up` — `key`; `hotkey` — `keys`; `take_screenshot`; `scroll` — `x`, `y`, `direction`, `magnitude_in_pixels` (0–999, по умолчанию 300). У каждого действия ещё `intent`. Browser добавляет `go_back`, `navigate` (`url`), `go_forward`; mobile — `open_app`, `list_apps`, `long_press` (`gemini-computer-use.md:L1319-L1385`) |
| **Несколько действий за ход** | Да, «batch action»: несколько `tool_use` в одном ответе, исполнять **по порядку**, на первой ошибке остановиться, остальным вернуть `is_error: true` с текстом `Not executed: an earlier computer action in this turn failed.`; каждому `tool_use` — свой `tool_result`. Ограничить одним действием — `disable_parallel_tool_use` (`anthropic-computer-use-tool.md:L359-L361`, `L431-L447`, `L876`) | Да: упорядоченный `actions[]` в одном `computer_call`; ответ один — снимок после всей пачки (`openai-computer-use.md:L1786-L1809`; `openai-computer-use-integration.md:L5217-L5221`) | Возможны параллельные вызовы; на каждый — свой `function_result` (`gemini-computer-use.md:L737-L740`) |
| **Координаты** | Пиксели полного снимка, который мы вернули, начало — левый верхний угол; после `zoom` — по-прежнему в пространстве полного снимка. Если снимок уменьшен — координаты масштабировать обратно самим (`anthropic-computer-use-tool.md:L766`, `L1616`) | Пиксели отправленного снимка: «800 × 600 с экрана 1600 × 1200 — удвоить обе координаты», для обрезанного снимка добавить смещение (`openai-computer-use-sdk-drivers.md:L289-L291`; `openai-computer-use.md:L1661`) | Нормированные: в таблицах `0-999`, в коде деление на 1000 и умножение на размер экрана (`gemini-computer-use.md:L432`, `L440-L446`, `L1369`). Размер экрана в запросе не указывается (`L253`) |
| **Размер снимка: совет** | 1024×768 или 1280×720 для рабочего стола, 1280×800 или 1366×768 для веба; не выше 1920×1080; при плохой точности — 1280×720 как база (`anthropic-computer-use-tool.md:L1824-L1830`, `L1859`) | `detail: "original"`; при уменьшении «сильные результаты» на 1440 × 900 и 1600 × 900; `high` и `low` не использовать (`openai-computer-use-integration.md:L5403`) | Только пример 1440×900; советов нет (`gemini-computer-use.md:L228-L230`) |
| **Размер снимка: предел** | Opus 4.7 и новее, включая все модели набора: до 2576 px по длинной стороне и 4784 визуальных токена (`⌈w/28⌉ × ⌈h/28⌉`, около 3,75 Мп); более ранние — 1568 px и около 1,15 Мп. Набор снимок **не уменьшает**: слишком большой `tool_result` отклоняется ошибкой проверки. Больше 20 картинок в запросе — более строгий предел на сторону (`anthropic-computer-use-tool.md:L1616-L1619`, `L1836`, `L2146`) | `original` может сам уменьшить снимок до предельных размеров модели; снимок, который и после этого превышает 30 000 патчей, API **отклоняет** (`openai-computer-use-integration.md:L5403`) | Не указан |
| **Как возвращается снимок** | `tool_result` с `tool_use_id`, `"toolset_name": "computer"` и `content: [{"type": "image", "source": {"type": "base64", "media_type": "image/png", "data": …}}]`; для остальных действий хватает текста `OK`; допустимы только `text` и `image`; PNG или JPEG (`anthropic-computer-use-tool.md:L394-L428`, `L1828`, `L2144`) | `{"type": "computer_call_output", "call_id": …, "output": {"type": "computer_screenshot", "image_url": "data:image/png;base64,…", "detail": "original"}}` плюс `previous_response_id`; вместо `image_url` можно `file_id` (`openai-computer-use.md:L632-L651`, `L1823`; `openai-computer-use-sdk-drivers.md:L239`) | `{"type": "function_result", "name": …, "call_id": …, "result": [{"type": "text", "text": "{\"url\": …}"}, {"type": "image", "data": <base64>, "mime_type": "image/png"}]}` (`gemini-computer-use.md:L753-L768`) |
| **Стоимость снимка** | Около 1000–1800 входных токенов за снимок; объявление набора — около 4500 входных токенов на запрос (без `zoom` — на ~410 меньше) (`anthropic-computer-use-tool.md:L1834`, `L2234`) | Числа нет: «снимки считаются как входные изображения», ссылка на калькулятор (`openai-computer-use.md:L1254`) | Не указана |
| **Пауза после действия** | Пример: 0,5 с после клика; действие `wait` до 300 с (`anthropic-computer-use-tool.md:L1868-L1876`, `L762`) | `wait` — «дать окружению успокоиться», в примерах обработчик спит 2 с (`openai-computer-use-sdk-drivers.md:L230`; `openai-computer-use-integration.md:L2152-L2153`) | `wait` — `seconds`, по умолчанию 1; пример после действия ждёт загрузку до 5 с и ещё 1 с (`gemini-computer-use.md:L498-L503`, `L1379`) |
| **Увеличение области** | `zoom`, включён по умолчанию; возвращает область в полном разрешении, вписанную в обычные размеры снимка; отключается `configs: {"zoom": {"enabled": false}}` (`anthropic-computer-use-tool.md:L751`, `L767`, `L864-L874`) | У `computer` нет; `zoom` с `region: [left, top, right, bottom]` есть только у браузерного набора SDK (`openai-computer-use-sdk-drivers.md:L129-L133`) | Нет |
| **Подтверждения** | Просить человека перед действиями с реальными последствиями и согласием (cookie, платежи, условия); при пачке — проверять **перед каждым блоком** (`anthropic-computer-use-tool.md:L75`, `L447`) | Запрос модели — не разрешение; в пачке остановиться перед первым действием, требующим подтверждения; три уровня: передать управление, всегда спрашивать, достаточно разрешения в запросе. В SDK — `pending_safety_checks`, которые надо явно подтвердить (`openai-computer-use-integration.md:L5840-L5846`, `L5873-L5907`; `openai-computer-use-sdk-drivers.md:L38`) | `safety_decision` в аргументах вызова: при `require_confirmation` спросить человека и вернуть `safety_acknowledgement` в `function_result`; категории политик (`FINANCIAL_TRANSACTIONS`, `COMMUNICATION_TOOL`, …) и их переопределение (`gemini-computer-use.md:L1594-L1615`, `L1892-L1931`) |
| **Изоляция** | Отдельная ВМ или контейнер с минимальными правами, без чувствительных данных, список разрешённых доменов (`anthropic-computer-use-tool.md:L69-L76`) | Изолированный браузер или ВМ, список разрешённых сайтов и действий, пределы шагов, времени и стоимости (`openai-computer-use.md:L1997-L2002`) | Песочница (ВМ, контейнер, отдельный профиль), списки разрешённого и запрещённого, журнал (`gemini-computer-use.md:L2252-L2275`) |
| **Prompt injection с экрана** | Модель может выполнить инструкции со страницы или картинки; классификаторы проверяют результаты инструмента (снимки) и заставляют модель переспросить; отключается через поддержку (`anthropic-computer-use-tool.md:L78-L82`) | Содержимое экрана недоверенное и не даёт разрешений; при признаках фишинга или инъекции — остановиться и спросить (`openai-computer-use.md:L2000`; `openai-computer-use-integration.md:L5857-L5862`) | Проверка снимка на скрытые инструкции — по желанию, `enable_prompt_injection_detection` (по умолчанию `false`), с Gemini 3.5 Flash-Lite (`gemini-computer-use.md:L1743-L1750`) |

### Что ещё важно

- **Anthropic: история снимков.** На моделях набора нельзя просто выбрасывать старые снимки — это обесценивает
  сохранённые блоки размышлений; советуют уменьшать снимки и пользоваться сжатием контекста. Где чистить можно —
  пачками (оставлять три последних, чистить раз в 25 ходов), чтобы не ломать кеш
  (`docs/anthropic-computer-use-tool.md:L1838-L1848 (fetched 2026-12-05)`).
- **Anthropic: снимок без запроса.** Если пачка не кончается снимком, можно приложить его лишним блоком `image` к
  последнему результату — экономит ход (`docs/anthropic-computer-use-tool.md:L449 (fetched 2026-12-05)`).
- **Anthropic: системный промпт.** API сам добавляет промпт про «sandboxed computing environment»
  (`docs/anthropic-computer-use-tool.md:L738-L742 (fetched 2026-12-05)`) — для реального рабочего стола пользователя
  это неверное описание, его придётся уточнять своим `system`.
- **OpenAI: три пути.** Нативный `computer`, function tool с исполнением кода (PyAutoGUI или Playwright; рекомендован
  для GPT-6 Astra) и свои UI-инструменты через function calling или MCP — «модели не нужен встроенный `computer`,
  чтобы вызвать функцию, управляющую рабочим столом»
  (`docs/openai-computer-use.md:L1283-L1292 (fetched 2026-12-05)`,
  `docs/openai-computer-use-integration.md:L5407-L5417 (fetched 2026-12-05)`).
- **OpenAI: первый ход** может содержать одно действие `screenshot`; `status: "completed"` у вызова значит только, что
  модель закончила его генерировать (`docs/openai-computer-use.md:L1809 (fetched 2026-12-05)`).
- **Gemini: свои функции рядом с нативными** — `excluded_predefined_functions` убирает стандартные действия, рядом
  объявляется обычная функция (пример `yield_to_user`) (`docs/gemini-computer-use.md:L1389-L1425 (fetched 2026-12-05)`).
- **Cua Driver** — пример зрелого интерфейса того же класса, что строим мы: цель действия задаётся в каждом вызове
  (окно или рабочий стол), координаты — пиксели того снимка, который вернул драйвер, а при уменьшенном снимке драйвер
  **сам** пересчитывает их в полный кадр по `capture_id`
  (`docs/cua-computer-interface.md:L55-L66 (fetched 2026-12-05)`, `L1465-L1471`). Снимок ограничивается параметром
  `max_image_dimension` (длинная сторона) (`L1198-L1200`, `L1469`). `zoom` — углы `x1, y1, x2, y2` в пикселях снимка,
  20 % полей, вывод не шире 500 px, флаг `from_zoom` у клика переводит координаты из увеличенного кадра (`L1529-L1607`).
  На Windows снимки и клики — в физических пикселях, `get_screen_size` отдаёт и коэффициент масштаба (`L1502-L1506`).
  Результат действия несёт `effect` (`confirmed` / `unverifiable` / `suspected_noop`) и совет, как повторить
  (`L473-L484`). Ожидание после действия — до 300 мс, отключается `post_action_wait: "none"` (`L1779`).
  Платформы: Windows — UI Automation и сообщения окну; Linux X11 — AT-SPI, XTest; Wayland — с ограничениями
  (`L100-L112`, `L290-L315`).

### Картинка в результате обычного function tool

| Путь | Что сказано | Ссылка |
|---|---|---|
| Anthropic напрямую | `tool_result.content` — массив блоков `text` и `image` (base64, `media_type`). На странице показано для участников набора; схема Messages API у OpenRouter описывает то же для любого `tool_result` | `anthropic-computer-use-tool.md:L394-L428`, `L2144`; `openrouter-tool-results-images.md:L4434-L4477` |
| OpenAI напрямую (Responses) | «Tool outputs can include text and images»: `function_call_output` может вернуть снимок; пример сервиса отдаёт элементы `input_text` и `input_image` с `detail: "original"` | `openai-computer-use-integration.md:L5411`, `L5443-L5449`; `openai-computer-use.md:L1318` |
| Gemini напрямую (Interactions) | `function_result.result` — массив с `{"type": "image", "data", "mime_type"}`; показано для действий `computer_use` | `gemini-computer-use.md:L753-L768` |
| OpenRouter, Responses API | Прямо: `function_call_output.output` — строка или массив `input_text` / `input_image` / `input_file`; нетекстовые части передаются только мультимодальным моделям | `openrouter-tool-results-images.md:L2110-L2130`, `L4485-L4520` |
| OpenRouter, Chat Completions | Только схема: `content` сообщения `role: "tool"` — строка **или массив `ChatContentItems`**, среди которых `image_url`. В тексте руководства результат — строка; о передаче картинки провайдеру ничего не сказано | `openrouter-tool-results-images.md:L4296-L4353`, `L2892` |
| OpenRouter, Messages API | Схема: `tool_result.content` — строка или массив, в том числе `AnthropicImageBlockParam` | `openrouter-tool-results-images.md:L4400-L4477` |

**Нативный computer use через OpenRouter.** Messages API OpenRouter не принимает ни одну форму инструмента computer
Anthropic — запрос отклоняется на проверке
(`docs/openrouter-tool-results-images.md:L4047-L4049 (fetched 2026-12-05)`, `L4100`); слова `computer` в справке
`POST /messages` нет (`L4479`). В схеме `POST /responses` есть `computer_use_preview` (`display_width`,
`display_height`, `environment`) и выходной элемент `computer_call` (`L4559-L4643`), но это старый вариант OpenAI,
а входного элемента `computer_call_output` в схеме нет (`L4645`). Отдельной страницы OpenRouter о computer use нет.

## Практика для Connections

### Свой инструмент или нативный

Основной путь — **свой function tool** с единым набором действий и снимком в результате:

- он один работает везде: OpenRouter нативный инструмент Anthropic отклоняет, у Kimi нативного нет, у Gemini он
  привязан к Interactions API;
- картинка в результате функции описана у всех трёх провайдеров (таблица выше);
- OpenAI сам называет свои UI-инструменты допустимым путём, Gemini позволяет мешать свои функции с нативными;
- объявление набора Anthropic стоит около 4500 токенов на запрос, а его системный промпт говорит о песочнице.

Нативный инструмент — позже и только как перевод того же набора действий в адаптере провайдера: у Anthropic модель
обучена на схеме набора и результаты проверяют классификаторы инъекций, у OpenAI и Gemini есть свои сигналы
безопасности (`pending_safety_checks`, `safety_decision`), которых у function tool не будет.

### Нейтральный набор действий

| Наше действие и параметры | Anthropic | OpenAI `computer` | Gemini desktop |
|---|---|---|---|
| `screenshot` | `screenshot` | `screenshot` | `take_screenshot` |
| `zoom` `region: [x0, y0, x1, y1]` | `zoom` `region` | нет — отдельный вызов нашей функции | нет — отдельный вызов нашей функции |
| `move` `x`, `y` | `mouse_move` `coordinate` | `move` `x`, `y` | `move` `x`, `y` |
| `click` `x`, `y`, `button` (`left`/`right`/`middle`), `count` (1–3), `modifiers[]` | `left_click` / `right_click` / `middle_click` / `double_click` / `triple_click`, `coordinate`, `text` | `click` (`button`) / `double_click`, `keys`; тройного нет | `click` / `right_click` / `middle_click` / `double_click` / `triple_click`; модификаторов нет — `key_down` и `key_up` вокруг |
| `drag` `path: [[x, y], …]` (минимум две точки), `modifiers[]` | `left_click_drag` `start_coordinate`, `coordinate` (две точки) | `drag` `path` | `drag_and_drop` `start_x`, `start_y`, `end_x`, `end_y` |
| `mouse_down` / `mouse_up` `x`, `y`, `button` | `left_mouse_down` / `left_mouse_up` (без координат, после `mouse_move`) | нет | `mouse_down` / `mouse_up` `x`, `y` |
| `scroll` `x`, `y`, `direction`, `amount` (щелчки колеса), `modifiers[]` | `scroll` `scroll_direction`, `scroll_amount`, `coordinate` | `scroll` `scroll_x`, `scroll_y` — пересчёт величины в щелчки | `scroll` `direction`, `magnitude_in_pixels` — пересчёт пикселей в щелчки |
| `type` `text` | `type` `text` | `type` `text` | `type` `text`; `press_enter` → отдельный `key` |
| `key` `keys` (сочетание), `repeat` | `key` `text` (`ctrl+s`), `repeat` | `keypress` `keys[]` | `press_key` `key` / `hotkey` `keys[]` |
| `key_down` / `key_up` `key`, либо `hold` `keys`, `seconds` | `hold_key` `text`, `duration` | нет | `key_down` / `key_up` `key` |
| `wait` `seconds` | `wait` `duration` | `wait` (без аргумента) | `wait` `seconds` |
| `cursor_position` | `cursor_position` | нет | нет |

- **Координаты нашего инструмента — пиксели последнего полного снимка**, который получила модель (как у Anthropic,
  OpenAI и Cua). Перевод в координаты экрана — в одном месте клиента: коэффициент уменьшения снимка, смещение монитора,
  масштаб DPI. Для нативного инструмента Gemini адаптер переводит 0–999 в пиксели снимка до вызова клиента.
- **`zoom` не меняет систему координат:** после него координаты остаются в пространстве полного снимка (так у
  Anthropic и в браузерном наборе OpenAI). Вариант Cua с флагом `from_zoom` сложнее и не нужен.
- **Имена клавиш** у всех разные (`Return` и `ctrl+s` у Anthropic, `CTRL`/`ARROWLEFT` у OpenAI
  (`docs/openai-computer-use-integration.md:L3308 (fetched 2026-12-05)`), свои у Gemini) — нужен один словарь
  нормализации на стороне клиента.
- **Несколько действий за вызов:** принять массив действий, исполнять по порядку, остановиться на первой ошибке и
  вернуть, что выполнено, что нет; подтверждение проверять перед каждым действием, а не перед пачкой.
- **Снимок после действий** возвращать сразу в том же результате (по желанию модели — флагом), чтобы не тратить ход.
- **Пауза перед снимком** — настраиваемая, по умолчанию в пределах 0,3–1 с (значения из примеров: 0,3 с у Cua, 0,5 с у
  Anthropic, 1 с у Gemini, 2 с на `wait` у OpenAI).

### Откуда брать предел уменьшения

Предел — свойство **модели**, а не клиента: клиент Connections получает его параметром вызова (длинная сторона и
площадь), сам не решает.

- Сервер знает модель и её предел изображений; значение хранится рядом с описанием модели (как лимиты контекста).
- Значение по умолчанию, пока предел модели неизвестен, — общий знаменатель: длинная сторона не больше 1568 px и около
  1,15 Мп (предел ранних моделей Anthropic), что укладывается и в советы OpenAI (1440 × 900, 1600 × 900).
- Для моделей с высоким пределом (2576 px, 4784 визуальных токена у Anthropic; `original` у OpenAI) предел можно
  поднять, но снимок дороже; более 20 картинок в запросе к Anthropic снова ужесточают предел на сторону.
- Превышение — ошибка запроса у Anthropic и OpenAI, а не тихое уменьшение: проверять размер до отправки.
- Пропорции сохранять; формат — PNG или JPEG.

### Что остаётся открытым

1. **OpenRouter Chat Completions:** схема допускает картинку в `role: "tool"`, но текст документации этого не
   обещает. Доходит ли она до модели у каждого провайдера за OpenRouter — проверить вживую; запасной путь — Responses
   API OpenRouter (описан прямо) или снимок отдельным сообщением пользователя после результата.
2. **Gemini:** страница описывает только Interactions API. Картинка в ответе функции для **своих** функций и для
   `generateContent` на скачанных страницах не описана.
3. **Kimi** и **подписка Claude** (вход через Claude Code): о картинках в результатах инструментов и о computer use
   в скачанных материалах ничего нет.
4. **Пределы изображений OpenAI и Gemini по моделям** и стоимость снимка в токенах — на страницах Images and Vision,
   которые не скачаны.
5. **DPI и несколько мониторов:** у провайдеров только замечание про Retina (делить на 2,
   `docs/anthropic-computer-use-tool.md:L1820-L1822 (fetched 2026-12-05)`); у Cua — физические пиксели на Windows и
   один «primary» дисплей. Выбор монитора и per-monitor DPI решаем сами.
6. **Противоречие у Gemini:** текст шага 1 говорит, что модель предсказывает «пиксельные координаты, приведённые к
   высоте и ширине экрана» (`docs/gemini-computer-use.md:L253 (fetched 2026-12-05)`), а таблицы и код — 0–999 с
   делением на 1000 (`L432`, `L440-L446`).
7. **Дерево доступности** (UI Automation, AT-SPI) как второй канал наблюдения — есть у Cua, у провайдеров его нет;
   в первую версию не входит.

## Под какие вопросы открывать

- Какие действия и параметры у нативного инструмента провайдера — таблица сравнения и исходные таблицы:
  `docs/anthropic-computer-use-tool.md:L744-L762`, `docs/openai-computer-use-integration.md:L1062-L1076`,
  `docs/gemini-computer-use.md:L1363-L1385`.
- В какой системе координат отвечает модель и как масштабировать — строка «Координаты».
- Какого размера делать снимок и что будет при превышении — строки о размере снимка, раздел «Откуда брать предел».
- Можно ли вернуть картинку из обычной функции и пройдёт ли это через OpenRouter — раздел «Картинка в результате».
- Как оформить подтверждения и что считать недоверенным — строки «Подтверждения», «Изоляция», «Prompt injection».
- Как устроен готовый драйвер для Windows и Linux (цели, «лестница» доставки, проверка результата, `zoom`) —
  `docs/cua-computer-interface.md`, страницы 1 и 3–6.
- Как перейти на нативный инструмент Anthropic или OpenAI — `docs/anthropic-computer-use-tool.md:L2133-L2192`,
  `docs/openai-computer-use-integration.md:L5971-L5980`.

## Оценка

- **Полнота.** Anthropic — одна исчерпывающая страница: действия, координаты, пределы, история, цена. OpenAI — три
  страницы, из которых половина — повторяющийся код на шести языках; точные пределы изображений и цена вынесены на
  другие страницы. Gemini — действия и безопасность описаны хорошо, размеры и цена — никак.
- **Надёжность.** Первичная документация провайдеров, актуальная на дату скачивания; имена моделей и версии
  инструментов меняются часто — перед кодом сверять. Вывод о картинке в `role: "tool"` у OpenRouter опирается на
  схему, а не на описание поведения.
- **OpenRouter.** Страницы 1–3 сохранены целиком, справка API — выдержками схем (полные страницы — около 30 тыс.
  строк). Отдельного материала о computer use у OpenRouter нет: есть две фразы в руководстве по миграции.
- **Cua.** Справка сгенерирована из драйвера, описания местами скопированы с macOS в разделы Linux и Windows
  («Retina», «TCC») — параметры Windows и Linux сверять по вкладкам платформ.
- **Для Меркурия:** достаточно, чтобы зафиксировать набор действий, систему координат и формат результата; до кода
  нужна одна проверка вживую — картинка в результате функции через каждый наш путь к моделям.
