# packages/ — индекс пакетов Меркуриуса

Компоненты Меркуриуса, вынесенные в отдельные репозитории `github.com/opencck/mercurius-<имя>`, подключены сюда
git-сабмодулями (ветка `master`). Правила — в [CLAUDE.md](../CLAUDE.md) (пункт «Пакеты») и
[Качество кода и CI](../brief/requirements.md#качество-кода-и-ci).

## Подключённые пакеты

| Пакет | Каталог | Коммит | Проверено | Назначение |
|-------|---------|--------|-----------|------------|
| [mercurius-llm](https://github.com/opencck/mercurius-llm) | [llm/](llm/) | `f0fdda3` | 2026-12-16 | Единый интерфейс вызова LLM, адаптеры OpenRouter, OpenAI (Chat Completions и Responses), Anthropic, Bedrock, Gemini и Vertex; клиент сервиса antigravity |
| [mercurius-connectors](https://github.com/opencck/mercurius-connectors) | [connectors/](connectors/) | `f3faf4b` | 2026-12-09 | Маршруты исходящих соединений: напрямую, HTTP CONNECT, SOCKS5, VLESS |
| [mercurius-messenger](https://github.com/opencck/mercurius-messenger) | [messenger/](messenger/) | `7386d4d` | 2027-01-01 | Общая модель канала связи: возможности, необязательные интерфейсы, маршрутизация, очередь по чатам, тест договора канала, канал WebSocket |
| [mercurius-messenger-slack](https://github.com/opencck/mercurius-messenger-slack) | [messenger-slack/](messenger-slack/) | `eef86ee` | 2026-12-16 | Адаптер Slack: Socket Mode, Web API, разбор событий, канал, кнопки Block Kit, файлы, манифест приложения |
| [mercurius-messenger-telegram](https://github.com/opencck/mercurius-messenger-telegram) | [messenger-telegram/](messenger-telegram/) | `08fec95` | 2027-01-01 | Адаптер Telegram Bot API: канал, разбор обновлений, long polling, webhook |
| [mercurius-search](https://github.com/opencck/mercurius-search) | [search/](search/) | `a2c9413` | 2026-12-09 | Поиск в интернете за одним интерфейсом: SearXNG, Brave, Tavily, OpenRouter, порядок и кеш |
| [mercurius-i18n](https://github.com/opencck/mercurius-i18n) | [i18n/](i18n/) | `5785c88` | 2027-01-01 | Тексты агента на русском, английском и китайском (упрощённое письмо): `Translator`, каталоги, формы числа |
| [mercurius-mcp-client](https://github.com/opencck/mercurius-mcp-client) | [mcp-client/](mcp-client/) | `73fa8a2` | 2026-12-09 | Клиент MCP: JSON-RPC по Streamable HTTP, инструменты и ресурсы постранично, файлы в результате; тексты — снаружи (`McpTexts`) |
| [mercurius-memory](https://github.com/opencck/mercurius-memory) | [memory/](memory/) | `f7107e6` | 2026-12-09 | Память: факты с версиями и происхождением, вспоминание по ключам и HRR, предложения владельцу агента, ядро, ночная проверка; хранилища PostgreSQL и в памяти, свои миграции |
| [mercurius-todo](https://github.com/opencck/mercurius-todo) | [todo/](todo/) | `ba9971a` | 2026-12-09 | Список дел беседы: пункты со статусами и подзадачами, замена или слияние по номеру, показ несделанного, хранилища в памяти и на PostgreSQL |
| [mercurius-peer](https://github.com/opencck/mercurius-peer) | [peer/](peer/) | `d898e47` | 2026-12-31 | Связь с агентами по A2A: ключи P-256 и подписи, клиент (карточка с доказательством ключа, задачи, отмена, файлы), WebSocket с рукопожатием ключей, живые соединения, модели соседа (список, вызов потоком, файлы вызова частями), инструменты сети и моделей для клиентов MCP (`Mcp\NetworkTools`, `Mcp\ModelTools`) |
| [mercurius-device](https://github.com/opencck/mercurius-device) | [device/](device/) | `2e56dec` | 2026-12-24 | Серверная сторона протокола устройств: ключ P-256 и рукопожатие, двоичные кадры потоков с кредитным окном, сессия JSON-RPC в обе стороны |

Репозиторий `mercurius-command-policy` заведён, код пока в основном репозитории (`src/CommandPolicy/`) — так и сказано в его README (2026-11-20); срока выноса нет. `mercurius-browser-service` не используется: сервис браузера — модуль `mercurius-browser`.

## Клиенты

Программы, которые ставятся на машину пользователя, — сабмодули в `clients/` ([машины пользователя](../brief/connections.md#клиент-и-размещение-кода)).

| Клиент | Каталог | Коммит | Проверено | Назначение |
|--------|---------|--------|-----------|------------|
| [mercurius-ui](https://github.com/opencck/mercurius-ui) | [../clients/ui/](../clients/ui/) | `d76a99d` | 2027-01-01 | Общая основа клиентского приложения: вход через Telegram (бот с QR, OpenID Connect), работа без сети, управление проектом и агентом, вид «консоль» (плитка `dockview-vue`, сеанс, раскладка на сервере), вид «чат» (боковая панель проектов и чатов, лента, ввод, страница проекта), возможности носителя и подтверждение перехода по ссылке, протокол устройства и приложения (рукопожатие, JSON-RPC, досылка, квитанции, проверка связи), состояние, каркас с языком, темой и видом, безопасный рендер Markdown, компоненты Vue 3 + Nuxt UI, тема по `DESIGN.md` (лежит в корне репозитория), Storybook |
| [mercurius-desktop](https://github.com/opencck/mercurius-desktop) | [../clients/desktop/](../clients/desktop/) | `ebed55c` | 2027-01-01 | Клиент для рабочего стола (Electron, Vite, Vue 3, Nuxt UI) на общей основе `mercurius-ui`: вход строкой `mdc1.` как устройство типа `chat`, чаты и беседа по протоколу клиентского приложения; ключ и соединение — в главном процессе (ключ через `safeStorage`), страница работает с протоколом через узкий мост |
| [mercurius-connect](https://github.com/opencck/mercurius-connect) | [../clients/connect/](../clients/connect/) | `3d0394a` | 2026-12-30 | Клиент машины на Go: ключ устройства, рукопожатие, сессия с потоками, повтор соединения, команды оболочек, файлы, соединения TCP по списку направлений, экран и ввод по `--screen`, запись микрофона по `--audio`, рабочий каталог и каталоги проектов, события для программы и команды во ввод, обновление и автозапуск; команда `mercurius-connect` |
| [mercurius-tinyasr](https://github.com/opencck/mercurius-tinyasr) | [../clients/tinyasr/](../clients/tinyasr/) | `c226552` | 2026-12-17 | Спутник локальной диктовки клиента для рабочего стола на tinyasr (GPL-3.0-or-later): строки JSON через stdin и stdout, модель `en-ru-uk` с проверкой сумм |

## Модули: сервисы, MCP, скиллы

Тяжёлое и необязательное — отдельные репозитории сабмодулями в `services/`, `mcp/`, `skills/`, сервис — в своём профиле
compose, по умолчанию выключен ([Модули: сервисы, MCP и скиллы](../brief/skills-mcp.md#модули-сервисы-mcp-и-скиллы)). Журнал модулей ведётся
здесь же.

| Модуль | Каталог | Коммит | Проверено | Профиль | Назначение |
|--------|---------|--------|-----------|---------|------------|
| [mercurius-web](https://github.com/opencck/mercurius-web) | [../services/web/](../services/web/) | `9ae48af` | 2027-01-01 | `web` (включён по умолчанию) | Веб-приложение на адресе агента: браузер, PWA (работа без сети), Telegram Mini App без скрипта Telegram, вход через Telegram; статика за непривилегированным nginx, заголовки безопасности ставит ядро |
| [mercurius-media-video](https://github.com/opencck/mercurius-media-video) | [../services/media-video/](../services/media-video/) | `839b8ad` | 2026-12-09 | `media-video` | ffmpeg за HTTP API: кадры и звук видео, конвертация аудио, монтаж по описанию в JSON |
| [mercurius-media-docs](https://github.com/opencck/mercurius-media-docs) | [../services/media-docs/](../services/media-docs/) | `5631856` | 2026-12-09 | `media-docs` | Текст docx, pptx, xlsx, odt, PDF, RTF и сборка docx, xlsx, pptx по описанию (Python) |
| [mercurius-browser](https://github.com/opencck/mercurius-browser) | [../services/browser/](../services/browser/) | `631da90` | 2026-12-31 | `browser` | Chromium с окном под puppeteer-core за API на Fastify, проверка адресов |
| [mercurius-skill-creator](https://github.com/opencck/mercurius-skill-creator) | [../skills/skill-creator/](../skills/skill-creator/) | `f7daa12` | 2026-12-29 | — | Встроенный скилл: создание и доработка скиллов агентом |
| [mercurius-skill-memory-file](https://github.com/opencck/mercurius-skill-memory-file) | [../skills/memory-file/](../skills/memory-file/) | `370725b` | 2026-12-29 | — | Встроенный скилл: сжатие и порядок в `MEMORY.md` участника |
| [mercurius-skill-context-compact](https://github.com/opencck/mercurius-skill-context-compact) | [../skills/context-compact/](../skills/context-compact/) | `abc9f33` | 2026-12-09 | — | Встроенный скилл: шаблон резюме при сжатии беседы ([шаблон пересказа](../brief/agent-loop.md#шаблон-пересказа-скилл-context-compact)) |
| [mercurius-telegram-bot-api](https://github.com/opencck/mercurius-telegram-bot-api) | [../services/telegram-bot-api/](../services/telegram-bot-api/) | `1d548d7` | 2026-12-09 | `telegram-api` | Локальный сервер Bot API из исходников tdlib (файлы до 2000 МБ) |
| [mercurius-claude-code](https://github.com/opencck/mercurius-claude-code) | [../services/claude-code/](../services/claude-code/) | `33394f5` | 2026-12-22 | `claude-code` | Claude по подписке владельца агента: официальный Claude Code как клиент одного вызова модели; пока каркас — здоровье, вход, окружение CLI |
| [mercurius-antigravity](https://github.com/opencck/mercurius-antigravity) | [../services/antigravity/](../services/antigravity/) | `74b3289` | 2026-12-16 | `antigravity` | Модели плана Google Antigravity владельца агента: официальный `agy` как клиент одного вызова модели за Chat Completions. Условия Google такое использование запрещают — выключен по умолчанию; проверен на подставном `agy` |
| [mercurius-whisper](https://github.com/opencck/mercurius-whisper) | [../services/whisper/](../services/whisper/) | `b5cb750` | 2026-12-09 | `whisper` | Распознавание речи faster-whisper с API, совместимым с OpenAI (Python, стандартная библиотека HTTP) |
| [mercurius-nemotron](https://github.com/opencck/mercurius-nemotron) | [../services/nemotron/](../services/nemotron/) | `0159fe6` | 2026-12-17 | `nemotron` | Распознавание речи по ходу речи: NVIDIA Nemotron 3.5 ASR Streaming на sherpa-onnx, поток по WebSocket и файл по API, совместимому с OpenAI (Python, стандартная библиотека HTTP) |
| [mercurius-parakeet](https://github.com/opencck/mercurius-parakeet) | [../services/parakeet/](../services/parakeet/) | `9d7cfa4` | 2026-12-17 | `parakeet` | Распознавание речи на процессоре моделями NVIDIA Parakeet и Nemotron (Rust, parakeet-rs): запись и поток — модель речи `parakeet:<модель>` |
| [mercurius-voiceprint](https://github.com/opencck/mercurius-voiceprint) | [../services/voiceprint/](../services/voiceprint/) | `2c54c53` | 2026-12-17 | `voiceprint` | Голоса при любой модели речи на процессоре (Rust, parakeet-rs): кто говорит когда — Nemotron-3 Diarization, чей голос — отпечатки CAM++; запись, поток, образец |
| [mercurius-llama](https://github.com/opencck/mercurius-llama) | [../services/llama/](../services/llama/) | `3548d93` | 2026-12-09 | `llama` | Локальные модели: `llama-server` из llama.cpp за API OpenAI, модель GGUF в `storage/llama`; провайдер `llamacpp:` |
| [mercurius-mail-mcp](https://github.com/opencck/mercurius-mail-mcp) | [../mcp/mail/](../mcp/mail/) | `d7826b3` | 2026-11-26 | — | MCP-сервер почты по stdio, один ящик на процесс: свой асинхронный IMAP и SMTP, проверка подлинности отправителя; ставится в песочницу, обёртка — в ядре |
| [mercurius-mcp-ssh](https://github.com/opencck/mercurius-mcp-ssh) | [../mcp/ssh/](../mcp/ssh/) | `8ee4a78` | 2026-12-09 | — | MCP-сервер SSH: команда, файл, проба порта, закреплённый ключ хоста, маршруты, sudo через stdin; ставится в песочницу, обёртка — в ядре |
| [mercurius-mcp-gemini-api](https://github.com/opencck/mercurius-mcp-gemini-api) | [../mcp/gemini-api/](../mcp/gemini-api/) | `4a349c7` | 2026-12-16 | — | MCP-сервер медиа Google по ключу Gemini API: картинки, речь, музыка, видео, транскрипция, анализ файлов, фоновые исследовательские агенты — на официальном клиенте gemini-api закреплённой версии; ставится в песочницу |
`b947b4b` | 2026-12-03 | — | Мост MCP к агенту Меркуриуса по A2A: личная беседа, проекты, места, события, справочник сети, модели экземпляра (контракт провайдера моделей от MCP); для Claude Code, Claude Desktop, hermes и Меркуриуса; ключ клиента P-256, закрепление ключа агента; исходники, phar или образ Docker |

## Как работать с пакетом

- Код пакета правится в его каталоге и коммитится в его репозиторий (`master`), затем в основном репозитории
  коммитится новый указатель сабмодуля.
- В основном `composer.json` пакеты подключены Composer-репозиториями типа `path` с копированием (`symlink: false`).
  Версия у пакета всегда `dev-master`, поэтому `composer update` копию не обновляет: после правки пакета —
  `rm -rf vendor/opencck/mercurius-<имя> && composer install`.
- В Docker-образ пакеты попадают при сборке из каталога `packages/` (после `git submodule update --init`).
- У каждого пакета свой `composer check` и свой CI.

## Журнал

- **2027-01-01 — горячие клавиши устройства и порядок строки вида «Консоль».** `mercurius-ui` `d76a99d`, `mercurius-desktop` `ebed55c`, `mercurius-web` `9ae48af`: клавиши приложения показываются и меняются в управлении (группа «Это устройство»), хранятся на устройстве; в строке над плиткой — проект, новая консоль, чаты, панели, а «Раскладка» и «Команды» у правого края ([Горячие клавиши](../brief/client-app.md#горячие-клавиши)); клиент для рабочего стола v0.25.0.
- **2027-01-01 — пересланное сообщение называет, чьи это слова.** `mercurius-messenger` `7386d4d`, `mercurius-messenger-telegram` `08fec95`, `mercurius-i18n` `5785c88`: поле `forwardedFrom` входящего сообщения, его разбор из `forward_origin` Telegram и слова шапки «переслано от …» на трёх языках; в ядре — шапка, пересылка вслед за обращением в группе ([Пересланные сообщения](../brief/channels.md#пересланные-сообщения)).
- **2026-12-31 — Окно страницы уходит вместе с ней.** `mercurius-browser` `631da90`, `mercurius-peer` `d898e47`: страницу с открытым окном покинули — вопрос участнику снимается сразу; взгляд соседа на страницу, которая ждёт ответа, приходит без ожидания кадра.
- **2026-12-31 — Окно страницы ждёт того, кто действует.** `mercurius-browser` `4a27f80`, `mercurius-peer` `d680c7e`: действие во вкладке само значит присутствие: окно, которое оно открыло, ждёт ответа и через 15 секунд после последнего кадра; взгляд соседа не теряет состояние вкладки.
- **2026-12-31 — Первый кадр вкладки и ход соседа.** `mercurius-peer` `8e53b6e`, `mercurius-browser` `0db3e97`: вкладка, которую никто не смотрел, показывает страницу как есть сейчас; пропущенные аргументы инструментов Control заполняются; задача называет номер хода.
- **2026-12-31 — Вкладка целиком в панели.** `mercurius-ui` `fde1946`, `mercurius-web` `1bf9632`, `mercurius-desktop` `23b17a1`: кадр умещается в высоту панели, вкладка открывается и по названию.
- **2026-12-31 — Проверка отправки файла.** `mercurius-browser` `406b7c7`: живая проверка сервиса отправляет форму с файлом человека.
- **2026-12-31 — Управление по A2A.** `mercurius-i18n` `2e251e3`, `mercurius-peer` `39cd2e1`: метод `Control` и событие `ControlEvent`, инструменты MCP по группам, тексты `peer_control`; мост `mercurius-mcp-a2a` `0919a34` спрашивает у агента, что у него есть.
- **2026-12-31 — Управление вкладкой браузера в приложении.** `mercurius-ui` `5764204`, `mercurius-web` `1c50fa7`, `mercurius-desktop` `050750c`: живой показ вкладки с управлением, вопросы страницы, окна вкладки, ссылка на вкладку в вебе и Mini App; выпуск 0.24.0 клиента для рабочего стола
- **2026-12-31 — управление вкладкой браузера.** `mercurius-browser` `1719b5f`, `mercurius-i18n` `805974a`: человек видит вкладку вживую и действует в ней рядом с агентом: ввод, окна страницы, файлы, буфер; страница, открытая страницей, — окно вкладки; у браузера каждого профиля свой экран.
- **2026-12-31 — возможности по сервисам.** `mercurius-ui` `1b55770`, `mercurius-i18n` `7d12c59`, `mercurius-web` `91858e2`, `mercurius-desktop` `bea8dd3`: панель, чей сервис у агента выключен, приложение не показывает, а открытая говорит, что сервис выключен.
- **2026-12-29 — свой редактор, дерево файлов и значки.** Новый репозиторий `mercurius-editor` `a92b377` — сабмодуль
  `packages/editor` репозитория `mercurius-ui`: показ текста до 512 КБ виртуальными строками, выделение, поиск,
  пометки изменений, вставки «как было», раскраска от приложения. `mercurius-ui` `38310cf`: дерево файлов, значки
  `file-icons` (таблица и шрифты собраны `scripts/icons.mjs`), `CodeView` поверх редактора, подсветка файла частями.
  Редактор приходит в `web` и `desktop` обычной зависимостью `mercurius-ui`; в приложениях ещё не показан
  ([спецификация](../brief/client-app.md#обозреватель-файлов)).

- **2026-12-31 — просмотр вкладок браузера, все субагенты в панели.** `mercurius-browser` `7564f67`: `/tabs/shot` — снимок
  вкладки для зрителя, `/tabs` с `set` — все профили участника или проекта, последние вызовы и своё окно у каждой вкладки.
  `mercurius-ui` `7422f8c`: просмотр вкладки в панели «Браузер», субагенты «в ходе» и «в фоне» в одной панели.
  `mercurius-web` `43e626c`, `mercurius-desktop` `7bd2663` (0.23.0) — та же основа. `mercurius-i18n` `6e53b1f`: справка о себе называет панель «Браузер».
- **2026-12-31 — порядок ленты, мысли и ход субагента.** `mercurius-messenger` `21b3b8e`: шаги с текстом и частями,
  события чата уходят по номерам. `mercurius-ui` `26a54de`, `mercurius-web` `022d4cb`, `mercurius-desktop` `bff3018` (v0.22.0):
  действия, мысли и сообщения по порядку, ждущее сообщение под работой, работа субагента открывается
  ([спецификация](../brief/client-app.md#порядок-ленты)).
- **2026-12-31 — запись MCP, которую одобряющий не видел.** `mercurius-i18n` `6dbb4fc`: ответ `/mcp on` с записью и командой
  одобрения, строка справки.
- **2026-12-31 — переменные на карточке записи MCP.** `mercurius-i18n` `0a92665`: строки переменных, заголовков и обрезанного
  значения, отказ переменной загрузчика программ по имени.
- **2026-12-30 — раздел справки о средах песочницы.** `mercurius-i18n` `b5e9faf`: как поставить и выбрать другую версию
  Node.js ([спецификация](../brief/agent-loop.md#версии-nodejs)).
- **2026-12-30 — меню правой кнопки в тексте файла.** `mercurius-editor` `f748583`, `mercurius-ui` `376c477`,
  `mercurius-web` `5c90635`, `mercurius-desktop` `6ab6cce` (v0.21.5): вырезать, копировать, вставить, выделить всё, найти.
- **2026-12-30 — нижняя строка панелей одной высоты.** `mercurius-ui` `beddf1c`, `mercurius-web` `c31a204`,
  `mercurius-desktop` `2a7e70b` (v0.21.4): один стиль у строки консоли, панелей и ветки.
- **2026-12-30 — обмен git значками.** `mercurius-ui` `caa42fa`, `mercurius-web` `c6149d3`, `mercurius-desktop`
  `5681892` (v0.21.3): `fetch`, `pull`, `push` и удалённые репозитории — значки в строке ветки, название при наведении;
  без удалённого репозитория обмен приглушён и говорит почему.
- **2026-12-30 — раскладка консолей не теряется.** `mercurius-ui` `ffa8e22`, `mercurius-web` `077549c`,
  `mercurius-desktop` `fd25a0c` (v0.21.2): изменение последней секунды записывается при уходе из вида или со страницы,
  непринятая запись повторяется ([спецификация](../brief/client-app.md#раскладка-панелей)).
- **2026-12-30 — огрехи, найденные при проверке вживую.** `mercurius-ui` `5a14683`, `mercurius-web` `027d2f9`,
  `mercurius-desktop` `2b6b638` (v0.21.1): выбор контекста панели открывает и её название, окно имени файла говорит,
  почему имя не подходит.
- **2026-12-30 — обозреватель в ежедневной работе.** `mercurius-connect` `3d0394a` (v0.14.0): тексты до 10 МБ
  частями. `mercurius-ui` `5c4b1da` с редактором `57d0ebc` (каретка после щелчка в другое место),
  `mercurius-web` `1cb03b5`, `mercurius-desktop` `905b0b0` (v0.21.0): раскладка больше не переписывается по
  кругу двумя клиентами, правка с первого ввода, перенос мышью, файл на панель и в новое окно, кнопки обмена git,
  масштаб всех панелей; `mercurius-i18n` `b103c66`: справка.
- **2026-12-30 — машины участников и личный чат в проекте.** `mercurius-i18n` `a98f2d7`, `mercurius-ui`
  `37fe3c8`, `mercurius-web` `5213db4`, `mercurius-desktop` `9130d5c` (v0.20.30), `mercurius-connect` `4ffdb2e` (только README):
  каталог проекта на машине служит тем, кто пишет в проекте, личный чат открывается в консоли любого проекта.
- **2026-12-30 — огрехи обозревателя, найденные вживую.** `mercurius-ui` `369fdfe`, `mercurius-web` `b9b3df4`,
  `mercurius-desktop` `5d58a1d` (v0.20.29): каретка после сохранения стоит, вкладки идут за новым именем файла, Esc
  сперва закрывает меню, автор строки виден в узкой панели.

- **2026-12-30 — ветки, сравнение и авторы строк.** `mercurius-connect` `4e69191` (v0.13.0): вопросы
  `branches`, `compare`, `blame` ([методы](../clients/connect/BRIEF.md#методы-обозревателя)). `mercurius-ui`
  `f07bb0a` с редактором `e5cbb9e` (подписи у строк), `mercurius-web` `39bedde`,
  `mercurius-desktop` `d6d765a` (v0.20.28): линии веток, выбор и сравнение веток, авторы строк на вкладке
  файла; `mercurius-i18n` `e0eb36e`: справка.

- **2026-12-30 — правка файлов в обозревателе.** `mercurius-connect` `5205e1b` (v0.12.0): правка, корзина и
  слежение на машине ([методы](../clients/connect/BRIEF.md#методы-обозревателя)). `mercurius-ui` `e39fe56` с редактором
  `8f0fed4`, `mercurius-web` `a290c09`, `mercurius-desktop` `12a05e8` (v0.20.27): правка текста
  на вкладке, создание, переименование и удаление; `mercurius-i18n` `3c6e66b`: справка.

- **2026-12-29 — действия git в обозревателе.** `mercurius-connect` `81c92bf` (v0.11.0): действия git на машине
  ([действия](../clients/connect/BRIEF.md#методы-обозревателя)); хуки из настроек репозитория и `core.alternateRefsCommand` не
  запускаются, сквозь соединение каталогов Windows клиент не читает. `mercurius-ui` `5c2c60e`, `mercurius-web`
  `2836ff1`, `mercurius-desktop` `f8e9037` (v0.20.26): индекс, откат, коммит, удалённые репозитории, автор
  коммитов; `mercurius-i18n` `6921a81`: справка и слова инструментов.

- **2026-12-29 — машины в обозревателе.** `mercurius-connect` `d0081c0` (v0.10.0): каталоги машины и их git для
  обозревателя ([методы](../clients/connect/BRIEF.md#методы-обозревателя)); исправлено: соединение NTFS (junction) внутри
  разрешённой папки давало прочитать список и записать файл вне её — машинам на Windows обновиться.
  `mercurius-ui` `ae6a99a`, `mercurius-web` `97d620c`, `mercurius-desktop` `5f2bc21` (v0.20.25): выбор источника в
  панели файлов; `mercurius-i18n` `8a05c78`: раздел `machines` справки.

- **2026-12-29 — история в обозревателе.** `mercurius-ui` `ee7da1b`, `mercurius-web` `045af25`, `mercurius-desktop`
  `4b041c1` (v0.20.24): панель «История», вкладка коммита, история файла и сравнение нынешнего файла с коммитом
  ([спецификация](../brief/client-app.md#панель-истории)); `mercurius-i18n` `6fa8b55`: раздел `files` справки.

- **2026-12-29 — git в обозревателе.** `mercurius-ui` `c42bf89`, `mercurius-web` `febc079`, `mercurius-desktop`
  `fd62699` (v0.20.23): состояния файлов, режим «Изменённые», создание и удаление репозитория, изменения файла поверх
  текста и бок о бок ([спецификация](../brief/client-app.md#git-в-обозревателе)); `mercurius-editor` `96af0a6`: слова
  свёрнутых строк видны при прокрутке вбок; `mercurius-i18n` `1993315`: раздел `files` справки. v0.20.22 не использовать:
  её `package-lock.json` закрепил прежний редактор.

- **2026-12-29 — файлы участника и проекта в приложении.** `mercurius-ui` `6b48430`, `mercurius-web` `daf4abc`,
  `mercurius-desktop` `6221a33` (v0.20.21): [панель файлов](../brief/client-app.md#панель-файлов) и
  [вкладка файла](../brief/client-app.md#вкладка-файла-и-редактор) в обоих видах, протокол `explorer.*`; редактор
  `mercurius-editor` `a92b377`; `mercurius-i18n` `06e9c2f`: раздел `files` справки.

- **2026-12-29 — референс значков файлов.** `mercurius-ui` `af6fb98`: сабмодуль `references/file-icons-atom`
  (`file-icons/atom` `d2ead27`) и индекс `references/README.md` — источник таблицы значков
  [обозревателя файлов](../brief/client-app.md#панель-файлов). Кода нет, `web` и `desktop` не менялись.

- **2026-12-27 — выход спрашивает.** `mercurius-ui` `773d156`, `mercurius-web` `b0d233d`,
  `mercurius-desktop` `dd9fd98` (v0.20.20): кнопка «Выйти» и пункт «Забыть этого агента на этом
  устройстве» сначала открывают окно подтверждения
  ([выход из приложения](../brief/client-app.md#выход-из-приложения)).

- **2026-12-25 — отметки проектов, их создание и удаление.** `mercurius-ui` `138bb00`, `mercurius-web`
  `f79b698`, `mercurius-desktop` `ac35b9f` (v0.20.19): знаки работы, ожидания и нового у проектов,
  «Новый проект» и «Удалить проект», копирование ссылки и выделения первыми в меню правой кнопки; `mercurius-i18n`
  `7ea4c05`: тексты команд `/project new|delete`, карточки удаления и справки `self.projects`
  ([отметки проектов](../brief/client-app.md#отметки-проектов)).

- **2026-12-24 — полный доступ к машине и обрывы связи.** `mercurius-connect` `9b67c8f` (v0.9.0): команда переживает
  обрыв (`exec` с `key`, `exec.result`, `exec.cancel`), частая проверка связи, `--admin`; `mercurius-device` `2e56dec`:
  до 32 возможностей в `hello`; `mercurius-i18n` `751874b`: тексты прав, обрывов и команды подключения.
  `mercurius-ui` `e5f2ce6`, `mercurius-web` `d26f307`, `mercurius-desktop` `9e2be8f` (v0.20.18): без строки и
  пометки о ждущих сообщениях ([работа при обрывах](../brief/connections.md#работа-при-обрывах-связи)).

- **2026-12-24 — правка и удаление своих сообщений.** `mercurius-i18n` `e4fe496`: тексты `own_messages` и
  дополнение справки `self.channels`.

- **2026-12-24 — задание завершает само себя.** `mercurius-i18n` `689d30e`: тексты `job_finish`, чтение списка
  заданий из запуска и дополнение справки `self.jobs`.

- **2026-12-24 — несколько файлов сразу.** `mercurius-messenger` `97f4dd7`: очередь чата собирает файлы,
  присланные вместе, в одно сообщение (`filesDelay`, `filesLimit`, поле `moreFiles`), склеенный текст сохраняет все
  поля первой части; `mercurius-messenger-telegram` `8b630b0`: адаптер помечает файл, за которым могут идти другие
  ([несколько файлов сразу](../brief/internet.md#несколько-файлов-сразу)).

- **2026-12-23 — ход ждёт решения и напоминание о карточке.** `mercurius-messenger` `12d57c0`: состояние
  сеанса `waiting`; `mercurius-messenger-slack` `eef86ee`: сеанс при нём остаётся в работе;
  `mercurius-i18n` `589613d`: тексты напоминания и справка о себе; `mercurius-ui` `f99bfee`, `mercurius-web`
  `660d309`, `mercurius-desktop` `5a265f5` (`v0.20.17`): рука вместо кружка работы у чата, который ждёт решения
  ([ход ждёт решения](../brief/client-app.md#ход-ждёт-решения),
  [напоминание о карточке](../brief/agent-loop.md#напоминание-о-карточке)).

- **2026-12-23 — голоса озвучки и голоса людей.** `mercurius-i18n` `c4e8c38`: строки каталога `voices` и
  `voice_generate` говорят, чем они отличаются ([редкие инструменты](../brief/agent-loop.md#редкие-инструменты--за-мостом)).

- **2026-12-23 — редкие инструменты за мостом и понятные ошибки.** `mercurius-i18n` `0a080f2`: строки каталога
  редких инструментов, короткие описания, поиск по справке о себе, ошибки аргументов
  ([редкие инструменты](../brief/agent-loop.md#редкие-инструменты--за-мостом)).

- **2026-12-23 — разметка подписи и картинка поста.** `mercurius-messenger` `84a002b`,
  `mercurius-messenger-telegram` `054de08`, `mercurius-messenger-slack`
  `15a3dd7`: режим разметки подписи, отказ вместо обрезки, правка подписи;
  `mercurius-i18n` `0db5ff1`: тексты и справка о себе ([подпись к файлу](../brief/channels.md#подпись-к-файлу)).

- **2026-12-23 — отзыв сообщения, отправленного во время хода.** `mercurius-messenger` `d488fb9`:
  `returnUpload`; `mercurius-i18n` `a581241`: справка о себе; `mercurius-ui` `46af914`,
  `mercurius-web` `afaba8f`, `mercurius-desktop` `6a7efdf` (0.20.16): «вверх», Esc, Ctrl+X и
  кнопки у ждущих сообщений ([отзыв сообщения](../brief/client-app.md#отзыв-сообщения)).

- **2026-12-23** — `mercurius-ui` `6493455`, `mercurius-web` `2b51e4a`, `mercurius-desktop` `2d3451b` (0.20.15):
  консоль открывается на полную высоту и у тех, у кого в системе включено «меньше движения».

- **2026-12-23** — `mercurius-messenger` `2b77498`: `giveUpload()` — загрузка клиентского приложения для места другого
  мессенджера вместе с вложением для агента.
- **2026-12-23** — `mercurius-ui` `4557a77`, `mercurius-web` `97f5964`, `mercurius-desktop` `f9dc72f` (0.20.14),
  `mercurius-i18n` `1c9d6be`: в строке хода консоли — шаг, полученные токены и расход; подсказка следующего сообщения — в любом
  чате, где человек пишет; у резюме беседы назван размер.

- **2026-12-23** — `mercurius-ui` `5a63da9`, `mercurius-web` `1e43268`, `mercurius-desktop` `05c2705` (0.20.13),
  `mercurius-i18n` `c187a7b`: ход, который ещё идёт, открывается по ссылке «шаг N», и панель пополняется сама; отметки «изменено» у
  сообщений нет.

- **2026-12-23** — `mercurius-i18n` `66019de`: ответ на смену текстового списка говорит, что роль модели берёт модель,
  поставленную первой; причина такой смены — в истории ролей.

- **2026-12-23** — `mercurius-llm` `f0fdda3`, `mercurius-claude-code` `33394f5`: модели Claude Opus 5.6 и Sonnet 5.6 в списке сервиса;
  версии новее таблицы приложение берёт из открытого каталога, поэтому список не отстаёт от выхода моделей.

- **2026-12-23** — `mercurius-memory` `f7107e6`: знаки вокруг ключевого слова факта снимаются по символам, а не по байтам: последняя
  буква слова («стол», «узел») больше не теряется.
- **2026-12-23** — `mercurius-ui` `9cd33f6`, `mercurius-web` `6670577`, `mercurius-desktop` `8af5328` (v0.20.12): ссылка
  на ход своего агента в сообщении другого мессенджера открывает шаги в панели приложения; дополнительное окно
  принадлежит проекту своей записи и показывает его название без выбора.

- **2026-12-23** — `mercurius-ui` `354d8fa`, `mercurius-web` `5d4b0b6`, `mercurius-desktop` `1a3be35` (v0.20.11):
  отметка на значке приложения — о непрочитанном выбранного проекта, а не всего агента.

- **2026-12-23** — `mercurius-ui` `f250435`, `mercurius-web` `1482b5c`, `mercurius-desktop` `bb32b8f` (v0.20.10):
  подсказка следующего сообщения возвращается, когда текст в вводе стёрт, и Tab снова её ставит.

- **2026-12-22** — `mercurius-ui` `dc572ea`, `mercurius-web` `72e8121`, `mercurius-desktop` `3e10788` (v0.20.9):
  ответ, прочитанный на экране, пока он писался, больше не возвращается непрочитанным.

- **2026-12-22** — `mercurius-ui` `97c51ae`, `mercurius-web` `f7f2676`, `mercurius-desktop` `4fc7a2a` (v0.20.8):
  чат за другой вкладкой консоли остаётся непрочитанным, пока её не откроют.

- **2026-12-22** — `mercurius-i18n` `9fc3254`, `mercurius-ui` `1f055bf`, `mercurius-web` `c7535a4`, `mercurius-desktop` `099dc0b` (v0.20.7):
  выбор модели подсказки следующего сообщения; карточки решаются в личных чатах приложения; прочитано то, что на виду;
  зелёная метка в трее, пока агент работает на компьютере.

- **2026-12-22** — `mercurius-ui` `79d5a32`, `mercurius-web` `3285bb1`, `mercurius-desktop` `10af98a` (v0.20.6):
  чат доходит до конца, пока его сообщения измеряются.

- **2026-12-22** — `mercurius-ui` `e75c085`, `mercurius-web` `edcf55f`, `mercurius-desktop` `7b59600` (v0.20.5):
  соседняя панель консоли занимает место закрытой целиком, вместе с содержимым.

- **2026-12-22** — `mercurius-ui` `5b8f525`, `mercurius-web` `f31d22a`, `mercurius-desktop` `28438bf` (v0.20.3):
  от конца чата уводит только сам человек.

- **2026-12-22** — `mercurius-i18n` `5ed3e1c`: оглавление справки говорит, для чего `settings.json`.

- **2026-12-22** — `mercurius-i18n` `05e75aa`: владелец проекта назван полностью в справке о служебных файлах.

- **2026-12-22** — `mercurius-ui` `f712c7d`, `mercurius-web` `dbd94e1`, `mercurius-desktop` `f0de632` (v0.20.2):
  чат у конца остаётся у конца, пока измеряются длинные сообщения; своё сообщение видно, где бы в чате человек ни был.

- **2026-12-22** — `mercurius-i18n` `8ddc77e`: слова сжатия беседы; `mercurius-ui` `c14e603`, `mercurius-web`
  `70d3d2c`, `mercurius-desktop` `5e5dce7` (v0.20.1): подсказка следующего сообщения приходит и тогда, когда человек
  вернулся к окну после ответа.

- **2026-12-22** — `mercurius-web` `8a1cdde`: предложение новой версии показывается над чатом, а не поверх поля сообщения.

- **2026-12-22** — `mercurius-i18n` `1711aa2`: раздел справки о себе `files` — формат служебных файлов с примерами.

- **2026-12-22** — `mercurius-claude-code` `6ab9e79`: процесс CLI впрок для следующего шага цикла инструментов, проверка
  входа и лимитов рядом с вызовом, без задержки мелких записей, CLI договаривает о лимитах после целого ответа.
- **2026-12-22** — `mercurius-claude-code` `ddf2d01`: время шагов каждого вызова в журнале сервиса.

- **2026-12-22** — `mercurius-connect` `b527bac` (v0.8.0): чтение файла настроек машины (`settings.read`). `mercurius-i18n`
  `b815de1`, `mercurius-ui` `011e795`, `mercurius-web` `86204aa`, `mercurius-desktop`
  `159bd8f` (v0.20.0): слова хода с переливом, файл настроек по уровням, подсказка следующего сообщения.

- 2026-12-22 — уведомления по видам в вебе и в клиенте для рабочего стола, отметки непрочитанного: `mercurius-ui` `0f3478f` →
  `3646abe`, `mercurius-web` `4271203` → `8a67f0b`, клиент для рабочего стола `v0.19.0`.

- 2026-12-22 — JSON в чате и консоли блоком с отступами, режим группы мессенджера из меню её чата: `mercurius-ui`
  `f97303c` → `0f3478f`, `mercurius-web` `968d18c` → `4271203`, `mercurius-i18n` `48dccf3` → `f7fc8e2`, клиент для
  рабочего стола `v0.18.0`.

- 2026-12-22 — окно ленты: чат показывает 400 сообщений, подгружает страницы в обе стороны и переходит к сообщению вне окна: `mercurius-ui`
  `7d993a5` → `f97303c`, `mercurius-web` `2b1ef39` → `968d18c`.

- 2026-12-22 — место карточки подтверждения словами (строка ожидания, результат карточки без ответа, справка о
  разрешениях): `mercurius-i18n` `aa6cedb` → `48dccf3`.

- 2026-12-22 — скиллы с файлами любой вложенности, просмотр справа и переключатель у каждого скилла: `mercurius-i18n`
  `a8dbfdd` → `aa6cedb`, `mercurius-ui` `41d94ee` → `7d993a5`, `mercurius-web` `5ee9ef8` → `2b1ef39`, `mercurius-skill-creator` →
  `811a1b3`, клиент для рабочего стола `v0.17.5`.
- 2026-12-22 — снимок экрана Windows через память системы: клиент машины `v0.7.2` (`42b6d65`; закреплён в
  `clients/connect.json`), клиент для рабочего стола `v0.17.3`, затем `v0.17.4` (пометка отвязанной папки).
- 2026-12-22 — живой экран и звук машин: клиент машины `v0.7.1` (`6e204bf`; закреплён в `clients/connect.json`), клиент для
  рабочего стола `v0.17.2`; `mercurius-ui` `07b698d` → `41d94ee`, `mercurius-web` `d3f8bb2` → `5ee9ef8`, `mercurius-i18n`
  `44f757b` → `a8dbfdd`.
- 2026-12-22 — после проверки вживую: `mercurius-ui` `cebe2bc` → `07b698d` (вид «Чат» не показывает панели консоли
  вкладками), `mercurius-web` `e1d63b7` → `d3f8bb2`, клиент для рабочего стола `v0.16.2`; `mercurius-i18n` `2a2396a` →
  `44f757b` (как называются записи MCP машины в проекте).
- 2026-12-22 — выпуски: клиент машины `v0.6.0` (`20db140`; закреплён в `clients/connect.json`), клиент для рабочего
  стола `v0.16.0` и `v0.16.1`; `mercurius-ui` `ca9b66b` → `cebe2bc` (меню «Панели», контекст внизу, панели не теряются
  между устройствами, скиллы по местам, слот `device`, пересчёт раскладки), `mercurius-web` `e5f6157` → `e1d63b7`,
  `mercurius-i18n` `e086357` → `2a2396a` (переключатели скиллов и MCP машины, тексты MCP машины).
- 2026-12-21 — выпуски: клиент машины `v0.5.0` (`482232d`; закреплён в `clients/connect.json` и в `connect.json` клиента для рабочего стола), клиент для рабочего стола `v0.15.0` (`7e31eec` → `19e29fa`: машины контекста, скиллы машины).
- 2026-12-21 — исправления по ревью безопасности скиллов машины: `mercurius-connect` `e3b73e0` → `482232d` (`file.read` с `plain`, уведомление после паузы, проверка каждого созданного каталога), `mercurius-i18n` `fdbdab1` → `38d0775` (описание и файлы на карточке записи скилла).
- 2026-12-21 — машины контекста в приложении ([спецификация](../brief/client-app.md#задания-и-службы-в-приложении)): `mercurius-ui` `456530d` → `ca9b66b` (панель `machines:<контекст>`, разделы проекта и участника), `mercurius-web` `b4adddb` → `e5f6157`, клиент для рабочего стола `b3d1024` → `7e31eec` (выпуск ждёт тега владельца агента); `mercurius-i18n` `c375284` → `fdbdab1` (состояния скиллов машины).
- 2026-12-21 — скиллы машины ([спецификация](../brief/skills-mcp.md#скиллы-машины)): `mercurius-connect` `1fd3348` → `e3b73e0` (возможность `skills`, `skills.list`, `skills.changed`, `file.write` с `dirs`; выпуск ждёт тега владельца агента); `mercurius-i18n` `8af45b2` → `c375284` (места машины, заметка запуска, карточки согласия, запись на машину, советы по скиллу); `mercurius-skill-creator` `6a4266e` → `3e79868` (места машины, три уровня раскрытия).
- 2026-12-21 — панели контекста по событиям сервера вместо таймеров: `mercurius-ui` `456530d`, `mercurius-web` `b4adddb`, клиент для рабочего стола `b3d1024`.
- 2026-12-21 — панели контекста в приложении: `mercurius-ui` `be65814` (службы, скиллы, MCP, субагенты в консоли; службы и субагенты на странице проекта и в разделах участника), `mercurius-web` `6bdd11b`, `mercurius-i18n` `548876e`. Вкладки браузера: `mercurius-ui` `fec67c6`, `mercurius-web` `3ddb13e`, `mercurius-i18n` `8b6b830`. Клиент для рабочего стола `053e14b` (v0.14.0).
- 2026-12-21 — задания в приложении: `mercurius-ui` `e6498a1` (панель заданий в консоли «без проекта», список на
  странице проекта, `jobs.changed`), `mercurius-web` `30cfe66`, `mercurius-i18n` `4433b9b` (контексты заданий); `mercurius-ui` `d5057d6`, `mercurius-web` `65603c7` — панель заданий не закрывается при обновлении списка чатов.

- 2026-12-21 — вкладки браузера с хозяином: `mercurius-browser` `b43719b` (вкладки в профиле, `/tabs`, `/tabs/act`,
  срок без обращений, отметка `handoff`), `mercurius-i18n` `61bad70` (тексты вкладок, настройки, `self.browser`).

- 2026-12-21 — вопрос задания: `mercurius-i18n` `7dc3dbd` (тексты `job_question`, отметки вопроса, `self.jobs`).

- 2026-12-21 — тихие и дешёвые задания: `mercurius-i18n` `bf8308a` (тексты проверки перед запуском, задания по
  сообщению, `self.jobs`).

- 2026-12-21 — референсы сервиса браузера: `mercurius-browser` `9be301e` (сабмодули browser-harness и browser-use в
  `references/`, индекс версий; в образ и в проверку кода не входят).

- 2026-12-17 — живой разговор: `mercurius-ui` `71f4aca`, `380fd9f` (режим в поле ввода чата и консоли, озвучка
  ответов), `mercurius-desktop` `f5b32e0`, `mercurius-web` `4bf8245`, `mercurius-i18n` `4fe66b7`, `ead8ed6`, `05f3bd6`
  (подписи голосов, `self.channels`).

- 2026-12-17 — фото и видео с камеры: `mercurius-ui` `94db839` (съёмка в поле ввода), `mercurius-desktop` `b3c925e`
  (камера своей странице, право macOS), `mercurius-web` `28dc69b`, `mercurius-messenger` `71b065f` (длительность у
  видео).

- 2026-12-17 — выбор модели диктовки и локальная диктовка: `mercurius-ui` `d2769ab`, `cc8746b` (список
  `speech.models`, выбор на устройстве, `LocalDictation`); `mercurius-tinyasr` `761fb41` (спутник на tinyasr: строки
  JSON, модель `en-ru-uk` с проверкой сумм, CI и выпуск по метке); `mercurius-desktop` `badf8b3` (запуск спутника,
  мост, `build/tinyasr.mjs`, пин `tinyasr.json` — выпуск спутника ждёт метки); `mercurius-web` `342cf1c`.

- 2026-12-17 — ревью сервисов речи и голосов: `mercurius-parakeet` `9d7cfa4`, `mercurius-voiceprint` `2c54c53` —
  пределы потока по времени, декодирование в 16 кГц по пакетам, очередь до чтения формы, проверка моделей при старте;
  в `voiceprint` срок файла проверяется между минутными кусками разметки.

- 2026-12-17 — голоса: `mercurius-voiceprint` `4926f6d` (сервис на Rust: Nemotron-3 Diarization и отпечатки CAM++,
  запись, поток, образец); `mercurius-i18n` `78f7ce3` (тексты `tool.media.speakers`, `self.modules.voiceprint`).

- 2026-12-17 — речь на своей машине: новые модули `mercurius-parakeet` `5c9e55c` (сервис на Rust: модель
  `nemotron-labs-unified-asr-0.6b`, запись и поток протоколом `nemotron`), `mercurius-voiceprint` `163c6a0` и
  клиент `mercurius-tinyasr` `eae8e57` (пока README, лицензия и референсы); `mercurius-i18n` `543da94` (тексты
  `self.modules.parakeet`, `model.registry.parakeet_about`).

- 2026-12-17 — звук с машины: `mercurius-connect` `3234865`, выпуск `v0.4.0` (`audio.record`, флаг `--audio`; хеши — в
  `clients/connect.json` и `connect.json` клиента для рабочего стола); `mercurius-i18n` `09196d8` (тексты
  `machine_audio`, `self.machines`); `mercurius-desktop` `cdf2422` (переключатель «Микрофон»), `d48ac04` (пин
  `v0.4.0`); перед ними `8369a1b` и выпуск `v0.10.1` — права на микрофон для macOS и тема без режима цвета Nuxt UI,
  `mercurius-ui` `d630a7b`, `mercurius-web` `06a72db`.

- 2026-12-17 — `mercurius-ui` `7f92261`, `mercurius-web` `412ff64`, `mercurius-desktop` `3c138fa` (выпуск `v0.10.0`), `mercurius-i18n` `d0d7959`, `mercurius-messenger`, `mercurius-messenger-telegram`: видео любого размера потоком, загрузка от участника до 2 ГБ с долей отправленного и остановкой; `FileDownloads` — файл мессенджера сразу на диск.

- 2026-12-17 — `mercurius-ui` `779f5b3`, `mercurius-web` `f40c5ec`, `mercurius-desktop` `3e14b04` (выпуск `v0.9.3`), `mercurius-i18n` `cfa359f`, `mercurius-messenger`, `mercurius-messenger-telegram`: в клиенте для рабочего стола играют звук и видео; видео до 200 МБ и файлы до 2 ГБ с диска агента; мессенджер `ws` отправляет файл с диска, Telegram запоминает `file_id` отправленного.

- 2026-12-16 — `mercurius-ui` `ec2a3b9`, `mercurius-web` `652daec`, `mercurius-desktop` `a33d419` (выпуск `v0.9.2`): исправления по итоговому ревью — ссылка на ход ждёт ответа агента, «работает» не застревает, слова сводки шагов; README на трёх языках. `mercurius-messenger-slack`: README.

- 2026-12-16 — `mercurius-ui` `37142b4`, `mercurius-web` `bbf751b`, `mercurius-desktop` `48c996c` (выпуск `v0.9.0`), `mercurius-i18n` `c27773b`: ход другого мессенджера открывается по ссылке; выпуск desktop не ждёт машину macOS и повторяет скачивание клиента машины.
- 2026-12-16 — `mercurius-antigravity`, `mercurius-claude-code`: исправлено замечание PHPStan новой версии, из-за которого падал CI.

- 2026-12-16 — `mercurius-ui` `864de83`, `mercurius-web` `c709006`, `mercurius-desktop` `23f5665` (выпуск `v0.8.5`): открытие панели на шаге больше не сдвигает экран под шапку приложения.

- 2026-12-16 — `mercurius-ui` `c860e12`, `mercurius-web` `0bf3456`, `mercurius-desktop` `39e27c4` (выпуск `v0.8.4`): панель просмотра закрывается кнопкой с подписью, Esc, повторным нажатием и щелчком мимо.

- 2026-12-16 — `mercurius-ui` `b2ac4ba`, `mercurius-web` `27f907b`, `mercurius-desktop` `6cb8355` (выпуск `v0.8.3`): чёрная тема приложения; палитра консоли «По теме» — одноимённая теме.

- 2026-12-16 — `mercurius-ui` `18010e8`, `mercurius-web` `43fe088`, `mercurius-desktop` `0a94ac6` (выпуск `v0.8.2`): состояние хода в местах мессенджеров; ход места останавливают в мессенджере.

- 2026-12-16 — `mercurius-ui` `f61d1ad`, `mercurius-web` `3be64eb`, `mercurius-desktop` `7732f2e` (выпуск `v0.8.1`; `v0.8.0` остановлен проверкой и не опубликован), `mercurius-i18n` `72380cd`: панель просмотра (шаги хода, diff, код, файлы), карточки шагов и видеопроигрыватель в виде «чат», настройка «Палитра консоли», вид запоминается сам.

- 2026-12-16 — `mercurius-ui` `709b171`, `mercurius-web` `3a4e9bc`, `mercurius-desktop` `7d40299` (выпуск `v0.7.2`): своя палитра консоли, кода и diff в светлой теме; в светлой теме наведённое и выбранное отличимо от фона; указатель-рука над всем нажимаемым.

- 2026-12-16 — `mercurius-connect`: выпуск `v0.3.0` на `22c3e03` (тег — по слову владельца агента): клиент машины сообщает файлы, изменённые командой в её папке; хеши — в `clients/connect.json` и `connect.json` клиента для рабочего стола. `mercurius-desktop` `4be4325`: выпуск `v0.7.1` с этим клиентом, запись `clients/desktop.json`.

- 2026-12-16 — `mercurius-ui` `c6a2262`, `mercurius-web` `da4b66d`, `mercurius-desktop` `bc36d5a` (выпуск `v0.7.0`), `mercurius-messenger`, `mercurius-i18n`, `mercurius-connect`: подробности шага — diff изменённых файлов (песочница, сервер по SSH, машина), начало вывода команд, шаги в истории чата, время и токены хода.

- 2026-12-16 — `mercurius-ui` `6f56109`, `mercurius-web` `faeb069`, `mercurius-desktop` `7de9175` (выпуск `v0.6.1`): в консоли нет строки «↳» у ответа, который стоит сразу под своим сообщением.

- 2026-12-16 — `mercurius-ui` `30cefd9`, `mercurius-web` `edd57bd`, `mercurius-desktop` `9aa9efa` (выпуск `v0.6.0`): облик консоли как в Claude Code, подсветка Shiki вместо highlight.js, diff по файлам, сворачивание шагов, карточки цифрами, вложения строками с миниатюрой и кнопкой «скачать», перенос картинки в другой чат.

### 2026-12-16 — масштаб консоли и перетаскивание текста: ui, web, desktop

- `mercurius-ui` → `412f11f`: свой размер у каждой консоли (Ctrl + «+/−/0», Ctrl + колёсико), хранится у панели
  раскладки; текст, брошенный на консоль или чат, вставляется в поле ввода.
- `mercurius-web` → `073ae5f`: веб-клиент берёт этот `mercurius-ui`.
- `mercurius-desktop` → `a432611`, выпуск `v0.5.1`: тот же `mercurius-ui`.

### 2026-12-16 — меню проектов и чатов, личный чат становится общим: i18n, ui, web, desktop

- `mercurius-i18n` → `fa32ce0`: в `self.projects` — превращение личного чата проекта в общий.
- `mercurius-ui` → `dc544b4`: `PickList`, меню проектов и чатов вида «консоль», действия над чатом (`chat-deeds`,
  `ChatAsk`), `chats.share`, `canManage`, `canShare`.
- `mercurius-web` → `e53bfd9`, `mercurius-desktop` → `47e428d` (выпуск `v0.5.0`): клиенты берут этот `mercurius-ui`.

### 2026-12-16 — контекст беседы и привязанные чаты в виде «консоль»: i18n, ui, web, desktop

- `mercurius-i18n` → `624855e`: в `self.projects` — выбор контекста беседы в клиентском приложении.
- `mercurius-ui` → `6e4cebb`: общее место видов «чат» и «консоль» (`app/place.ts`), меню контекста беседы
  (`ContextSelect`, `chat.contexts`, `chat.context`), кнопки привязанных чатов (личный чат, места мессенджеров) и
  значки привязки на вкладках консолей.
- `mercurius-web` → `dcd3d50`: веб-клиент берёт `mercurius-ui` `6e4cebb`.
- `mercurius-desktop` → `605d0e6`, выпуск `v0.4.2`: `mercurius-ui` `6e4cebb`.
- `mercurius-ui` → `e90a474`, `mercurius-web` → `6253f18`, `mercurius-desktop` → `617e744` (выпуск `v0.4.3`): в строке
  состояния консоли название проекта не пишется рядом со значком контекста.
- `mercurius-ui` → `d2eab41`, `mercurius-web` → `e4bae32`, `mercurius-desktop` → `d42687f` (выпуск `v0.4.4`): вид «консоль» сам
  читает список проектов.

### 2026-12-16 — команды /model и /effort, усилие чата: i18n, ui, web, desktop

- `mercurius-i18n` `10dce6d` → `36c5ecb`: тексты `/model`, усилия чата в `/effort`, инструмента `chat_model`, отказ
  без права `models`; заметка о смене модели больше не называет, кто выбрал; в подсказке `/role` — права `share`,
  `machines`, `models`.
- `mercurius-ui` `d017379` → `fe1331b`: в меню модели ниже моделей — усилие чата («Авто» и уровни); `chat.effort`,
  `efforts` и `effort` в `chat.models`, `effort` в `choice`.
- `mercurius-web` `8c41de4` → `e8d0789`: веб-клиент берёт `mercurius-ui` `fe1331b`.
- `mercurius-desktop` `22132ea` → `73c25dd`, выпуск `v0.4.0`: `mercurius-ui` `fe1331b` — меню модели и усилия чата в
  шапке чата и в строке состояния консоли.
- `mercurius-ui` `fe1331b` → `beaf184`: меню модели — всплывающее окно с поиском по частям имени, не выходит за край
  окна, модель в одну строку, уровни усилия в один ряд; «Авто» — значок вместо слова. `mercurius-web` `e8d0789` →
  `18ef2f3` и `mercurius-desktop` `73c25dd` → `7f73b4f` берут этот коммит.
- `mercurius-ui` `beaf184` → `2fe8f99`: копирование с запасным путём (`copyText`), кнопка «копировать» у блока кода.
  `mercurius-web` `18ef2f3` → `e6b02df`; `mercurius-desktop` `7f73b4f` → `041be22`, выпуск `v0.4.1`: своей странице
  разрешена запись текста в буфер обмена — копирование в приложении не работало.
- В основном репозитории: [Команды /model и /effort](../brief/models.md#команды-model-и-effort),
  [Усилие чата](../brief/models.md#усилие-чата).

### 2026-12-16 — модель чата: i18n, ui, web

- `mercurius-i18n` `9656b79` → `10dce6d`: тексты выбора модели чата — отказ, причины заметки о смене модели, абзац
  справки о себе `models`.
- `mercurius-ui` `20a7647` → `d017379`: `ModelMenu` — имя модели в шапке чата и в строке состояния консоли стало
  меню «Авто» и моделей; методы `chat.models`, `chat.model`, поле `choice` в `chat.info`.
- `mercurius-web` `d5f9540` → `8c41de4`: веб-клиент берёт `mercurius-ui` `d017379`.
- В основном репозитории: [Модель чата](../brief/models.md#модель-чата). Клиент для рабочего стола получит меню со
  следующим выпуском.

### 2026-12-16 — i18n: тариф ключа Gemini

- `mercurius-i18n` `136745b` → `9656b79`: тексты настройки `GEMINI_BILLING`, строки `/gemini` о тарифе ключа и
  подкоманды `/gemini billing`, абзац справки о себе `models`.
- В основном репозитории: [Тариф ключа Gemini](../brief/models.md#тариф-ключа-gemini).

### 2026-12-16 — llm: параллельные вызовы инструментов Gemini, i18n: заметка запасной модели

- `mercurius-llm` `7b02474` → `0a9c872`: Gemini шлёт все вызовы параллельной пачки с индексом 0 и разными id — сборка
  потока склеивала их в один вызов с аргументами обоих; теперь новый id с именем открывает новый вызов (как у hermes).
  Аргументы вызова из истории, которые не JSON-объект, уходят провайдеру как `{}`: иначе строгие провайдеры отвечали
  400, и запуск останавливался на собственной истории. Найдено живой проверкой.
- `mercurius-i18n` `e22791f` → `136745b`: заметка запуска, на который ответила запасная модель
  ([Смена модели беседы](../brief/agent-loop.md#смена-модели-беседы)).

### 2026-12-16 — llm: схема инструмента со свойством `type` для Gemini

- `mercurius-llm` `12c486a` → `7b02474`: очистка схем инструментов для Gemini не трогает имена свойств. Раньше
  свойство с именем `type` теряло схему, и Google отвечал 400 на любой запрос агента с инструментами — модели `gemini:`
  в беседе не работали, отвечала запасная. Найдено первой живой проверкой ключом
  ([Провайдеры Gemini и Vertex](../brief/models.md#провайдеры-gemini-и-vertex)).

### 2026-12-16 — i18n: живая проверка одной модели

- `mercurius-i18n` `7afb81a` → `e22791f`: тексты проверки названных моделей (`model_list check` с `models`), подсказки
  после `model_list add` и ответа `set_model_role` ([Проверка цепочки моделей](../brief/models.md#проверка-цепочки-моделей)).

### 2026-12-16 — подключение установленного MCP и команда /gemini

- `mercurius-i18n` `1c475ca` → `7afb81a`: тексты подсказки о слое секрета, кнопки карточки «Взять мой секрет»,
  подключения установленного MCP, команды `/gemini` и разделов справки о себе (`mcp`, `models`, `secrets`).
- `mercurius-mcp-gemini-api` `116201e` → `4a349c7`: манифест называет секрет записи (`connect.env`), бриф и три
  README говорят, что запись не пишут руками.
- `mercurius-ui` `3e7d86a` → `20a7647`: текст команды `/gemini` с ключом не остаётся в черновиках и истории ввода
  на устройстве. В клиент для рабочего стола правка попадёт со следующим выпуском.
- `mercurius-web` `6a07dd2` → `d5f9540`: веб-приложение берёт `mercurius-ui` `20a7647`.
- В ядре: [Подключение установленного MCP](../brief/skills-mcp.md#подключение-установленного-mcp),
  [Недостающий секрет и кнопка карточки](../brief/skills-mcp.md#недостающий-секрет-и-кнопка-карточки),
  [Команда /gemini](../brief/models.md#команда-gemini).

### 2026-12-15 — сервис nemotron, диктовка потоком в поле ввода

- Новый сабмодуль `services/nemotron` — `mercurius-nemotron` `51d1fd4`: распознавание речи по ходу речи на своей
  машине ([сервис nemotron без настройки](../brief/internet.md#сервис-nemotron-без-настройки)).
- `mercurius-ui` `30f9954` → `a3e3c5d`: поток пишет текст в поле ввода, пока человек говорит; без потока уходит одна
  запись целиком, куски по паузам убраны; значок переключателя показывает режим
  ([потоковая диктовка](../brief/client-app.md#потоковая-диктовка)). `mercurius-web` → `98f5a19`: закрепление `ui`.
- `mercurius-i18n` → `4571ca9`: строки о сервисе nemotron и признаках моделей речи; пример с двойными скобками в
  `self.mcp` записан одинаково на трёх языках (сверка подстановок падала с правки о двойных скобках).
- Проверка вживую нашла занятое имя: `nemotron` был псевдонимом провайдера `nvidia`, и реестр провайдеров отказывал
  сервису в его имени. `mercurius-llm` `0a148a0` → `12c486a`: псевдоним убран (остались `nvidia-nim`, `nim`,
  `build-nvidia`); `mercurius-i18n` → `1c475ca`: справка о моделях NVIDIA это говорит, а строка пустой категории речи прямо называет, кто распознаёт записи.
- `mercurius-ui` → `3e7d86a`, `mercurius-web` → `6a07dd2`: переключатель голосового ввода ждёт появления речи у агента
  (раз в минуту спрашивает заново), запись без звука не показывает чужую ошибку.

### 2026-12-15 — выпуск mercurius-desktop v0.3.0

- `mercurius-desktop` `5a9993d` → `22132ea`, выпуск `v0.3.0`: `mercurius-ui` `3e7d86a` — диктовка потоком в поле
  ввода или одной записью, куски по паузам удалены, переключатель ждёт появления речи у агента. Хеши — в
  `clients/desktop.json`.

### 2026-12-15 — выпуск mercurius-desktop v0.2.2

- `mercurius-desktop` `2cfa7a6` → `5a9993d`, выпуск `v0.2.2`: `mercurius-ui` `30f9954` — диктовка режется в середине
  паузы, слово не делится между кусками. Хеши — в `clients/desktop.json`.

### 2026-12-15 — ui, web: диктовка режется в середине паузы

- `mercurius-ui` `d4ac7d8` → `30f9954`: диктовка по паузам (`331f1ab`) и потоком (`f016a04`); затем исправление —
  куски режутся в PCM микрофона в середине паузы и уходят WAV: прежний разрез остановкой MediaRecorder запаздывал и
  делил слово между кусками — [диктовка](../brief/client-app.md#диктовка-удержанием-пробела).
- `mercurius-web` `d1a6853` → `5365027`: `mercurius-ui` `30f9954` — диктовка кусками и потоком в веб-приложении.

### 2026-12-15 — выпуски mercurius-desktop v0.2.0 и v0.2.1

- `mercurius-desktop` `d1ebb1a` → `49994b1`, выпуск `v0.2.0`: приложение само скачивает и ставит новый выпуск с
  согласия пользователя (`electron-updater`, файлы `latest*.yml` и `.blockmap` в выпуске).
- `mercurius-desktop` `49994b1` → `2cfa7a6`, выпуск `v0.2.1`: `mercurius-ui` `f016a04` — диктовка по паузам и потоком.
  Сборка macOS в первый раз не дождалась раннера GitHub; тег отправлен заново, выпуск собран целиком. Хеши — в
  `clients/desktop.json`.

### 2026-12-15 — ссылки на референсы без ссылок из кода

- `mercurius-messenger-slack` `da512e3` → `4fa22b1`: ссылки `ref:` на `python-slack-sdk` (адрес Socket Mode и
  переподключение, подпись запроса, загрузка файла в три шага) и на `bolt-python-support-agent` (статус сессии).
- `mercurius-mcp-gemini-api` `36c52ef` → `116201e`: ссылка `ref:` на состояния `agent status` клиента `gemini-api-cli`.
- Поведение не менялось: ревизия референсов, которые были в базе знаний, но без ссылок из кода.

### 2026-12-15 — i18n: модель потоковой диктовки

- `mercurius-i18n` `76d4cdc` → `9d3de60`: `settings.about.media_speech_stream_model`.

### 2026-12-15 — i18n: двойные скобки в записи MCP

- `mercurius-i18n` `be6a52a` → `76d4cdc`: в `self.mcp` — слово в двойных скобках `{{слово}}` не секрет.

### 2026-12-15 — i18n: вопрос с вариантами

- `mercurius-i18n` `ce5c9dd` → `be6a52a`: тексты вопроса с вариантами (`agent.question.*`), определение инструмента
  `ask_choice`, строка справки `self.tools`, описание `AGENT_QUESTION_TIMEOUT` —
  [вопрос с вариантами](../brief/agent-loop.md#вопрос-с-вариантами).

### 2026-12-15 — i18n: что видит DNS сервера при VLESS

- `mercurius-i18n` `a91f181` → `ce5c9dd`: строки `self.proxy.web_direct` и `self.proxy.web_tunnel` — как ходят
  веб-инструменты; `self.proxy.vless_dns` больше не относит их к прямым; описание настройки `WEB_TOOLS_ROUTE` и строка
  `doctor` — [DNS при VLESS](../brief/agent-loop.md#dns-при-vless).
- `mercurius-i18n` `95bb8e7` → `a91f181`: строка `self.proxy.vless_dns` раздела `proxy` справки о себе — при VLESS имена
  провайдеров, подписок, поиска и картинок по ссылке резолвит сервер VLESS, и что идёт напрямую —
  [DNS при VLESS](../brief/agent-loop.md#dns-при-vless).

### 2026-12-15 — ui, desktop, web: список чатов, меню, цитата, голосовой ввод

- `mercurius-ui` `cf649fd` → `d4ac7d8`: файлы перетаскиванием на чат и консоль; выбор нескольких чатов (Ctrl, Shift) и
  удаление одним вызовом; переименование чата и консоли на месте; проекты списка свёрнуты, раскрытое хранится на
  сервере (`sidebar.get/put`); меню правой кнопки по месту; ответ с цитатой выделенного; набор в активную консоль без
  щелчка по полю; диктовка удержанием пробела (`speech.text`) —
  [вид «чат»](../brief/client-app.md#вид-чат), [голос](../brief/client-app.md#голос-в-клиентском-приложении).
- `mercurius-desktop` `b22fced` → `d1ebb1a`: мост команд правки для меню (`edit`, `replaceMisspelling`,
  `copyImage`, `onSpelling`; только сразу после своего события `context-menu`), новая версия `ui`, сессия и
  открытие ссылок — в шапку. Установщик не выпускался.
- `mercurius-web` `638f318` → `d1a6853`: новая версия `ui`, сессия и открытие ссылок — в шапку; в полях страницы
  остаётся меню браузера.

### 2026-12-15 — messenger: цитата ответа из клиентского приложения

- `mercurius-messenger` `14509bf` → `b059cf5`: кадр сообщения канала `ws` принимает `quote` — кусок сообщения, на которое
  отвечают, выделенный участником (как цитата Telegram): только вместе с `reply_to`, без пробелов по краям, до 1024
  знаков; доходит до приложения как `IncomingMessage::$quote` и показывается чату в опубликованном сообщении —
  [вид «чат»](../brief/client-app.md#вид-чат).

### 2026-12-13 — i18n: карточка разрешений задания, папка черновика скилла, чья машина

- `mercurius-i18n` `7f88c79` → `95bb8e7`: тексты карточки недостающих разрешений задания (заменена, не поместилось, закрыта с заданием, непрочитанное — [Разрешения задания](../brief/scheduler.md#разрешения-задания)), `skill_save` с `description` при папке черновика, участник в карточке машины и остальные машины в `machines`, предупреждение `doctor` о файлах пользователя хоста в песочнице.

### 2026-12-13 — llm и i18n: вызовы NVIDIA бесплатны

- `mercurius-llm` `38cb156` → `0a148a0`: способ оплаты `free`, у `nvidia` — нулевые цены в каталоге вместо цен
  OpenRouter; ответ NVIDIA сохраняет имя вызванной модели, а не внутреннее имя развёртывания
  ([Провайдер NVIDIA](../brief/models.md#провайдер-nvidia)).
- `mercurius-i18n` `8a2722f` → `7f88c79`: слова способа оплаты `free`, тексты NVIDIA о нулевой цене.

### 2026-12-12 — llm и i18n: провайдер NVIDIA

- `mercurius-llm` `1aba113` → `38cb156`: пресет `nvidia` доведён до рабочего — усилие по семейству модели, потолок
  ответа 16 000 при рассуждении, заголовок `X-BILLING-INVOKE-ORIGIN`, три формы тела ошибки, ожидание 90 секунд при
  429, отсев и сопоставление каталога; клиенты `Nvidia\ImagesClient` и `Nvidia\RetrievalClient`; имена `build-nvidia`
  и `nemotron` — [Провайдер NVIDIA](../brief/models.md#провайдер-nvidia).
- `mercurius-i18n` `10592c1` → `8a2722f`: абзац `self.models.nvidia` раздела `models` справки о себе, описание
  настройки `NVIDIA_API_KEY` и подсказка `Doctor` о ключе не вида `nvapi-…`.

### 2026-12-11 — messenger-telegram: файл, который не скачался, — в журнале

- `mercurius-messenger-telegram` `607c6c5` → `c404ab2`: `download()` пишет предупреждение
  `Telegram file was not downloaded` с причиной (`getFile`, `no_path`, `too_big`, `fetch`) без токена и пути
  локального сервера — [секрет webhook](../brief/channels.md#секрет-webhook-привязан-к-боту).

### 2026-12-11 — справка о себе: клиент для рабочего стола

- `mercurius-i18n` `8341c4a` → `10592c1`: `self.channels` — установщики, вход, несколько агентов, обновления;
  `self.machines` — панель «Этот компьютер»; `self.topic.channels` называет клиентское приложение.

### 2026-12-11 — первые выпуски: mercurius-connect v0.2.0 и mercurius-desktop v0.1.0

- `mercurius-connect`: выпуск `v0.2.0` на `c54e408` (тег поставил исполнитель страницей выпуска GitHub по поручению
  владельца агента; файлы дописывает workflow, если выпуск уже есть); хеши — в `clients/connect.json` и `connect.json`
  клиента для рабочего стола. После тега: `57f9878` — `TestStreamWindow` под `-race` мерил окно от прочитанного после
  `Read`, а кредит выдаётся внутри `Read`; теперь — от выданного кредита.
- `mercurius-desktop`: выпуск `v0.1.0` на `b22fced` — установщики Windows, Linux, macOS × x64, arm64 (и общий
  установщик Windows для обеих архитектур, его собирает NSIS сам), `SHA256SUMS`, аттестация; запись
  `clients/desktop.json`.

### 2026-12-11 — сборка и выпуск клиента для рабочего стола

- `mercurius-desktop` `5ccae96` → `786dc48`: установщики (`electron-builder`), выпуск по тегу, предложение новой
  версии, клиент машины из закреплённого выпуска (`connect.json`), повтор замены файла на Windows.
- `mercurius-web` `c382ad3` → `638f318`: версия сборки в настройках и `/version.json`, кэш npm в образе.
- `mercurius-i18n` `1605a38` → `8341c4a`: `self.version.web`.

### 2026-12-11 — рабочий каталог машины и код машины из клиента

- `mercurius-device` `2e12ede` → `356bcfe`: `Hello` читает необязательные `dir` (рабочий каталог машины) и `projects`
  (до 100 номеров проектов → путь); путь — до 1024 байт без управляющих символов, иначе `ProtocolError` (`dir`,
  `projects`). `Handshake::MAX_MESSAGE` — 256 КиБ: в сообщение до `ready` помещаются 100 длинных путей Windows.
- `mercurius-i18n` `e03d6b0` → `ce091bc`: строка о машинах в начале запуска (`machine.context.*`), каталоги в
  инструменте `machines` (`machine.folders.*`), отказы относительного пути (`tool.machine_run.relative_*`); тексты `cwd`,
  `path` и `machines` называют каталог по умолчанию; `self.machines` — о каталогах и коде машины из клиента для рабочего
  стола.
- `mercurius-connect` `8243313` → `4b48fea`: рабочий каталог (`--dir`, каталог запуска, автозапуск его помнит), каталоги
  проектов в локальной политике (`projects`), оба — в `hello`; режим `--events` (строки JSON для программы, текст для
  человека — в stderr), команды во ввод `quit`, `pause`, `resume`, `reload`, `screen-off`; своя папка `--home`;
  закрытие сессии кодом 1000. Выпущен как `v0.2.0` (запись выше).
- `mercurius-ui` `2937d52` → `cf649fd`: метод `machines.code` и `Session.machineCode`.
- `mercurius-desktop` `e8c98c0` → `1415fec`: доступ агента к этому компьютеру — встроенный `mercurius-connect`,
  подключение одной кнопкой, политика в окне с диалогом главного процесса, журнал, пауза, «отключить сейчас», полоса
  поверх экрана; `build/connect.mjs` сверяет бинарник с `clients/connect.json`.

### 2026-12-11 — клиент для рабочего стола: окно и система

- `mercurius-ui` `9070829` → `2937d52`: слоты `agent` и `settings` оболочки, меню агентов (`AgentMenu`), повторное
  открытие чата, названного носителем.
- `mercurius-desktop` `14e279b` → `e8c98c0`: несколько агентов, вход через бота, трей, уведомления, автозапуск, общая
  клавиша, окно на прежнем месте, сохранение файлов агента, зашифрованное хранилище без сети; исправления ревью
  безопасности.

### 2026-12-11 — голос в клиентском приложении

- `mercurius-messenger` `ce71a08` → `14509bf`: звук в кадре сообщения с `voice: true` — голосовое вложение клиента с
  `duration` (1–600 с), иначе отказ; файлы опубликованного сообщения участника несут `kind`, `duration` и у голосового
  `transcript: null`; `transcribed()` — событие чата `transcript` (message, file, text до 4000 знаков); файл агента
  несёт `kind`, документ-звук по имени — `audio`.
- `mercurius-i18n` `e5fb18d` → `e03d6b0`: `self.channels` говорит о голосовых в клиентском приложении и ответе голосом.
- `mercurius-ui` `9626b84` → `9070829`: запись голоса (`src/app/recorder.ts`), кнопка микрофона в поле ввода, голос и звук
  в ленте и консоли (`VoiceMessage`), поля файла `kind`, `duration`, `transcript` и событие `transcript`.
- `mercurius-web` `a17200a` → `c382ad3`: звук по билету наравне с картинками.
- `mercurius-desktop` `74e792e` → `14e279b`: микрофон только окну приложения и его странице, звук через главный процесс.

### 2026-12-11 — веб-приложение: вход через Telegram, работа без сети, Mini App

- `mercurius-ui` `248df72` → `9626b84`: экран входа через Telegram (`TelegramSignIn`, `QrCode` на `uqr` 0.1.3, MIT;
  `src/app/login.ts`), хранилище работы без сети (`src/app/offline.ts`), шаг назад и несохранённый ввод
  (`src/app/guards.ts`), чат из ссылки в `ChatScreen`; по ревью — очередь пишется сразу, старая отправка сама не
  уходит, чат из ссылки — один раз.
- `mercurius-web` `5789c89` → `a17200a`: вход через бота и OpenID Connect, хранилище `offline` в IndexedDB, мост
  Mini App без скрипта Telegram (`src/telegram.ts`), PWA — ярлыки, оболочка версии в кэше (`build/sw.ts`), предложение
  перезагрузки (`src/update.ts`); по ревью — Mini App только внутри Telegram, аккаунт Telegram устройства, обновление
  во всех вкладках; после проверки вживую — Mini App остаётся Mini App после перезагрузки по обновлению (запуск
  вкладки в `sessionStorage`).
- `mercurius-desktop` `6133ca2` → `74e792e`: только новая основа; вход через бота и хранилище — с окном и API системы.
- `mercurius-i18n` `5a72b4a` → `e5fb18d`: `self.channels` (вход в браузере, работа без сети, `startapp`; ключ WebSocket
  API клиент больше не впускает), строки `doctor` «web login».

### 2026-12-11 — управление в клиентском приложении

- После проверки вживую: `mercurius-ui` → `248df72`, `mercurius-web` → `5789c89`, `mercurius-desktop` → `6133ca2` —
  ответ агента над разделом управления, а не под длинным списком.
- По ревью безопасности: `mercurius-ui` `667414a` → `5891a8e`, `mercurius-web` → `2e7ce8d`, `mercurius-desktop` →
  `43ff07d` — набранное значение не добавляет строк команды и не портится (`$&`), команда с секретом не хранится в
  черновиках и истории ввода, опасное действие с вводом спрашивает; панель консоли сама открывает свой чат.
- `mercurius-ui` `c97867a` → `667414a`: экран управления (`src/manage/`) — настройки, скиллы и MCP проекта, разделы
  агента по `app.hello.manage`; действие — команда сервера в личный чат, ответ агента под разделом.
- `mercurius-web` `847ecbf` → `d3da4b0`, `mercurius-desktop` `48cb8b8` → `8c6e9ec`: третий режим шапки — управление.
- `mercurius-i18n` → `84afb8b`: тексты разделов управления (`manage.*`).

### 2026-12-11 — вид «консоль» клиентского приложения

- По ревью: `mercurius-ui` `3dc6442` → `c97867a`, `mercurius-web` → `847ecbf`, `mercurius-desktop` → `48cb8b8` — раскладка
  пишется только изменённой и не затирается после неудачного чтения, изменения с другого устройства подхватываются,
  клавиши по коду клавиши и без AltGr, `chat.info` не перечитывается на каждое событие.
- `mercurius-ui` `973bc79` → `3dc6442`: вид «консоль» (`src/console/`) — плитка `dockview-vue` 8.11.1 (MIT), раскладка на
  сервере в тысячных, сеанс-консоль со строкой состояния и историей ввода; общие части ленты — `src/app/feed.ts`.
- `mercurius-web` `657e1b3` → `9ceb333`, `mercurius-desktop` `ca364c0` → `d007a16`: в режиме «консоль» — `ConsoleScreen`.

### 2026-12-11 — вид «чат» клиентского приложения

- После проверки вживую в Mini App: `mercurius-ui` → `930992c` (список проектов методом `projects.list`) → `973bc79`
  (чат остаётся в конце, пока измеряются высоты сообщений); `mercurius-web` → `657e1b3`, `mercurius-desktop` →
  `ca364c0`; `mercurius-i18n` `82fac76` → `f9e6cad`: новость о новом устройстве клиентского приложения говорит
  «устройство», а не «машина» (`device.connected`, `device.waits`).
- `mercurius-ui` `ae4ef37` → `86803d3`: вид «чат» в `src/chat/` — `ChatScreen` (боковая панель: личный чат, поиск,
  новый чат, закреплённые, чаты без проекта и по проектам, архив, непрочитанное, идущий ход, меню чата; справа чат
  или страница проекта; на узком экране панель выезжает), шапка чата со сведениями `chat.info`, виртуальная лента
  (`@tanstack/vue-virtual`), ввод с командами по `/`, вложениями и черновиком на чат, общие чаты (участники,
  приглашение, вступление, выход, «только по упоминанию»); логика в `src/app/` (путь `./app`): сессия, картинки,
  черновики, боковая панель — перенесены из носителей; методы `chats.read`, `chats.pin`, `chats.members`,
  `chat.info`, `projects.get`, `projects.files` — только когда `app.hello` называет их в `features`; старые
  компоненты на кадрах мессенджера убраны; по ревью — отметки прочитанного не теряются, список читается по одному,
  кеш картинок не вытесняет показанные, черновик не стирается при смене чата.
- `mercurius-web` `982c424` → `5f1ab66`: страница после входа — `ChatScreen`; картинки и загрузки — только по билету
  на свой адрес (`originFetch`, `originPut`); черновики стираются при выходе.
- `mercurius-desktop` `c38dc40` → `26c27ed`: окно после входа — `ChatScreen`; загрузки — через главный процесс
  (`file:upload`: только путь билета на адрес агента, до 20 МБ); черновики стираются при выходе.

### 2026-12-11 — возможности носителя и подтверждение ссылки в общей основе

- `mercurius-ui` `6f0b33c` → `ae4ef37`: `carrier.ts` (путь `./carrier`) — список возможностей носителя,
  `CAPABILITIES` и `useCapabilities`, проверка адреса `externalUrl`; окно `LinkConfirm` с `useLinkConfirm` — хост
  крупно, адрес целиком, слова на трёх языках — вместо `window.confirm`.
- `mercurius-web` `06a7951` → `982c424`, `mercurius-desktop` `bad5c45` → `c38dc40`: возможности и окно подтверждения
  ссылки берутся из библиотеки, свои копии списка возможностей убраны.

### 2026-12-10 — общая основа клиентского приложения

- `mercurius-ui` `66b3765` → `6f0b33c`: протокол (`src/protocol`: рукопожатие на WebCrypto, JSON-RPC, повтор
  соединения, досылка с эпохой и номером первой части склеенного приращения, квитанции, `app.ping`, устройство, ждущее
  одобрения), состояние (`src/state`), настройки языка, темы и вида на устройстве (по умолчанию английский, тёмная,
  чат), шапка с переключателем видов, безопасный рендер Markdown (`markdown-it` без HTML, `highlight.js`), Storybook;
  по ревью безопасности — повтор соединения при неотвеченном вызове, кеш блоков с учётом ссылок-сносок.
- `mercurius-web` `b98385e` → `06a7951`: веб-приложение на общей основе; способы входа — `GET /web/login/ways`.
- `mercurius-desktop` `145757f` → `bad5c45`: клиент для рабочего стола на общей основе, главный процесс собирается
  Vite SSR вместе с протоколом из исходников библиотеки; вход ключом `mk_` убран.

### 2026-12-10 — вход в клиентское приложение через Telegram

- `mercurius-i18n` `a93a460` → `7f48078`: тексты входа через бота (`login.*`: карточка с числами, исходы, подсказка
  посетителю); `self.channels` говорит о входе по ссылке на бота и кнопке Telegram в веб-приложении.
- `mercurius-i18n` `7f48078` → `82fac76` (по ревью безопасности входа): карточка владельца агента просит написать число
  (`login.card_typed`); после отказа вход через бота приостановлен на 15 минут (`login.paused`, `login.paused_notice`).

### 2026-12-10 — протокол клиентского приложения

- `mercurius-device` `23d9613` → `2e12ede`: `Session::backlog()` — байты управления, ещё не записанные в транспорт;
  по ним приложение ограничивает в байтах очередь отправки устройства (`DeviceOutbox`, 4 МиБ).
- `mercurius-messenger` `d0acefd` → `1c2a7e6`: `stopStream()` с итоговым текстом длиннее `TEXT_MAX` не обрезает его, а
  закрывает поток накопленным текстом без номера сообщения и возвращает false — ответ уходит сообщениями, как у Slack.
  Нужно, потому что ход в чатах `ws` теперь показывается потоком.
- `mercurius-messenger` `1c2a7e6` → `ddbfbb5` (по ревью протокола): номера сообщений несут случайную метку процесса —
  история чатов переживает перезапуск, а повторённые номера теряли новые сообщения и правили старые строки;
  `published()` делает принятое сообщение участника событием чата (без `client_id`); сбой истории больше не мешает
  доставке; поток с итоговым текстом длиннее сообщения закрывается пустым черновиком.
- `mercurius-messenger` `ddbfbb5` → `ee1af69`: файл, пришедший по HTTP отдельно от сообщения (`keepUpload()`),
  сообщение называет `{"file_id": …}` один раз и в течение 5 минут; файлы опубликованного сообщения участника несут
  свой id, а id файлов — метку процесса. Нужно для файлов клиентского приложения (`files.upload`, `files.get`).
- `mercurius-messenger` `a55be7b` → `3c4e762` (по ревью безопасности файлов): загрузка привязана к своему клиенту
  (`keepUpload(userId, …)`) — номер загрузки угадывается, и чужой клиент через WebSocket API больше не может её
  назвать; у загрузок своё хранилище с бюджетом на клиента (200 МБ) и общим (512 МБ), встроенные файлы их больше не
  вытесняют; все файлы сообщения проверяются до приёма, отказ не тратит загрузки; названная загрузка хранится 15 минут
  для агента.
- `mercurius-i18n` `b5bafdd` → `f96aab3`: раздел справки о себе `channels` говорит о личных и общих чатах клиентского
  приложения, правиле упоминания в общем чате и местах проекта.
- `mercurius-messenger` `3c4e762` → `0684147`: `publish()` — событие чата другого мессенджера (места проекта в Telegram
  и Slack): номер, кольцо досылки, запись и отправка только подключённым адресам; `takeUpload()` отдаёт загрузку её
  клиенту один раз, чтобы приложение отправило её в место. Нужно для мест в клиентском приложении.
- `mercurius-messenger` `0684147` → `ce71a08`: ссылки `spec:` мест ведут в их собственный раздел спецификации
  (`brief/client-app.md#места-мессенджеров-в-клиентском-приложении`).
- `mercurius-i18n` `f96aab3` → `de3773d`: шапка автора `app.place.header` (`👤 Имя:`) для сообщения из клиентского
  приложения в место; `self.channels` — места проекта читаются и пишутся из клиентского приложения; `PLACE_FEED_DAYS`
  по умолчанию бессрочно.

### 2026-12-10 — канал ws для клиентского приложения

- `mercurius-messenger` `6ac21b9` → `d0acefd`: канал WebSocket ведёт несколько чатов участника, нумерует события чата
  и хранит их в кольце для досылки, повторяет квитанцию на повтор `client_id`, передаёт поток ответа
  (`stream.start`, `stream.delta`, `stream.step`, `stream.stop`) и состояние беседы (`status`). Тексты потока
  обрезаются до `TEXT_MAX`; поток, вытесненный сверх 100 открытых, закрывается кадром `stream.stop` с собранным
  текстом. `receive()` может вернуть `DuplicateMessage`. В приложении `WsApiGateway` не пускает кадр с чужим `chat`
  (ключ сверяется после разбора JSON, в том числе записанный через escape-последовательности) и не передаёт
  повтор дальше

### 2026-12-10 — спецификация участников в brief/members.md

- `mercurius-memory` `f6145dc` → `5dae95c`: ссылки `spec:` брифа и кода ведут в `brief/members.md` (прежде
  `brief/participants.md`)

### 2026-12-09 — права владельца проекта, задания, устаревшие README

- `mercurius-i18n` `b5bafdd` → `2a97483`: тексты уровня доступа к проекту (`tool.project.your_access`,
  `project.level.*`) и строка запуска задания о недостающем инструменте (`job.job_scheduler.lacking`)
- `mercurius-browser` `acd5b43` → `95d17f0`: README описывает браузер, как он работает: `puppeteer-core`, окно на экране
  в памяти, без плагина stealth
- `mercurius-claude-code` `bf466a8` → `dfaf205`: состояние в брифе и README — работает; прокси, лимиты и кеш промпта
  сделаны и проверены на настоящем CLI

### 2026-12-09 — клиент для рабочего стола на свежем mercurius-ui

- `mercurius-desktop` `d94c212` → `145757f`: закрепление mercurius-ui на 66b3765: общий файл кадров снова совпадает слово в слово, npm run check зелёный

### 2026-12-09 — сквозная зачистка после волн словаря

- `mercurius-ui` `9fa2a87` → `66b3765`: имя продукта «Меркуриус» в брифе и README, английский и китайский README по словарю
- `mercurius-mcp-a2a` `9640678` → `3f403f9`: имя продукта «Меркуриус» в брифе и README, английский и китайский README по словарю
- `mercurius-mcp-gemini-api` `439ba50` → `36c52ef`: имя продукта «Меркуриус» в брифе и README, английский и китайский README по словарю
- `mercurius-mcp-mail` `2903f75` → `5a5339f`: имя продукта «Меркуриус» в брифе и README, английский и китайский README по словарю
- `mercurius-mcp-ssh` `4f1cd0c` → `8ee4a78`: имя продукта «Меркуриус» в брифе и README, английский и китайский README по словарю
- `mercurius-connectors` `49f04be` → `f3faf4b`: имя продукта «Меркуриус» в брифе и README, английский и китайский README по словарю
- `mercurius-device` `bde4a5a` → `23d9613`: имя продукта «Меркуриус» в брифе и README, английский и китайский README по словарю
- `mercurius-llm` `689ed5c` → `1aba113`: имя продукта «Меркуриус» в брифе и README, английский и китайский README по словарю
- `mercurius-mcp-client` `9275c7b` → `73fa8a2`: имя продукта «Меркуриус» в брифе и README, английский и китайский README по словарю
- `mercurius-memory` `56a411b` → `f6145dc`: имя продукта «Меркуриус» в брифе и README, английский и китайский README по словарю
- `mercurius-messenger` `c6129f0` → `6ac21b9`: имя продукта «Меркуриус» в брифе и README, английский и китайский README по словарю
- `mercurius-messenger-telegram` `967a981` → `607c6c5`: имя продукта «Меркуриус» в брифе и README, английский и китайский README по словарю
- `mercurius-peer` `10a5027` → `34cf7c2`: имя продукта «Меркуриус» в брифе и README, английский и китайский README по словарю
- `mercurius-search` `8f98def` → `a2c9413`: имя продукта «Меркуриус» в брифе и README, английский и китайский README по словарю
- `mercurius-todo` `e6a4479` → `ba9971a`: имя продукта «Меркуриус» в брифе и README, английский и китайский README по словарю
- `mercurius-antigravity` `517624c` → `5058380`: имя продукта «Меркуриус» в брифе и README, английский и китайский README по словарю
- `mercurius-llama` `7e08e88` → `3548d93`: имя продукта «Меркуриус» в брифе и README, английский и китайский README по словарю
- `mercurius-media-docs` `bfc02ee` → `5631856`: имя продукта «Меркуриус» в брифе и README, английский и китайский README по словарю
- `mercurius-media-video` `06c1a53` → `839b8ad`: имя продукта «Меркуриус» в брифе и README, английский и китайский README по словарю
- `mercurius-telegram-bot-api` `81856ff` → `1d548d7`: имя продукта «Меркуриус» в брифе и README, английский и китайский README по словарю
- `mercurius-web` `2af39fb` → `b98385e`: имя продукта «Меркуриус» в брифе и README, английский и китайский README по словарю
- `mercurius-whisper` `d669ec4` → `b5cb750`: имя продукта «Меркуриус» в брифе и README, английский и китайский README по словарю
- `mercurius-skill-context-compact` `51568b4` → `abc9f33`: имя продукта «Меркуриус» в брифе и README, английский и китайский README по словарю
- `mercurius-skill-memory-file` `62c496a` → `79c1a72`: имя продукта «Меркуриус» в брифе и README, английский и китайский README по словарю
- `mercurius-skill-skill-creator` `593eb83` → `6a4266e`: имя продукта «Меркуриус» в брифе и README, английский и китайский README по словарю
- `mercurius-desktop` `bf1b05e` → `d94c212`: имя продукта «Меркуриус» в брифе и README, английский и китайский README по словарю; ссылки spec: — в подразделы поделённых разделов
- `mercurius-messenger-slack` `8f36ecc` → `da512e3`: имя продукта «Меркуриус» в брифе и README, английский и китайский README по словарю; ссылки spec: — в подразделы поделённых разделов
- `mercurius-claude-code` `f477d72` → `bf466a8`: имя продукта «Меркуриус» в брифе и README, английский и китайский README по словарю; ссылки spec: — в подразделы поделённых разделов
- `mercurius-browser` `2790f5a` → `acd5b43`: имя продукта «Меркуриус» в брифе и README, английский и китайский README по словарю; ссылки spec: — в подразделы поделённых разделов; комментарии без рассказа о том, где нашлась ошибка
- `mercurius-connect` `d17e3a3` → `8243313`: поле настроек и конфигурации InstanceKey, ошибка ErrInstanceKey; ключ server_key и флаг --server-key остались
- `mercurius-i18n` `9c5c03a` → `b5bafdd`: Меркуриус в русских текстах (агент называет себя так), «владелец» везде с уточнением; китайский каталог по китайским именам словаря

### 2026-12-09 — Словарь, волна наблюдаемости

- `mercurius-i18n` `5881fa7` → `9c5c03a`: шаг трассы, раздел справки о себе, набор оценки, ядро промпта, проверка экземпляра

### 2026-12-09 — Словарь, волны моделей и памяти

- `mercurius-memory` `81afb6b` → `56a411b`: `MemoryProposal`, `WordAliases`, разделы `member_profile` и `core_summary`, миграция 163
- `mercurius-llm` `b2d2b6c` → `689ed5c`: `MessageRole` вместо `Role`; подписка и роль модели в брифе и README
- `mercurius-i18n` `7111215` → `5881fa7`: роль модели, подписка, соответствия слов, `/words` и `/sleep`, оперативная память
- `mercurius-claude-code` `03c0017` → `f477d72`: подписка вместо аккаунта
- `mercurius-llama` `e7c76e7` → `7e08e88`: оперативная память
- `mercurius-telegram-bot-api` `e26587d` → `81856ff`: оперативная память
- `mercurius-whisper` `7e66468` → `d669ec4`: оперативная память
- `mercurius-skill-context-compact` `4f12854` → `51568b4`: `CompactionSummary`
- `mercurius-skill-memory-file` `ba36845` → `62c496a`: разделы `member_profile` и `core_summary`

### 2026-12-09 — Словарь, волна расширений

- `mercurius-i18n` `05bb869` → `7111215`: сервис, предустановленный MCP, компонент в текстах
- `mercurius-connect` `00f26e8` → `d17e3a3`: сервис, предустановленный MCP, компонент; якоря `spec:`
- `mercurius-mcp-a2a` `2389454` → `9640678`: сервис, предустановленный MCP, компонент; якоря `spec:`
- `mercurius-mcp-gemini-api` `e81f6c3` → `439ba50`: сервис, предустановленный MCP, компонент; якоря `spec:`
- `mercurius-mcp-mail` `ad25a3d` → `2903f75`: сервис, предустановленный MCP, компонент; якоря `spec:`
- `mercurius-mcp-ssh` `3157fa1` → `4f1cd0c`: сервис, предустановленный MCP, компонент; якоря `spec:`
- `mercurius-connectors` `d8516ca` → `49f04be`: сервис, предустановленный MCP, компонент; якоря `spec:`
- `mercurius-device` `527bc30` → `bde4a5a`: сервис, предустановленный MCP, компонент; якоря `spec:`
- `mercurius-llm` `043b255` → `b2d2b6c`: сервис, предустановленный MCP, компонент; якоря `spec:`
- `mercurius-mcp-client` `5c4920a` → `9275c7b`: сервис, предустановленный MCP, компонент; якоря `spec:`
- `mercurius-memory` `3251d0a` → `81afb6b`: сервис, предустановленный MCP, компонент; якоря `spec:`
- `mercurius-messenger` `9c73c26` → `c6129f0`: сервис, предустановленный MCP, компонент; якоря `spec:`
- `mercurius-messenger-slack` `36146e3` → `8f36ecc`: сервис, предустановленный MCP, компонент; якоря `spec:`
- `mercurius-messenger-telegram` `2889558` → `967a981`: сервис, предустановленный MCP, компонент; якоря `spec:`
- `mercurius-peer` `fabc931` → `10a5027`: сервис, предустановленный MCP, компонент; якоря `spec:`
- `mercurius-search` `cef8087` → `8f98def`: сервис, предустановленный MCP, компонент; якоря `spec:`
- `mercurius-todo` `323d301` → `e6a4479`: сервис, предустановленный MCP, компонент; якоря `spec:`
- `mercurius-antigravity` `c6289fe` → `517624c`: сервис, предустановленный MCP, компонент; якоря `spec:`
- `mercurius-browser` `a3c278d` → `2790f5a`: сервис, предустановленный MCP, компонент; якоря `spec:`
- `mercurius-claude-code` `31934a2` → `03c0017`: сервис, предустановленный MCP, компонент; якоря `spec:`
- `mercurius-llama` `1b33e46` → `e7c76e7`: сервис, предустановленный MCP, компонент; якоря `spec:`
- `mercurius-media-docs` `0fe3612` → `bfc02ee`: сервис, предустановленный MCP, компонент; якоря `spec:`
- `mercurius-media-video` `8a29cee` → `06c1a53`: сервис, предустановленный MCP, компонент; якоря `spec:`
- `mercurius-telegram-bot-api` `5ce2d49` → `e26587d`: сервис, предустановленный MCP, компонент; якоря `spec:`
- `mercurius-web` `123651a` → `2af39fb`: сервис, предустановленный MCP, компонент; якоря `spec:`
- `mercurius-whisper` `4dcc433` → `7e66468`: сервис, предустановленный MCP, компонент; якоря `spec:`
- `mercurius-skill-skill-creator` `36a809e` → `593eb83`: сервис, предустановленный MCP, компонент; якоря `spec:`

### 2026-12-09 — Словарь, волна мест исполнения

- `mercurius-i18n` `116728f` → `05bb869`: папки, двери и клиенты в текстах; раздел «Как устроено»
- `mercurius-device` `ba19c54` → `527bc30`: `LinkParams` вместо `Policy`; раздел «Как устроено»
- `mercurius-connect` `767e01e` → `00f26e8`: раздел «Как устроено», имена мест исполнения по словарю
- `mercurius-desktop` `41ffaf1` → `bf1b05e`: раздел «Как устроено», имена мест исполнения по словарю
- `mercurius-mcp-a2a` `7b686c5` → `2389454`: раздел «Как устроено», имена мест исполнения по словарю
- `mercurius-mcp-gemini-api` `1718d82` → `e81f6c3`: раздел «Как устроено», имена мест исполнения по словарю
- `mercurius-mcp-mail` `d7826b3` → `ad25a3d`: раздел «Как устроено», имена мест исполнения по словарю
- `mercurius-mcp-ssh` `b6c990a` → `3157fa1`: раздел «Как устроено», имена мест исполнения по словарю
- `mercurius-connectors` `7682122` → `d8516ca`: раздел «Как устроено», имена мест исполнения по словарю
- `mercurius-llm` `edfd4bb` → `043b255`: раздел «Как устроено», имена мест исполнения по словарю
- `mercurius-mcp-client` `15860ed` → `5c4920a`: раздел «Как устроено», имена мест исполнения по словарю
- `mercurius-memory` `bd0ebe4` → `3251d0a`: раздел «Как устроено», имена мест исполнения по словарю
- `mercurius-messenger` `cb07f17` → `9c73c26`: раздел «Как устроено», имена мест исполнения по словарю
- `mercurius-messenger-slack` `5444f33` → `36146e3`: раздел «Как устроено», имена мест исполнения по словарю
- `mercurius-messenger-telegram` `bb135e9` → `2889558`: раздел «Как устроено», имена мест исполнения по словарю
- `mercurius-peer` `1af2247` → `fabc931`: раздел «Как устроено», имена мест исполнения по словарю
- `mercurius-search` `1f60051` → `cef8087`: раздел «Как устроено», имена мест исполнения по словарю
- `mercurius-todo` `0178a32` → `323d301`: раздел «Как устроено», имена мест исполнения по словарю
- `mercurius-antigravity` `a93bab7` → `c6289fe`: раздел «Как устроено», имена мест исполнения по словарю
- `mercurius-browser` `1f1ae90` → `a3c278d`: раздел «Как устроено», имена мест исполнения по словарю
- `mercurius-claude-code` `1669abe` → `31934a2`: раздел «Как устроено», имена мест исполнения по словарю
- `mercurius-llama` `7c22268` → `1b33e46`: раздел «Как устроено», имена мест исполнения по словарю
- `mercurius-media-docs` `589ffc3` → `0fe3612`: раздел «Как устроено», имена мест исполнения по словарю
- `mercurius-media-video` `c15ed14` → `8a29cee`: раздел «Как устроено», имена мест исполнения по словарю
- `mercurius-telegram-bot-api` `04eca20` → `5ce2d49`: раздел «Как устроено», имена мест исполнения по словарю
- `mercurius-web` `860621e` → `123651a`: раздел «Как устроено», имена мест исполнения по словарю
- `mercurius-whisper` `5667c2b` → `4dcc433`: раздел «Как устроено», имена мест исполнения по словарю
- `mercurius-skill-context-compact` `088b82c` → `4f12854`: раздел «Как устроено», имена мест исполнения по словарю
- `mercurius-skill-memory-file` `9adee44` → `ba36845`: раздел «Как устроено», имена мест исполнения по словарю
- `mercurius-skill-skill-creator` `c63571b` → `36a809e`: раздел «Как устроено», имена мест исполнения по словарю

### 2026-12-09 — Словарь, волна секретов и ключей

- `mercurius-i18n` `a55fd48` → `116728f`: мастер-ключ `SECRETS_MASTER_KEY`, точка входа, код подключения, ключ экземпляра
- `mercurius-peer` `89c9164` → `1af2247`: точка входа в брифе и ссылке
- `mercurius-device` `770c9ba` → `ba19c54`: ключ экземпляра, точка входа
- `mercurius-llm` `37173d2` → `edfd4bb`: токен доступа, ключ провайдера
- `mercurius-search` `f7ae583` → `1f60051`: ключ провайдера
- `mercurius-connect` `9feb2cb` → `767e01e`: ключ экземпляра и точка входа в брифе и комментариях; поле `ServerKey` и флаг остались
- `mercurius-desktop` `9e5d1b7` → `41ffaf1`: ключ экземпляра и точка входа в брифе, README и комментариях
- `mercurius-mcp-a2a` `828150f` → `7b686c5`: точка входа и ключ агента в брифе и README
- `mercurius-mcp-gemini-api` `5bd11be` → `1718d82`: ключ провайдера
- `mercurius-web` `e3ce8f1` → `860621e`: ключ экземпляра
- `mercurius-llama` `2a620bf` → `7c22268`: токен доступа
- `mercurius-claude-code` `616fb72` → `1669abe`: ключ провайдера
- `mercurius-antigravity` `564923d` → `a93bab7`: ключ провайдера

### 2026-12-09 — Словарь, волна разрешений

- `mercurius-i18n` `e12d7df` → `a55fd48`: охват разрешения, недопустимые команды, политика участника и проекта; `/grants`; ключи `agent.grants.scope`, `agent.grants.g_scopes`

### 2026-12-09 — Словарь, волна сети агентов

- `mercurius-i18n` `781d57c` → `e12d7df`: сосед вместо агента сети и neighbour; ключи `peer.agent_knocks.*`, `peer.shared_models.*`; `/peer pair`, `/peer share`
- `mercurius-peer` `bfe4df1` → `89c9164`: peer вместо neighbour в коде, тестах, текстах и документации; поле `neighbours` в ListPeers осталось
- `mercurius-mcp-a2a` `e2ee298` → `828150f`: подсказка называет `/peer pair`; документация говорит peer и токен точки входа
- `mercurius-memory` `6c13053` → `bd0ebe4`: слово рядом с иероглифом названо прямо
- `mercurius-llm` `a35cb35` → `37173d2`: peer в сообщениях двух тестов
- `mercurius-browser` `668d250` → `1f1ae90`: другой контейнер в комментарии

### 2026-12-09 — Словарь, волна работы и делегирования

- `mercurius-i18n` `d864d66` → `781d57c`: субагент, проверяющий и часть в текстах делегирования; ключи `delegation.subagent_*`; SQL отчёта делегирования ушёл в код
- `mercurius-todo` `2c8e999` → `0178a32`: список дел беседы, субагент
- `mercurius-llm` `417741d` → `a35cb35`: делегированный запуск назван субагентом
- `mercurius-memory` `376e946` → `6c13053`: делегированный запуск назван субагентом
- `mercurius-media-video` `df848e0` → `c15ed14`: параллельные процессы пула названы процессами пула
- `mercurius-skill-context-compact` `9327aaf` → `088b82c`: список дел беседы
- `mercurius-skill-memory-file` `31033f5` → `9adee44`: делегированный запуск назван субагентом

### 2026-12-09 — Словарь, волна проектов и контекстов

- `mercurius-i18n` `7f8cdde` → `d864d66`: описание проекта вместо карточки (ключи `*.brief`), активный проект вместо проекта чата
- `mercurius-skill-context-compact` `a587a5d` → `9327aaf`: ссылка на раздел «Контекст модели»

### 2026-12-08 — Определение мессенджера

- `mercurius-messenger` `ac7555a` → `cb07f17`: докблок Messenger: определение и spec:

### 2026-12-08 — Мессенджер в текстах

- `mercurius-i18n` `bcb45bc` → `7f8cdde`: тексты говорят «мессенджер» вместо канала-мессенджера; SQL отчёта трассировки — колонка messenger
- `mercurius-messenger` `40faa62` → `ac7555a`: брифы и README: мессенджер, паблик, транспорт
- `mercurius-messenger-telegram` `b6b21d9` → `bb135e9`: брифы и README
- `mercurius-messenger-slack` `aca0f69` → `5444f33`: брифы и README
- `mercurius-device` `67a8cdc` → `770c9ba`: README: Transport
- `mercurius-peer` `261f006` → `bfe4df1`: BRIEF.md: транспорт
- `mercurius-llm` `98fb682` → `417741d`: ссылки на переименованные заголовки
- `mercurius-connectors` `f5fcbfe` → `7682122`: ссылки на переименованные заголовки
- `mercurius-skill-memory-file` `05dc021` → `31033f5`: паблик среди мест
- `mercurius-mcp-a2a` `e3d0181` → `e2ee298`: BRIEF.md: транспорт
- `mercurius-desktop` `f3d16e7` → `9e5d1b7`: ссылки на переименованные заголовки
- `mercurius-ui` `53cddc6` → `9fa2a87`: ссылки на переименованные заголовки

### 2026-12-08 — Инструмент пабликов и домашний мессенджер

- `mercurius-i18n` `a032e40` → `bcb45bc`: ключи tool.public_channel_post.*, settings.about.home_messenger, settings.group.messengers

### 2026-12-08 — Поле messenger

- `mercurius-messenger` `20b2c34` → `40faa62`: поле $channel сообщений и нажатий → $messenger
- `mercurius-messenger-telegram` `4f87dc1` → `b6b21d9`: $channel → $messenger
- `mercurius-messenger-slack` `ffe3f2c` → `aca0f69`: $channel → $messenger; id канала Slack в тестах остаётся channel

### 2026-12-08 — Мессенджер вместо канала

- `mercurius-messenger` `e2f20a7` → `20b2c34`: Channel → Messenger, возможности …Messenger, StreamingChannel → AnswerStreamMessenger, ChatKind → ChatType (М-1, М-5, М-29)
- `mercurius-messenger-telegram` `d7e8942` → `4f87dc1`: TelegramChannel → TelegramMessenger
- `mercurius-messenger-slack` `4769887` → `ffe3f2c`: SlackChannel → SlackMessenger
- `mercurius-mcp-a2a` `67a843b` → `e3d0181`: BRIEF.md: PeerPosts, PeerPlaceAccesses

### 2026-12-08 — Транспорт устройства и A2A

- `mercurius-device` `14d8b60` → `67a8cdc`: интерфейс Channel → Transport (М-30), двойник MemoryTransport
- `mercurius-peer` `3bfee49` → `261f006`: A2aChannel → A2aTransport (М-30), двойник MemoryTransport

### 2026-12-08 — memory, i18n: посетитель, аккаунт, отправитель

- `mercurius-memory` `e99ca83` → `376e946`: подпись слоя 1 — `$whose`.
- `mercurius-i18n` `15ef940` → `a032e40`: посетитель вместо «незнакомца»; «аккаунт» мессенджера вместо «учётной записи»; параметр `group_ignore` — `sender`.

### 2026-12-08 — владелец агента в текстах, коде и брифах

- `mercurius-memory` `38bcf01` → `e99ca83`: идентификаторы говорят agentOwner (`Audience::AGENT_OWNER`, `Fact::AGENT_OWNER_SAID`), хранимые значения прежние; бриф и README — «владелец агента».
- `mercurius-i18n` `fc54289` → `15ef940`: русские тексты — «владелец агента», «владелец проекта», «хозяин»; ключи `agent_ownership.*`; новые имена переменных `.env`.
- `mercurius-messenger-slack` `5d1bed4` → `4769887`: в манифесте — `SLACK_AGENT_OWNER_ID`.
- `mercurius-llm` `8ae40ee` → `98fb682`: спецификация называет владельца агента с уточнением.
- `mercurius-connectors` `0b2faa8` → `f5fcbfe`: спецификация называет владельца агента с уточнением.
- `mercurius-peer` `75c21d3` → `3bfee49`: спецификация называет владельца агента с уточнением.
- `mercurius-device` `736ac53` → `14d8b60`: спецификация называет владельца агента с уточнением.
- `mercurius-browser` `0ec5ed5` → `668d250`: спецификация называет владельца агента с уточнением.
- `mercurius-whisper` `8c79644` → `5667c2b`: спецификация называет владельца агента с уточнением.
- `mercurius-claude-code` `fa1f61b` → `616fb72`: спецификация называет владельца агента с уточнением.
- `mercurius-antigravity` `ca796af` → `564923d`: спецификация называет владельца агента с уточнением.
- `mercurius-llama` `1372def` → `2a620bf`: спецификация называет владельца агента с уточнением.
- `mercurius-web` `a51813e` → `e3ce8f1`: спецификация называет владельца агента с уточнением.
- `mercurius-mcp-ssh` `21729c1` → `b6c990a`: спецификация называет владельца агента с уточнением.
- `mercurius-mcp-gemini-api` `b4a3202` → `5bd11be`: спецификация называет владельца агента с уточнением.
- `mercurius-mcp-a2a` `66cad62` → `67a843b`: спецификация называет владельца агента с уточнением.
- `mercurius-connect` `a17df38` → `9feb2cb`: спецификация называет владельца агента с уточнением.
- `mercurius-desktop` `b8c4c26` → `f3d16e7`: спецификация называет владельца агента с уточнением.
- `mercurius-skill-memory-file` `c5f3f65` → `05dc021`: спецификация называет владельца агента с уточнением.

### 2026-12-08 — memory, i18n, browser, antigravity, connect: участник — member

- `mercurius-memory` `56cd20a` → `38bcf01`: комментарии и имена тестов говорят member вместо participant.
- `mercurius-i18n` `2467be6` → `fc54289`: ключи инструментов `members` и `set_member_policy`; английские тексты — member, китайские — 成员; русские сохраняют «участник».
- `mercurius-browser` `7fc0913` → `0ec5ed5`: комментарии и имена тестов: member вместо participant.
- `mercurius-antigravity` `cf000c6` → `ca796af`: комментарий: member вместо participant.
- `mercurius-connect` `00aa3a6` → `a17df38`: комментарий: member вместо participant.

### 2026-12-08 — memory, i18n: участник называется member

- `mercurius-memory` `554b296` → `56cd20a`: область памяти участника — `member:<номер>` (`Audience::member`), у
  предложения — `member_id`; миграция 152 переименовывает колонку и переводит сохранённые области, обратная — в
  `migrations/down/` ([словарь](../brief/glossary.md#люди-и-роли-в1)).
- `mercurius-i18n` `90b74ed` → `2467be6`: ключи и тексты о номере участника говорят `member_id`.

### 2026-12-08 — i18n: предел вызова, обрезанный ответ, служебная заметка

- `mercurius-i18n` `ab3acac` → `90b74ed`: текст о том, что `timeout` из аргументов выше предела одного вызова; текст об обрезанном ответе модели, смотрящей картинки; подпись `skill_view` о файлах скилла взята в скобки как служебная заметка, чтобы модель не переносила её в файл скилла.

### 2026-12-07 — i18n: лимиты в отчёте об остановке

- `mercurius-i18n` `2ae4cb9` → `ab3acac`: отчёт об остановке запуска называет лимиты ходов, токенов и времени
  ([права запуска в группе](../brief/channels.md#права-запуска-в-группе))

### 2026-12-07 — i18n: где лежит файл скилла

- `mercurius-i18n` `3a4dad7` → `2ae4cb9`: `skill_view` называет путь к `SKILL.md` от папки контекста и как поправить
  строку; для скилла вне этой папки — только `skill_save`
  ([каталог и замок скиллов](../brief/skills-mcp.md#как-сделано-каталог-замок-и-проверка-скиллов)).

### 2026-12-07 — media-video: уборка папки шрифтов, нехватка памяти

- `mercurius-media-video` `7d67ae1` → `9f68a8a`: папка запроса удаляется вместе с вложенной папкой шрифтов; раньше
  после каждого монтажа со шрифтами она оставалась в tmpfs модуля.
- `9f68a8a` → `df848e0`: ffmpeg, убитый ядром на пределе памяти (код 137, ничего не сказав), называется «ran out of
  memory» с подсказкой, что делать, вместо «ffmpeg failed».

### 2026-12-07 — media-video, i18n: стиль субтитров и шрифты

- `mercurius-media-video` `51fb066` → `7d67ae1`: файл ASS рисуется своими стилями — `force_style` больше не
  перекрывает его шрифт, цвета и обводку; у реплик и SRT появились `font`, `bold`, `border`, `border_color`,
  `shadow`; `fonts` — файлы TTF/OTF запроса, их получает libass через отдельный `fontsdir`
  ([монтаж](../services/media-video/BRIEF.md#монтаж)).
- `mercurius-i18n` → `3a4dad7`: описание субтитров `video_edit` называет новые поля.
- Приложение: `video_edit` передаёт шрифты из песочницы модулю под номерами файлов, как ролики и дорожки.

### 2026-12-07 — llm: повтор и файл на диске для видео Alibaba

- `mercurius-llm` `14b6c36` → `8ae40ee`: оборванное скачивание готового видео Alibaba повторяется до трёх раз; с
  каталогом файл идёт на диск потоком (до 2 ГБ), в `VideoResult` — путь `file`. Приложение передаёт временный каталог
  и кладёт файл в песочницу потоком
  ([большие файлы и видео](../brief/history.md#большие-файлы-и-видео)).

### 2026-12-06 — web, desktop: веб-приложение и клиент на общей библиотеке

- Новый модуль `mercurius-web`, сабмодуль `services/web`, `3afbb8e`: браузер, PWA, Telegram Mini App; вход
  устройством `chat` (WebCrypto, неизвлекаемый ключ в IndexedDB), `initData` из фрагмента адреса, без скрипта
  Telegram; профиль compose `web`, включён по умолчанию, своя сеть с `app`.
- `desktop` `b850a01`, `6da083a`: страница на компонентах `mercurius-ui`, зависимость git по https.

### 2026-12-06 — ui: прокрутка чата в узком окне

- `ui` `53cddc6`: у `main` в колонке не было `min-h-0` — длинная карточка растягивала страницу, поле ввода уходило за
  окно Mini App; `web` и `desktop` на этом коммите.

### 2026-12-06 — web: повторный вход в Mini App

- `web`: в Mini App отозванный сохранённый ключ входит заново через Telegram (initData запуска хранится на один
  вход), а не показывает форму кода; найдено живой проверкой.

### 2026-12-06 — device: возможности с вариантом

- `device` `736ac53`: имена возможностей в `hello` принимают двоеточие (`exec:bash`) — клиент шлёт возможность на
  каждую оболочку, и сервер отвергал любую машину с оболочкой (`4002 capabilities`); найдено живой проверкой.

### 2026-12-06 — ui, web, desktop, i18n: правки после проверки вживую

- `ui` `2f6fe9b`: оболочка в узком окне — верхняя полоса значков ниже `sm`, имена разделов в `aria-label`, `h-dvh`.
- `web` `67850bf`, `442b559`: манифест как `application/manifest+json`; `mercurius-ui` `2f6fe9b`.
- `desktop` `549295c`: `mercurius-ui` `2f6fe9b`.
- `i18n` `f95969c`: `machine.web` — устройство веб-приложения в карточках и списках.

### 2026-12-06 — ui: общая библиотека интерфейса

- Новый репозиторий `mercurius-ui`, сабмодуль `clients/ui`, `00f5e60`: компоненты `AppShell`, `SignIn`, `ChatView`,
  `ChatList`, `ProjectList`, логика кадров и ленты из клиента для рабочего стола, тема по `DESIGN.md`, шрифты в
  пакете; Storybook, vue-tsc, ESLint, vitest — в `npm run check`. `DESIGN.md` перенесён из `mercurius-docs`
  (`f32208a`: там BRIEF и CLAUDE.md указывают новое место).

### 2026-12-06 — i18n: экземпляр без Telegram

- `i18n` `b00d797`: строки `doctor` о выключенном Telegram и об экземпляре, до которого не добраться; тема
  `self.channels` — куда идут карточки владельцу агента без Telegram.

### 2026-12-06 — desktop, i18n: вход клиента для рабочего стола кодом

- `desktop` `551dedb`: строка `mdc1.` от `bin/desktop-code.php` — ключ устройства P-256, закреплённый ключ экземпляра,
  `/connect/ws` с типом устройства `chat`, кадры `chat.frame`/`chat.send`; проверено по образцам рукопожатия `mercurius-connect`;
  ESLint в `npm run check`. Ревью безопасности — исправлено: ключ устройства забывается только при `revoked`, размер
  в байтах UTF-8, вход кодом без надёжного хранилища ключа не начинается.
- `i18n` `a81de6b`: `machine.desktop`, вход клиента в разделе `self.channels`.

### 2026-12-06 — desktop: заготовка клиента для рабочего стола

- Новый репозиторий `mercurius-desktop`, сабмодуль `clients/desktop`, `1e30363`: Electron 45, Vite 8, Vue 3, Nuxt UI 4,
  TypeScript 6; `npm run check` (vue-tsc, tsc, vitest — 25 тестов), CI одной задачей без скачивания Electron.
- Проверено вживую на подставном агенте через DevTools: вход, отказ ключа, списки, сообщение, нажатие кнопки, правка;
  разметка агента показана текстом. Ревью кода — исправлено: ключ в `basic_text`, пинг, подтверждения после разрыва,
  потеря черновика, кадры до готовности страницы, адрес с портом, отказанный ключ на диске, гонка входа и выхода.

### 2026-12-06 — connect: выпуск v0.1.0 и политика подписи

- Тег `v0.1.0` на `e45c0ca`: шесть бинарников, `SHA256SUMS`, аттестация сборки; хеши — в `clients/connect.json`.
- `connect` `00aa3a6`: раздел «Code signing policy» в README на трёх языках (условие SignPath Foundation), ссылка на
  него в заметках выпуска.

### 2026-12-06 — device, connect: обновление и автозапуск

- `device` `9deef3d`: `ready` может назвать выпуск клиента (`release` — версия и хеш бинарника цели).
- `connect` `e45c0ca`: команды `update` (SHA-256 от агента, аттестация при `gh`, откат — только `--force`) и
  `autostart` (systemd пользователя, launchd, ключ Run), README на трёх языках.

### 2026-12-06 — connect, i18n: экран машины

- `connect` `ddeeb43`: флаг `--screen`, пакет `screen` (Windows через `syscall`, Linux X11 через `github.com/jezek/xgb`,
  без cgo), методы `screen.shot` и `screen.act`, запрещённые сочетания и тексты, `stop` в терминале; `file.read` с
  `max` 0 — без предела размера.
- `i18n` `6ef9dc0`, `92386a8`: тексты инструмента `machine_screen`, тема `machines`; у файлов машины больше нет
  предела размера.

### 2026-12-06 — connect, i18n: сеть через машину

- `connect` `4663fb8`: метод `net.dial` — соединение TCP по списку `network` в `policy.json` (имя, адрес или сеть
  CIDR, порт или `*`; пустой список — отказ во всём), байты в обе стороны с закрытием половины, до 16 соединений.
- `i18n` `4f17c40`, `39c5bd1`: тексты инструмента `machine_net`, отказов пробросов, тема `machines`.

### 2026-12-05 — connect, i18n: файлы машины

- `connect` `ce27f23`: методы `file.list`, `file.read`, `file.write` — данные в потоке после ответа, сумма sha256,
  запись через временный файл и переименование, каталоги `files` в `policy.json`, до 4 передач.
- `i18n` `9f3e45a`: тексты инструмента `machine_file`, обрыва и предела передачи, недопустимых мест; тема `machines`.

### 2026-12-05 — device, connect, i18n: команды на машине

- `device` `79025ad`: запрос, который перестали ждать, сопровождается уведомлением `$/cancel` с его номером.
- `connect` `fa43d88`, `39db62f`: `$/cancel` отменяет обработчик; метод `exec` (bash, CMD, PowerShell, дерево
  процессов, окно вывода, запрещённые переменные), локальная политика клиента `policy.json`, журнал `actions.log`.
- `i18n` `ff21919`: тексты `machine_run`, отказов машины и правил недопустимых команд для Windows.
- Ревью этапа: `connect` `efcf467` — задание Windows (Job Object) завершает и осиротевших потомков, вывод CMD и
  PowerShell в UTF-8, каталог на другой машине отклоняется до обращения к ней, `$/cancel` не теряется, больше
  запрещённых переменных и форм маскирования; `device` `0ab1287` — отмена не подменяется ошибкой отправки
  `$/cancel`; `i18n` `16fd7c7`.

### 2026-12-05 — device, connect, i18n: вход машин

- `device` `3e297fb`: `ready` называет состояние устройства (`active` или `pending` — машина участника ждёт
  одобрения владельца агента).
- `connect` `24d4a99`: клиент читает это состояние и пишет «ждёт одобрения владельца агента»; `clients/connect.json`
  основного репозитория закрепляет этот коммит для команды подключения. `7ad9691`: каждый `join` создаёт
  новый ключ — машина, которую отозвали, подключается снова новым кодом (находка ревью этапа).
- `i18n` `4680d06`, `c5857fa`: тексты инструментов `machine_connect` и `machines`, карточки владельца агента, сообщений о
  машине, `/machine`, раздела справки о себе `machines` и строки `doctor` на трёх языках.

### 2026-12-05 — device и connect: протокол устройств

- Новый пакет `mercurius-device` (`1ba2909`) и новый клиент `mercurius-connect` (`36f9752`): один протокол с двух
  сторон, общие образцы кадров и векторы рукопожатия; подписи Go проверяются в PHP.
- Ревью этапа: исправлены потеря окна при отменённой записи (Go), очередь управления без предела и длинные `id`
  (PHP), зависшее чтение после своего RST (оба), причина RST при отправке, IPv6 в аудитории; `device` `2c2aeb0`,
  `connect` `84e5892`.
- Основной репозиторий: путь `packages/device` в `composer.json`, сабмодули в `bin/update.sh` и CI; код ядра
  пакетом пока не пользуется — точка входа `/connect/ws` появится следующим шагом.

### 2026-12-05 — llm: расход мышления Gemini

- `mercurius-llm` `6380c89` → `14b6c36`: мысли, которые совместимый адрес Gemini считает только в `total_tokens`,
  идут в выход и в `reasoning_tokens`; бриф — живая проверка Gemini ключом.

### 2026-12-05 — memory: отчёт /dream один раз

- `mercurius-memory` `ad78a39` → `554b296`: `Consolidation::run(answered: true)` — отчёт прохода по команде владельца агента
  не шлётся ему повторно, ответ считается доставкой.

### 2026-12-05 — i18n: файл без модели можно переслать

- `mercurius-i18n` `4837f88` → `3ca4900`: `media.intake.not_set` говорит, что файл сохранён и его можно переслать без
  модели; варианты назначить модель — только если нужно содержимое.

### 2026-12-05 — i18n: мессенджер в ответе send_message

- `mercurius-i18n` `2eb6f03` → `4837f88`: `tool.send_message.sent` и `sent_waiting` называют мессенджер, описание
  `messenger` велит передать мессенджер, названный собеседником.

### 2026-12-05 — встроенный скилл context-compact

- Новый репозиторий `mercurius-skill-context-compact` (`a587a5d`), сабмодуль `skills/context-compact`: шаблон
  резюме при сжатии беседы; приложение берёт тело его `SKILL.md` как указания резюме, без сабмодуля — встроенный текст.
  Разделы — по образцу hermes, следующий шаг только из плана — по образцу `compact-ready`.

### 2026-12-05 — i18n: режимы канала Slack

- `mercurius-i18n` → `2eb6f03`: строка Slack в промпте и тема `channels` говорят о режимах канала и `groups ask`.

### 2026-12-05 — messenger-slack: ответ на нажатие в треде

- `messenger-slack` → `5d1bed4`: эфемерный ответ на нажатие — в треде нажатой карточки.

### 2026-12-05 — i18n: мессенджер личного сообщения

- `mercurius-i18n` → `4922058`: аргумент `messenger` у `send_message` и ошибка «нет учётной записи в …».

### 2026-12-05 — агентский интерфейс Slack

- `messenger` → `e2f20a7`: `StreamingChannel::streamStep` (`StepState`), кнопки отзыва в `stopStream`.
- `messenger-slack` → `12180bb`: личка — треды; статус сессии и стрим с шагами, отзывом и «Стопом».
- `mercurius-i18n` → `76fefa9`: тексты отзыва.

### 2026-12-05 — i18n: итог карточки связи

- `mercurius-i18n` `6f0f859` → `043b14a`: `link.card_approved` — карточка связи говорит о решении коротко.

### 2026-12-05 — messenger-slack, i18n: ответ в канале без треда

- `messenger-slack` `b426ce5` → `cbad965`: `replyInThread` — сообщение канала без своего треда, если владелец агента так выбрал.
- `mercurius-i18n` `320d09a` → `6f0f859`: описание настройки `SLACK_REPLY_IN_THREAD`.

### 2026-12-05 — messenger-slack: ответ в тред

- `messenger-slack` `627df5b` → `b426ce5`: сообщение канала открывает свой тред (ответ туда, тред — одна беседа), тред
  бота или где он отвечал — обращение к нему; ответ на нажатие не повторяется, если карточка изменилась.

### 2026-12-05 — messenger-slack: название канала

- `messenger-slack` `72b5034` → `627df5b`: `SlackGateway::titleOf` — название канала через `conversations.info`
  (час в памяти); сообщение канала несёт `chatTitle`, карточка владельца агента называет место.

### 2026-12-05 — messenger-slack: личка по номеру человека

- `messenger-slack` `aa150a0` → `72b5034`: личный чат — `slack:U…` во входящих и исходящих, как в Telegram; id лички
  `D…` — через `conversations.open` один раз. С `slack:D…` кнопки и подтверждения в личке отклонялись как чужие.

### 2026-12-05 — i18n: особенности мессенджера

- `mercurius-i18n` `c984d90` → `320d09a`: строки мессенджера в промпте (`channel_telegram`, `channel_slack`) и
  подсказка `chat.slack_commands` — в Slack команды пишутся через `/mercurius`.

### 2026-12-05 — messenger-slack: подписка для agent_view

- `messenger-slack` `4d39c4d` → `aa150a0`: в манифест добавлено событие `app_home_opened` — без него Slack не принимает
  манифест с `agent_view`; само событие разборщик пропускает (тест).

### 2026-12-05 — messenger-slack: вебхук

- `messenger-slack` `2d635e3` → `4d39c4d`: `SlackWebhook` — Slack по HTTP: подпись `v0`, `url_verification`, ответ сразу,
  тот же конверт, что у Socket Mode.

### 2026-12-05 — i18n: мессенджеры экземпляра

- `i18n` `ee9f197` → `c984d90`: `self.channels.connected` — какие мессенджеры подключены и как включить Slack.

### 2026-12-05 — messenger-slack: новый пакет

- `messenger-slack` `2d635e3`: адаптер Slack — Socket Mode, Web API, разбор конвертов, `SlackChannel`, Markdown → mrkdwn,
  манифест приложения; README на трёх языках, BRIEF, проверки и CI с первого коммита.

### 2026-12-05 — i18n: поток проекта в нескольких местах

- `i18n` `c8d822c` → `ee9f197`: подписи копий слов, ответов и итогов заданий в другие места проекта, файл строкой;
  `self.project_stream` для раздела `projects`.

### 2026-12-05 — i18n: связь учётных записей

- `i18n` `92eae41` → `a525b2f` → `c8d822c`: тексты `/link` и `/unlink`, карточки владельцу агента, отказов и итогов связи; строки
  `self_info` со связанными учётными записями; `/link` в приветствии.

### 2026-12-04 — messenger, messenger-telegram, i18n: ядро без допущений Telegram

- `messenger` `64df240` → `c9fc481` → `37563e5`: `ChatKinds` (вид чата по id) и `ChatCapabilities` (возможности чата), `threadStarterId` (кто начал ветку), пределы файлов WebSocket;
  `RoutingChannel` их передаёт, чаты WebSocket — личные.
- `messenger-telegram` `5a770e7` → `9f048f3` → `d7e8942`: вид чата Telegram по id, автор темы форума, предел скачивания по серверу (20 МБ облако,
  2000 МБ свой), текст и цитата из пробелов — пустые.
- `i18n` `b15bb9a` → `07888c1` → `92eae41`: настройка `HOME_CHANNEL` и группа `channels`; отказы называют мессенджер
  чата, тексты без слова Telegram.

### 2026-12-04 — messenger, messenger-telegram: общая модель и пакет Telegram

- `messenger` `72c1746` → `85de2e4`: `Capabilities` подробнее (удаление, диалект разметки `Formatting`, пределы кнопок,
  интервал отправки, треды, темы, пределы файлов), `RoutingChannel::capabilitiesOf()` — возможности канала чата.
- `messenger` → `20903db`: `ChatKind`, `RepliedMessage`, `ChatMove` и нормализованные поля `IncomingMessage` (название
  и вид чата, форум, тема как беседа, имя темы, цитата, пересланное, переезд группы, описание медиа без текста).
- `messenger` → `ab83cd4`: данные кнопки до 2000 байт, предел — у канала; сверх него — неудачный `SendResult`.
- `messenger` → `2158216`: `StreamingChannel`, `ReactionChannel`, `EphemeralChannel`, `SessionStatusChannel`,
  реакции Telegram, общий тест договора канала `Testing\ChannelContract`.
- `messenger` → `64df240`: адаптер Telegram вынесен в свой пакет; зависимости HTTP-клиента и файлов ушли с ним.
- `messenger-telegram` `5a770e7`: новый пакет `opencck/mercurius-messenger-telegram` — тот же код и пространство имён
  `Mercurius\Messenger\Telegram`, код приложения не менялся.

### 2026-12-04 — i18n: чего у собеседника нет

- `i18n` `55ef490` → `b3a8f1b` → `b15bb9a`: тексты инструмента `unavailable_tools`; `self.tools` указывает на него;
  раздел инструментов роли говорит, что `request_tool` их не выдаёт.

### 2026-12-04 — browser, i18n: имя файла загрузки и непринятая загрузка

- `mercurius-browser` `9cf7ecb` → `731e51c` → `7fc0913`: ответ `POST /upload` — `unchanged: true`, если страница после загрузки не
  изменилась (текст, адреса картинок и видео; второй взгляд через 2 с). Найдено на F: сайт иногда молча не берёт
  кадр.
- `i18n` `b418d69` → `c697acd` → `55ef490`: `tool.browser.upload_name`, `tool.browser.upload_unchanged` — без
  догадки, что дело в имени файла (проверка вживую: тот же файл под тем же именем в другой раз прошёл).

### 2026-12-04 — i18n: страницы браузера в истории

- `i18n` `a2d9110` → `b418d69`: `agent.agent_loop.pages_note` — страницы, открытые в конце запуска.

### 2026-12-04 — i18n: обещание вернуться позже

- `i18n` `6a375ca` → `a2d9110`: `agent.agent_loop.later_promise` — напоминание, что обещание вернуться держится только на
  задании.

### 2026-12-04 — peer, mcp-a2a: кто пишет в ленте

- `peer` `60b0d20` → `75c21d3`: описание `place_read` — людей различать по `from.id`, не по имени.
- `mcp/a2a` `d2c96a7` → `66cad62`: `composer.lock` на этот `peer`.

### 2026-12-04 — peer, mcp-a2a, i18n: личка агента как место

- `peer` `2f78ae6` → `60b0d20`: `place_read` называет место `private` — личку агента с ботом.
- `mcp/a2a` `4a9d215` → `d2c96a7`: `composer.lock` на этот `peer`.
- `i18n` `a297c37` → `6a375ca`: `self.places` — о месте `private`.

### 2026-12-04 — browser: скрытые поля выбора файла в снимке

- `mercurius-browser` `6924578` → `8b6a835` → `9cf7ecb`: поле `input:file` получает номер в снимке и скрытым, со словами своего
  места (самый широкий текст вокруг до 80 знаков — с названием слота); отказ при нескольких полях говорит, где их искать. Найдено на F: у формы ключевых кадров три скрытых поля.

### 2026-12-04 — peer, mcp-a2a, i18n: чтение мест агентами

- `peer` `403b2fb` → `2f78ae6`: инструменты MCP `place_read` (`ReadPlace`) и `place_file` (`GetPlaceFile`): картинка —
  блоком `image`, короткий звук — `audio`, ссылка — ещё и `resource_link`; файл на диск — только у точки входа со своими
  файлами (`keepsFiles`, у `/mcp` выключено).
- `mcp/a2a` `b947b4b` → `4a9d215`: `composer.lock` на этот `peer`, новые инструменты в README.
- `i18n` `8544dd1` → `a297c37`: `self.places` — кто читает места, `ReadPlace`, `GetPlaceFile`, срок ленты;
  `settings.about.place_feed_days`.

### 2026-12-04 — i18n: шапки сообщения и вопроса агента

- `i18n` `f584c21` → `8544dd1`: `peer.post.header` — «🤖📢 Агент … — сообщение», новая `peer.ask.header` — «🤖❓ Агент … —
  вопрос»: в теме видно, ответит ли бот.

### 2026-12-04 — browser, i18n: загрузка файла в браузер

- `mercurius-browser` `0f12530` → `6924578`: `POST /upload` — файл телом запроса (поток, до 512 МБ) в поле выбора
  файла по номеру, в единственное поле страницы или в окно выбора файла, которое открывает кнопка или точка скриншота
  (окно перехватывается); файлы ждут страницу час и уходят с браузером профиля.
- `i18n` `932b4b8` → `f584c21`: действие `upload` инструмента `browser`, скриншот в задаче другого агента остаётся в
  песочнице (`tool.browser.shot_kept_only`), раздел `self.browser` говорит, как загрузить файл.

### 2026-12-03 — llm, i18n: медиа у провайдеров по ключу

- `llm` `ee14ad5` → `6380c89`: каталоги совместимых провайдеров, OpenAI и Gemini хранят модели распознавания, речи,
  картинок и видео со своим выходом; `Provider\MediaApis` — какие виды даёт провайдер в форме OpenAI;
  `OpenAI\AudioClient` (речь, части до предела модели и склейка WAV) и `OpenAI\ImagesClient` (картинки base64 или по
  ссылке).
- `i18n` `ac164f4` → `932b4b8`: `media.models.provider_no_kind`; раздел `self.models` называет провайдеров распознавания,
  речи и картинок по ключу; модуль whisper — провайдер, которого выдают соседям бесплатно (`peer.models_admin.pays_module`).

### 2026-12-03 — i18n: чем распознаётся речь при пустом списке

- `i18n` `56914fd` → `ac164f4`: строка `model.lists.local_speech` — у пустой категории `speech` список категорий
  называет работающий модуль whisper и его модель.

### 2026-12-03 — peer, mcp-a2a: памятка клиенту, куда пишет инструмент

- `peer` `1497653` → `bb9d6d5` → `403b2fb`: `NetworkTools::GUIDE` — где пишут `message_send`, `post`, `ask` и когда какой;
  описания `message_send`, `post`, `ask`, `places` говорят то же коротко.
- `mcp/a2a` `6231701` → `cf32199` → `b947b4b`: этот `peer`, `instructions` сервера заканчиваются памяткой.

### 2026-12-03 — peer, mcp-a2a: ответ message_send до обрыва клиентом

- `peer` `e5d0f09` → `1497653`: `message_send` ждёт не больше 50 с (клиенты MCP обрывают вызов через 60 с), задача в
  работе отвечает `next` с `task_get`; описание говорит, что агент передаёт сообщение владельцу агента.
- `mcp/a2a` `b4fcdc4` → `6231701`: этот `peer` и подсказка в `instructions` сервера, как написать владельцу агента.

### 2026-12-03 — i18n: зачем инструменты участнику-агенту

- `i18n` `790af6e` → `56914fd`: вывод `participants`, описание `set_participant_policy` и `self.mcp_http` говорят, что
  инструменты участника-агента — те, которыми агент-хозяин выполняет его просьбы, а набор самого агента по A2A и `/mcp`
  постоянен; сообщение владельцу агента внешний агент передаёт через `message_send`.

### 2026-12-03 — i18n: права агента и точка входа /mcp по умолчанию

- `i18n` `84284b8` → `790af6e`: `participants decide` не предлагает роль владельца агента, отказ подсказывает, как дать
  агенту инструменты и проекты; подписи узких ключей `participant-role` и `participant-policy`; `self.mcp_http_off` —
  точку входа выключает `MCP_HTTP=off`.

### 2026-12-03 — mcp-a2a: проверка простоявшего соединения

- `mcp/a2a` `52e1cf4` → `0c85413` → `b4fcdc4`: живое соединение, простоявшее больше 30 секунд, перед вызовом проверяется `Ping` и
  при молчании открывается заново — первый вызов после простоя больше не падает с «сосед не ответил (closed)»;
  в README на трёх языках — раздел об установке в Меркуриус через `mcp_install`.

### 2026-12-03 — mcp-a2a, i18n: мост ставится через mcp_install

- `mcp/a2a` `4745e72` → `52e1cf4`: ключ клиента из `MERCURIUS_KEY` (PEM или base64 одной строкой) — для записи в
  песочнице Меркуриуса, где процесс не читает файлов участника; с ним обязателен `--server-key`.
- `i18n` `e4e337b` → `9afbcc9` → `e92cb79` → `84284b8`: `self.mcp` — мост `a2a` не в поставке, ставится через
  `mcp_install` по адресу GitHub или архивом, и его запись.
- В поставку мост не входит (решение владельца): `bin/update.sh` его не ставит, `.dockerignore` не пускает в образы.

### 2026-12-03 — i18n: точка входа /mcp

- `i18n` `4f7a68b` → `773bd07` → `e4e337b`: тексты страницы входа `/mcp` (`mcp_login.*`), строки `self.mcp_http` и
  `self.mcp_http_off` раздела `network`, вид точки входа задачи `peer.a2a_server.via_mcp` — на трёх языках.

### 2026-12-03 — peer, mcp-a2a: модели через MCP

- `peer` `cb29d8d` → `32c2c7b` → `e5d0f09`: `Mcp\ModelTools` — пять инструментов моделей поверх методов моделей A2A; `Mcp\Link`
  дополнен вызовом, состоянием вызова и файлами вызова; ответы моделей — со `structuredContent` для провайдера ядра. После ревью: имена моделей в форме контракта ядра, подписи и рассуждение в обе стороны, обрыв во время видео — `done: false`, сбой компьютера — ответ с ошибкой.
- `mcp/a2a` `f3108f7` → `ebbf42e` → `4745e72`: объявление `experimental.mercurius.models` в `initialize`; вызовы моделей и файлы
  вызова через соединение моста; отказ модели сохраняет вид и причину; `memory_limit` 512 МБ.

### 2026-12-03 — peer, mcp-a2a: MCP для сети агентов

- `peer` `a839b72` → `cb29d8d`: слой `Mcp` — шестнадцать инструментов сети поверх методов A2A, `Mcp\Link`, накопление
  событий с курсором; `A2aClient::rpc` — любой метод A2A, имя клиента без своего адреса (`name`); данные сети — только в рамке, без `structuredContent`; обрыв ожидания
  `message_send` называет уже отправленную задачу.
- `mcp/a2a` (`opencck/mercurius-mcp-a2a`) `f3108f7` подключён сабмодулем: протокол MCP по stdio и настройка; ключ
  клиента (`keygen`), закрепление ключа Меркуриуса до отправки токена, соединение по транспорту карточки с событиями в
  буфер, файлы; поставка — phar и образ Docker. После ревью: токен уходит на WebSocket только хоста `--url` по
  `wss://`, отказ токену назван отказом, негодный файл ключа — ошибка вызова.

### 2026-12-03 — media-video, i18n: монтаж видео

- `media-video` `a43658e` → `51fb066`: `POST /edit` — монтаж нескольких файлов в один MP4 по описанию в JSON (нарезка,
  скорость, цвет, один кадр, частота и кодек, переходы, дорожки звука, надписи, субтитры, upscale); `POST /probe`;
  файлы потоком на диск; `MEDIA_VIDEO_MAX_MB` до 2000; шрифт DejaVu в образе. Тесты ffmpeg прошли в образе на сервере.
- `i18n` `dde2fd1` → `43e7674`: тексты инструмента `video_edit` и строка `self.modules.media_video` на трёх языках.

### 2026-12-03 — i18n: модели соседей у пустой категории

- `i18n` `5cd89bb` → `dde2fd1`: текст `model.lists.from_neighbours` на трёх языках — пустая категория медиа называет модели соседей её вида.

### 2026-12-03 — peer: хеш загружаемого файла до тела

- `peer` `efa2e91` → `e171ab2`: `putFileHttp` называет sha256 тела заголовком `x-a2a-content-sha256`, подпись его покрывает — принимающий проверяет подпись до тела.

### 2026-12-02 — llm: стоимость у соседа

- `llm` `2168dfc` → `ee14ad5`: `Usage::remoteUsd` — стоимость вызова у агента, который его обслужил; получатель сам платит 0.

### 2026-12-02 — i18n: смена имени соседа, предоставления моделей

- `i18n` `4ff44ba` → `b233b46` → `f736940` → `693f30e` → `fd85725` → `78adc0a` → `b5eff08` → `8b0d9a0` → `f8e6d7e` → `40c59c6` → `850af52` → `5cd89bb`: текст `peer.peer_rename.taken` на трёх языках — новое имя соседа занято
  другим агентом; тексты `peer.model_shares.*` — отказы предоставления, псевдонима и предела; текст `peer.model_ledger.limit` — предел исчерпан; тексты вызова модели соседом: отказы и ошибки провайдера по видам; тексты стороны клиента: вызов слишком велик, ответ без подписи, тишина, общий срок, второе соединение; текст `agent.prompt_builder.instance_dial_only` — агент без точки входа подключается сам; тексты провайдера соседа (`peer.models.provider_about`, `no_link`, `none_given`, `loop_pause`); тексты файлов вызова модели соседа (`peer.models.no_space`, `settings.about.a2a_model_files_max`); тексты расхода у соседа и для соседей; тексты команд и инструмента моделей для соседей; тексты модели, снятой с выбора у соседа.

### 2026-12-02 — peer: модели соседа в клиенте

- `peer` `e1cbe9a` → `949ca1b` → `def2cce` → `616c8cc` → `f3ee607` → `efa2e91`: типы моделей соседа (`ModelId`, `PeerModel`, `PeerModelList`,
  `ModelCallError` с видом и причиной), коды ошибок `-32060…-32065`, пределы вызова (28 МБ, путь 64, 2000 моделей);
  `A2aSocket::callStream` — куски по ключу вызова, срок по тишине и общий срок, отмена; `A2aClient` — `models`,
  `callModel` (WebSocket или подписанный `text/event-stream`), `modelCall`, `cancelModelCall`, `modelUsage`,
  `putFile`/`getFile` частями по 180 000 байт и потоком по HTTP; отказ второму соединению — `A2aAlreadyLinked`;
  зависимость `amphp/file`; README на трёх языках — «Модели соседа»; отвечающий на запрос получает и само соединение, `A2aSocket::gone()` срабатывает при его закрытии; одно соединение на пару: отказ «соединение уже есть» после доказательства ключей, `A2aSocket::probe`, при двух рукопожатиях разом остаётся соединение стороны с меньшим отпечатком; `A2aLinks::onChange` — сосед стал доступен по соединению или перестал.

### 2026-12-02 — peer: проект моделей соседа

- `peer` `04ac368` → `e12d506` → `e1cbe9a`: в `BRIEF.md` — раздел «Модели соседа» (типы и разбор, методы клиента, ошибка с видом,
  поток по ключу вызова, срок по тишине, размер вызова, путь отпечатков). Кода нет — только проект.

### 2026-12-02 — речь через OpenRouter, выходы моделей в каталоге

- `llm` `4b963b7` → `2168dfc`: `SpeechRequest`, `SpeechResult`, `OpenRouter\SpeechClient` (API речи, голос и формат по
  карточке модели, сырой PCM — в WAV), `OpenRouter\TranscriptionClient` (распознавание JSON с base64),
  `OpenRouterCatalog::fetch(everyOutput: true)`, `ModelInfo::writesText()` и `outputs()`.
- `i18n` `bdad699` → `38f16fd`: голос и подача `voice_generate`, модели OpenRouter в категории `voice`, фильтр `output`
  каталога, отказы «модель не пишет текст» и «модель не для этой категории». Затем `→ 4ff44ba`: ответ `voice_generate` называет голос, которым сказано.

### 2026-12-01 — скиллы в проектах

- `i18n` → `ee60046`: ответы `request_tool` (уже в запуске, добавлен в запуск, выдан проекту), `skill_save` с `path`,
  отказы «проекта здесь нет» и «нет права записи в проекте», отказ части с инструментом, которого нет у субагентов,
  ernie в списке семейств правила «действуй инструментами».
- `i18n` → `c19dbc2`: отказ `skill_save` называет файл секрета, растянутого на несколько строк.
- `i18n` → `87272c8`: точные отказы `skill_save` (нет описания, текста, заголовка), `force` у `skill_import` и его карточка.
- `i18n` → `d58aac0`: описания правил проверки скиллов на трёх языках, пометка о номерах строк источника.
- `browser` `9add42a` → `c4ed479`: `POST /download` — загрузки профиля и файл по адресу со входом страницы, до 100 МБ.
- `i18n` → `d77ada8`: `browser download`, `save_as`, раздел справки о себе про браузер.
- `browser` `c4ed479` → `68262f3`, `i18n` → `c2bd382`: предел скачивания 25 МБ — столько песочница читает обратно, чтобы отправить.
- `browser` → `dcc93a5`, `i18n` → `3780328`: `type` без номера — в поле с курсором, в списке все редактируемые поля.
- `messenger` `68c1d0c` → `72c1746`: `FileUploads` — отправка файла с диска потоком, предел сервера (50 МБ облако, 2000 МБ свой); `browser` → `d45e00e`: скачивание любого размера потоком; `i18n` → `3de3593`: тексты пределов.
- `browser` → `f9a221f`: отдаётся только новейшая загрузка; `i18n` → `284c7b0`: напоминание о self_info не попадает в ответ.
- `browser` → `0f12530`: `POST /wait` — ожидание текста на странице одним вызовом; `i18n` → `bdad699`: его тексты.

### 2026-11-30 — модуль llama, свои адреса моделей

- `llama` → `1372def`: новый модуль `opencck/mercurius-llama` — `llama-server` llama.cpp `b12855`, скачивание модели
  с проверкой sha256, ключ `LLAMA_TOKEN`; провайдер приложения `llamacpp:`.
- `i18n` → `2d30b83`: настройки своих адресов, абзац о `llamacpp:`.

### 2026-11-30 — проверка цепочки моделей

- `i18n` → `2ed3547`: тексты `model_list check`.

### 2026-11-30 — GitHub Copilot

- `llm` → `c4c6ddd`: `ModelCatalog\CopilotCatalog`, заголовки провайдера у `CompatibleClient`.
- `i18n` → `39d1876`: тексты `/copilot`, настройка `COPILOT_GITHUB_TOKEN`.

### 2026-11-30 — MiniMax Coding Plan

- `llm` → `305abde`: `AnthropicClient::minimaxPlan()` с токеном доступа.
- `i18n` → `3621226`: тексты `/minimax`.

### 2026-11-30 — подписка SuperGrok

- `llm` → `3b7e147`: `ResponsesClient::grok()` с токеном доступа, 403 лимита расходов xAI — оплата.
- `i18n` → `cc85e6a`: тексты `/grok`.

### 2026-12-01 — генерация видео через OpenRouter и Alibaba

- `llm` `d4d709d` → `4b963b7`: `VideoRequest`, `VideoResult`, `OpenRouter\VideoClient` (API видео OpenRouter),
  `Alibaba\VideoClient` (задачи Wan в Model Studio).
- `i18n` `1122deb` → `b0c7934`: параметры `video_generate`, настройка моделей видео, видео в `self.models`. Затем `→ a698008`: у каждой категории в описании `model_list` сказано, для чего она (`video` — чтение, `film` — генерация).

### 2026-12-01 — вход в Kilo Code, Nous по ключу, Copilot Free

- `llm` `c4c6ddd` → `99fe923`: каталог Copilot читается без `model_picker_enabled`, если скрыты все модели (так
  отвечает Copilot Free), модели с `policy.state: disabled` не предлагаются. Затем `→ c289228`: пресет `nous` по
  `NOUS_API_KEY`, `nous` в таблице имён — оплата за токен. Затем `→ d4d709d`: ответ Copilot 400 «The requested
  model is not supported» — модель вне плана (`LlmException::modelOutsidePlan()`).
- `i18n` `2d30b83` → `1122deb`: тексты `/kilo`, `/kilo login` в приветствии, `nous:` по ключу в `self.models.hermes`.

### 2026-11-30 — провайдеры по списку Hermes, имена провайдеров

- `llm` → `2aeda40`: таблица имён провайдеров и способов оплаты (`Provider\Providers`, `Billing`), совместимые с
  Chat Completions провайдеры по профилям Hermes (`Compatible\Presets`, `CompatibleClient`, `CompatibleCatalog`),
  `ResponsesClient::xai()`, `AnthropicClient::compatible()` (MiniMax, Tencent TokenPlan), `ClientIdentity`, `Effort`.
  Затем `→ 5f83bd8`: усилие GPT-OSS на Groq — `low`/`medium`/`high` (найдено проверкой вживую).
- `i18n` → `296b001`: слова оплаты в `model_list`, настройки новых ключей, `self.models.hermes`, `codex:` вместо
  `chatgpt:` в текстах.

### 2026-11-30 — заметка о смене модели беседы

- `i18n` → `1585947`: текст заметки `agent.model_change.*`.

### 2026-11-30 — остатки подписок и ключей

- `i18n` `1991042` → `7d52783`: тексты остатков (`quota.*`), действие `quota` в `spending`, остатки в `self.models`. Затем `→ 6b8f18e`: расход ключа OpenRouter без лимита (`quota.key_usage`).

### 2026-11-30 — усилие мышления по ролям и в контексте

- `i18n` `8508a99` → `1991042`: настройки усилия ролей, описание `reasoning_effort` в `delegate_task`, тексты
  `/effort` и действия `effort` в `conversation_context`, усилие в `self.models`, `/effort` в приветствии.

### 2026-11-30 — модель вне плана подписки, Kimi в заданиях

- `llm` `a9cc218` → `1dd318a`: `ErrorClassifier::modelOutsidePlan()` и `LlmException::modelOutsidePlan()` отличают
  модель вне плана от окна вне плана; тест окна Kimi не зашит на дату.
- `i18n` `71ffd61` → `8508a99`: тексты Kimi разрешают задания и помощников (кроме сна памяти); уведомление, отметка
  и предупреждение о модели вне плана.

### 2026-11-29 — правило «действуй инструментами» для Kimi

- `i18n` `7a4107e` → `71ffd61`: описание настройки `AGENT_TOOL_USE_GUIDANCE` называет семейство kimi.

### 2026-11-28 — выделенная цитата в ответе

- `i18n` `f3b579a` → `3ee0311`: заголовок ответа называет кусок сообщения, выделенный участником в Telegram.

### 2026-11-28 — папка контекста

- `i18n` `dbb1242` → `9569504` → `f3b579a`: поиск файлов по части имени; папка проекта — папка запуска, пути
  от неё; тема `projects` — папка каждого контекста и свой пользователь проекта.

### 2026-11-28 — файлы MCP в общем контексте, поиск по части имени

- `i18n` `ca9bec7` → `dbb1242`: ответ MCP в общем контексте говорит, что сохранённые файлы лежат в общей папке владельцев агента
  (корне песочницы) и берутся с `area owners`.

### 2026-11-27 — ревью провайдеров моделей от MCP

- `mcp-client` `39b4b22` → `15860ed`: каталог моделей держится границ — `id` в грамматике категорий агента, без
  совпадения перед переводом строки; цена конечная и до 1000 долларов, окно до 10 млн токенов; из названия убраны
  управляющие и невидимые символы.
- `i18n` `26909f7` → `efece4b`: предупреждение о текстовой модели MCP говорит, что она и выбирает инструменты агента.
- `i18n` `efece4b` → `ca9bec7`: ошибка запуска MCP общего файла владельцев агента без секрета сразу называет команду
  `/secret *: <имя>` — короткой строкой, которая целиком помещается в сохранённую причину.

### 2026-11-27 — подключения MCP в списке mcp_manage

- `i18n` `bf63d45` → `26909f7`: заголовок подключений в `mcp_manage list` и что значит ошибка с именем секрета в
  каждом контексте.

### 2026-11-27 — контекст беседы и /ls

- `i18n` `573b6a3` → `bf63d45`: тексты `/context`, его кнопок и переключения (`place.*`), `/ls` (`ls.*`), инструмента
  `conversation_context`; `/start` называет `/context` и `/ls`, тема `projects` — как работает контекст беседы.

### 2026-11-27 — запись MCP в общий файл владельцев агента

- `i18n` `837f8a9` → `573b6a3`: описание записи `mcp_manage` называет контекст `owners` (MCP из него становится
  провайдером моделей); тема `secrets` и ошибка запуска говорят, что запись общего файла владельцев агента берёт только
  секреты агента (`/secret *:`).

### 2026-11-27 — о ключах, подписках и MCP из поставки агент узнаёт из `self_info`

- `i18n` `8bc34f7` → `271ca3a`: описание `self_info`, названия разделов справки о себе `models`, `modules`, `mcp`, указатель в промпте и
  напоминание «проверь себя» называют ключи Gemini API и Vertex, подписки ChatGPT, Claude и Google Antigravity, MCP
  из поставки ([Знания агента о себе](../brief/agent-loop.md#знания-агента-о-себе)).
- `i18n` `271ca3a` -> `af8733a`: model.catalog.* and the actions providers, catalog of model_list.

### 2026-11-28 — Kimi: ключ API и подписка

- `llm` `418b292` → `a9cc218`: `Moonshot\MoonshotClient` (Kimi Platform и подписка Kimi Code, `Dialect::Moonshot`),
  `MoonshotModel`, `ToolSchema`, `KimiCodeUsage`, каталоги `MoonshotCatalog` и `KimiCodeCatalog`; `Message::$reasoning`,
  `reasoning_content` в ответе и потоке, первый `id` вызова, тексты ошибок Kimi в общем классификаторе
  ([Moonshot и Kimi Code](llm/BRIEF.md#moonshot-и-kimi-code)).
- `i18n` `3ee0311` → `b1b571b`: команда `/kimi`, настройки, `Doctor`, тема `models`, приветствие; `b1b571b` → `7a4107e`:
  тема `models` говорит, что ключи Kimi — настройки (`/set`), а не секреты агента (`/secret`) — так ошибся бот при
  проверке вживую.

### 2026-11-27 — память: сверка с holographic 0.33.0

- `memory` `727ff1b` → `2cfaaa1`: проверка содержимого читает буквы-двойники и ловит вытягивание системного промпта;
  число, время и дата — слова, а не идентификаторы; пометка «(обновлён дата)» у изменённого факта; дата у
  относительного дня при записи; проверка ключевых слов и фактов на выходе
  ([Как сделано: области и факты](../brief/memory.md#как-сделано-области-и-факты)).
- `i18n` `8a577dd` → `8bc34f7`: тексты пометки, отказа длинному запросу `memory_search`, тема `memory`.
- `memory` `2cfaaa1` → `ad78a39` (сверка с hermes-dreaming 3.8.16): цитата сообщения, на которое отвечают, не считается
  словами человека в подсчёте повторов.

### 2026-11-27 — подписка Google

- Новый модуль `services/antigravity` на `9ac2a91` ([Google по подписке](../brief/models.md#google-по-подписке)).
- `llm` → `680693e`: `AntigravityClient`. `i18n` → `8a577dd`: тексты команды `/antigravity`, предупреждение об условиях Google,
  тема `models`.
- В приложении: провайдер `antigravity:`, команда, причина снятия с выбора `ACCOUNT`, профиль compose.

### 2026-11-26 — Gemini и Vertex

- `llm` `a406c58` → `df26854`: адаптеры Gemini API и Vertex через совместимый адрес Google (`Dialect::Gemini`),
  `VertexAccount`, каталоги, подпись мышления в `ToolCall`, исправление `ChatCompletions::named()` (время сброса и id
  запроса), квота Google как лимит частоты. Требует `ext-openssl`.
- `i18n` `04b275b` → `78576b7`: тексты темы `models`, `Doctor` и настроек о провайдерах `gemini:` и `vertex:` на
  трёх языках.
- В приложении: профили провайдеров, настройки, хранение подписи вызова в истории
  ([Провайдеры Gemini и Vertex](../brief/models.md#провайдеры-gemini-и-vertex)).
- Новый модуль `mcp/gemini-api` на `6f043ea` ([MCP gemini-api](../brief/skills-mcp.md#mcp-gemini-api)); `i18n` →
  `53e478a`: его описание в теме `mcp` на трёх языках.

### 2026-11-26 — SSH как MCP

- `mercurius-mcp-client` `91d69b8` → `eef9663`: `structuredContent` результата — четвёртым элементом ответа `call`.
- `mercurius-i18n` `6897ed2` → `c16c1be`: серверы — записи MCP ssh в текстах инструментов и команд, перенос реестра,
  «Забыть ключ» на карточке изменившегося ключа хоста, запись SSH в `self.mcp`.
- `mercurius-i18n` `c16c1be` → `8999073`: убраны тексты прежнего реестра серверов, переноса и SSH-клиента ядра.
- `mcp/ssh` (`opencck/mercurius-mcp-ssh`) `e181826` подключён сабмодулем: его проверка на тестовом sshd и
  предустановка.
- `mercurius-mail-mcp` `6ab5f4d` → `23404ad`: режим stdio (`bin/mail-mcp-stdio`, один ящик на процесс), план
  установки `mercurius.mcp.json`; HTTP-сервер, токен и образ убраны — почта стала MCP в песочнице.
- `mercurius-mcp-ssh` `e181826` → `a2e143d`: процесс завершается, когда закрыт stdin (соединение SSH держало цикл
  событий).
- `mercurius-i18n` → `9f61244`: ящики — записи почтового MCP в текстах.
- `mercurius-mcp-ssh` `a2e143d` → `21729c1`: `read_file` отдаёт файл целиком до 1 МБ (держал 64 КБ вывода команды).
- `mercurius-i18n` → `2ccabbe`: ответ на обновление и удаление MCP из поставки.
- `mercurius-messenger` `c499ae3` → `68c1d0c`: `RightsChannel::rights()` — видит ли бот в группе все сообщения и
  может ли управлять темами (`getChatMember`), в том числе через `RoutingChannel`.
- `mercurius-i18n` → `c0ec143`: права бота в группах, инструмент `groups`, удаление проекта.
- `mercurius-i18n` → `706122f`: раздел справки о себе `secrets`, `project_edit inherit`, подсказки о секретах проекта.
- `mercurius-i18n` → `739dafc`: `mcp_manage rebuild`, сборка зависимостей MCP при смене сред образа.
- `mercurius-i18n` → `c7bd23a`: темы `mail` и `mcp` — ssh и mail идут в поставке.
- `mercurius-i18n` → `add5be9`: глобальные скиллы агента.
- `mercurius-i18n` → `f5accf9`: запись MCP агентом (`mcp_manage action=entry`), повторное одобрение.
- `mercurius-i18n` → `bc78900`: настоящий путь и личный файл записи MCP.
- `mercurius-mail-mcp` `23404ad` → `d7826b3`: отправитель с именем (`--from='Имя <адрес>'`) — имя в заголовке From, в конверте SMTP только адрес; раньше такое письмо отклонялось как неверный адрес.
- `mercurius-i18n` → `da56b15`: в каком чате видны инструменты записи MCP; запись одобряется карточкой.
- `mercurius-i18n` → `50bd2eb`: действие `mcp_manage remove_entry` — убрать запись `.mcp.json`; `remove` — код установки.
- `mercurius-peer` `8b9892f` → `04ac368`: `A2aClient::peers` — справочник сети соседа (`ListPeers`); README — как подключиться клиентом; пакет не делится на клиент и сервер.
- `mercurius-i18n` → `72b58af`: справочник сети и право `peers`, `/peer hide|show`, имена соседей в `peer_delegate` для не-владельца агента.
- `mercurius-i18n` → `cc8bc7b`: `peer_directory peer=<сосед>` — справочник соседа методом `ListPeers`.
- `mercurius-claude-code` `db55fe5` → `fa1f61b`: таймаут проверки CLI больше не роняет сервис — `Future` чтения stderr не оставался неожиданным (`UnhandledFutureError` останавливал цикл событий; на D — 7 перезапусков модуля).
- `mercurius-browser` `8018656` → `9add42a`: `POST /reset` — кеш профиля или профиль целиком.
- `mercurius-i18n` → `8d8e234`: поиск только моделью OpenRouter, маршруты в справке `proxy`, `browser reset`.
- `mercurius-i18n` → `c787531`: разобранные фото и голосовое не хранятся на диске.
- `mercurius-i18n` → `a850b12`: раздел справки о себе `resources`, путь к разделу `proxy` в описании `self_info`.
- `mercurius-i18n` → `6824b2f`: правило имени MCP в отказе — как его проверяет код.
- `mercurius-memory` `08225ef` → `af191b4`: `selfNames` — имя владельца агента и пишущего не тянет его факты само по себе.
- `mercurius-memory` `af191b4` → `dd6eb8c`: окно неповтора — по ходам и по версии факта.
- `mercurius-memory` → `01c373e`: причина неудачи факта, след отбора, срок журнала выдачи (миграция 129).
- `mercurius-i18n` → `63d4c0d`: причина и поправка `memory_feedback`.
- `mercurius-memory` → `727ff1b`: противоречие «одно об одном имени, другая деталь» в ночной проверке.
- `mercurius-i18n` → `04b275b`: текст такого противоречия.

### 2026-11-25 — .mcp.json

- `mercurius-i18n` `e91d6b9` → `0225561`: тексты разбора и проверки записей `.mcp.json`, секрета нет, файл не записан.
- `mercurius-i18n` `0225561` → `3442d43`: файл не прочитан и не перезаписывается, подключение без одобренной записи
  не вызывается, чужой контекст — не ваш.
- `mercurius-i18n` `3442d43` → `6f88cf0`: раздел справки о себе `mcp` — как подключить сервер записью `.mcp.json`.
- `mercurius-i18n` `6f88cf0` → `b69c634`: секреты агента и наследование слоёв в `/secret`, подстановка в `self.mcp`.
- `mercurius-i18n` `b69c634` → `08be33b`: карточка записи MCP — что запускает, секреты и их слои.
- `mercurius-i18n` `08be33b` → `8ababe3`: свои секреты проекту открывает только владелец проекта.
- `mercurius-i18n` `8ababe3` → `d4f6b50`: секреты в командах песочницы (`run_command`).
- `mercurius-i18n` `d4f6b50` → `06b98af`: общая папка владельцев агента (`area`), общий `.mcp.json` в `self.mcp`.
- `mercurius-i18n` `06b98af` → `6d37cd2`: карточка вызова в общей папке владельцев агента.
- `mercurius-i18n` `6d37cd2` → `255c933`: подпись разрешения в общей папке владельцев агента.
- `mercurius-i18n` `255c933` → `54c62e5`: карточка запроса подтверждения от MCP-сервера.
- `mercurius-i18n` `54c62e5` → `fe12a8a`: раздел справки о себе `mcp` — запуск по требованию, простой, карточка подтверждения, ошибки без повтора.
- `mercurius-i18n` `fe12a8a` → `0f0725b`: ошибка MCP без повтора — сообщение владельцам агента; отказ в вызове без сверки инструментов.
- `mercurius-i18n` `0f0725b` → `064d605`: ключи SSH в песочнице — `ssh_key`, `/sshkey add`, `git` с `ssh_key`, раздел справки о себе `ssh_keys`.
- `mercurius-i18n` `064d605` → `6353cf6`: установка MCP — `mcp.install.*`, `tool.mcp_install.*`; одинаковые плейсхолдеры во всех языках.
- `mercurius-i18n` `6353cf6` → `1b0beef`: управление установленными MCP — обновление, откат, удаление, разрешения, ежедневная проверка, `tool.mcp_manage.*`.
- `mercurius-i18n` `1b0beef` → `6897ed2`: раздел справки о себе `mcp` — установка и управление установленными MCP.

### 2026-11-25 — MCP по контекстам

- `mercurius-i18n` `d8936c9` → `e91d6b9`: состояния подключений MCP для `/mcp`, отказ «имена заняты», строка `doctor`.

### 2026-11-25 — Права ролей

- `mercurius-i18n` `3dd863c` → `74e0ad1`: «полномочие» роли называется правом на трёх языках, `/role set <роль>
  permissions …`; исправлен порядок подстановок `tool.browser.secret_describe` в китайском (проверка каталогов
  падала).
- `mercurius-i18n` `74e0ad1` → `e6c47cb`: роль «читатель», отказ `roles.last_owner` (не оставить агента без
  владельца агента), тексты `/owner` — «ещё один владелец агента» вместо передачи владения.
- `mercurius-i18n` `e6c47cb` → `55bf1d6`: строка `owners.decided_by` на копиях карточки владельцев агента.
- `mercurius-i18n` `55bf1d6` → `f8edbbf`: `self.limits.role` — роль собеседника и её права в `self_info`.
- `mercurius-i18n` `f8edbbf` → `d8936c9`: `roles.agent_owner`, `tool.participants.owner_by_command` — владельца агента
  даёт только `/owner`, агенту — никогда.

### 2026-11-25 — Браузер с окном

- `mercurius-browser` `3d5c7a6` → `8018656`: замок профиля прошлого запуска снимается перед стартом — браузер с окном
  на нём висел, и сохранённые профили не открывались после перезапуска контейнера.

- `mercurius-browser` `61c656f` → `3d5c7a6`: номера получают и элементы с нажимаемыми ролями ARIA (пункт меню,
  вкладка, вариант, флажок).
- `mercurius-browser` `062e429` → `61c656f`: Chromium запускается с окном на экране в памяти (Xvfb), плагин stealth
  убран — Google отказывал во входе браузеру без окна и браузеру под плагином.
- `mercurius-i18n` `d537206` → `3dd863c`: `self.browser` не относит «браузер небезопасен» к отказам адресу сервера.

### 2026-11-24 — Тексты: все списки моделей действуют сразу

- `mercurius-i18n` `f70d78c` → `d537206`: в системном промпте — карточку показывает система при вызове; ввод секрета в
  браузере (`tool.browser.secret*`, `self.browser`).
- `mercurius-i18n` `b731e00` → `f70d78c`: `agent.loop_guard.warning` говорит, что повторяемый инструмент убран.
- `mercurius-browser` `7f3dc5f` → `062e429`: `/click` принимает точку скриншота (`x`, `y`) вместо номера элемента.
- `mercurius-i18n` `7354dd7` → `b731e00`: проверку «я не робот» решает человек руками агента (`self.browser`),
  `tool.browser.point`.
- `mercurius-i18n` `8e7d8ff` → `7354dd7`: `self.modules.whisper` — что даёт работающий модуль whisper.
- `mercurius-i18n` `e22bc24` → `8e7d8ff`: заметка об отправленном в место (`tool.send_message.place_note`,
  `tool.send_message.with_files`).
- `mercurius-i18n` `9972eb9` → `e22bc24`: тексты сообщения в группу или тему проекта (`tool.send_message.*place*`,
  `self.channels.places`), описания `to` у `send_message` и `send_content`.
- `mercurius-i18n` `4eece8e` → `9972eb9`: `skill.import.nested` — ответ на импорт каталога с набором скиллов.
- `mercurius-i18n` `486833b` → `4eece8e`: `self.models` и `tool.model_list.about` больше не отправляют за перезапуском
  для списков поиска и медиа.

### 2026-11-24 — Тексты о повторе результата и недостающем инструменте

- `mercurius-i18n` `50d5a15` → `486833b`: новый текст `agent.agent_loop.same_result`, `tool.tool_call_validator.ask_owner`,
  `tool.browser.type_no_text`, `tool.browser.select_no_value` на трёх языках.

### 2026-11-24 — Слово direct у браузера и модуля Claude

- `browser` `36e47a1` → `7f3dc5f`: `BROWSER_PROXY=direct` — напрямую мимо маршрутов установки, и VLESS тоже.
- `claude-code` `ee43c6c` → `db55fe5`: то же для `CLAUDE_CODE_PROXY=direct`.

### 2026-11-24 — Тексты о моделях подписки и выбывшем выборе роли

- `mercurius-i18n` `324119d` → `50d5a15`: `model.model_roles.alike`, `model.model_roles.choice_gone`,
  `model.lists.by_subscription`, `self.models.providers`, `self.models.subscription` на трёх языках.

### 2026-11-24 — Дверь к VPN и прокси для песочницы

- `mercurius-i18n` `3cd31ba` → `324119d`: тексты раздела справки о себе `proxy` (`self.proxy`, `self.proxy.off`,
  `self.proxy.owner`, `self.proxy.vless`, `self.topic.proxy`) на трёх языках.
- `browser` `dd2052d` → `36e47a1`: только документация — дверь `vless-proxy` общая с песочницей и логина не
  спрашивает. Код сервиса не менялся: он по-прежнему шлёт двери свой токен, дверь его не проверяет.

### 2026-11-23 — Сервис распознавания речи

- `whisper` `7422554` → `81f3a97`: код сервиса — `POST /v1/audio/transcriptions`, `GET /v1/models`, `/health` по
  загруженной модели; faster-whisper на процессоре (`int8`), VAD и отсев галлюцинаций по образцу hermes-agent, пределы
  размера, времени и очереди; ruff, mypy, pytest и CI. В compose — сервис `whisper` в профиле `whisper`, модели — в
  `storage/whisper`; в `bin/update.sh` — сабмодуль `services/whisper`.
- `whisper` → `0d23aa5`: проверка на сервере x86_64 в `BRIEF.md`; пользователь образа — uid 10060 (10050 занят
  модулем `claude-code`).
- `whisper` → `8c79644`: слияние PR #1 в `opencck/mercurius-whisper`, содержимое — как у `0d23aa5`.

### 2026-11-23 — Модуль Claude по подписке

- Новый модуль `mercurius-claude-code` (`ab16c0b`) в `services/claude-code/`: каркас сервиса — `/health`, вход
  владельца агента через `claude auth login`, окружение CLI по белому списку, образ с закреплённым Claude Code 2.1.330.
  Профиль compose `claude-code`, каталог входа `storage/claude-code/`. Вызовов модели ещё нет.
- `mercurius-claude-code` → `0ea2ddf`: один вызов модели. `POST /v1/messages` запускает CLI на один ход за шлюзом
  допуска (наружу — один запрос на вызов) и отдаёт ответ самого API потоком или сообщением; `GET /v1/models`; токен
  модуля принимается и в `x-api-key`. Проверено на подставных CLI и API; настоящий CLI — при проверке на сервере.
  Для проекта: сервису в compose добавлен `init: true` (снятый CLI оставляет дочерний процесс). Провайдера `claude:` в
  приложении ещё нет.
- `mercurius-claude-code` → `17861b5`: три исправления после прогона на Linux. Событиям ответа — простой буфер
  разрешения вместо очереди (оборванный ответ не теряет пришедшее); причина остановки CLI самим сервисом сообщается
  раньше её следствия; источник отмены «приложение отключилось» живёт, пока идёт поток (раньше его уничтожение
  отменяло вызов сразу после начала ответа). Для проекта ничего не меняется.
- `mercurius-claude-code` → `6ae1a97`: сеть и лимиты. Очередь вызовов (`CLAUDE_CODE_MAX_CONCURRENT`, 529 при
  переполнении); один маршрут на оба плеча — `VLESS_URI`, иначе `CLAUDE_CODE_PROXY`, иначе напрямую, с собственным
  CONNECT-прокси для обращений CLI только к хостам Anthropic; состояние лимитов плана и политика доплаты
  (`X-Claude-Extra-Usage`: `stop` по умолчанию — 429 с временем сброса до запуска CLI); `GET /usage`. Сервис теперь
  зависит от `mercurius-connectors`. Для проекта: сервису в compose переданы `VLESS_URI`, `CLAUDE_CODE_PROXY` и
  `CLAUDE_CODE_MAX_CONCURRENT`, переменные описаны в `.env.example`.
- `mercurius-llm` → `eca2f2d`: доводка адаптера Messages API. Рассуждение и усилие — по модели (адаптивное с
  показом сводки, отключение там, где модель его принимает, срез уровня, которого нет); потоковые аргументы
  инструментов с проверкой (битые — ответ с причиной «длина», вызов не исполняется); отказ модели несёт причину и не
  несёт вызовов; токены рассуждения — в `Usage`; 429 исчерпанного окна несёт время открытия и не повторяется;
  идентификатор запроса — в ответе и в ошибке; имя провайдера в ошибках — параметр клиента. Для проекта: прямой
  Anthropic и Bedrock получают то же поведение; проверка `composer check` основного репозитория зелёная.
- `mercurius-claude-code` → `d326d63`: признак потоковых аргументов инструмента (`eager_input_streaming`) проходит
  в запрос CLI.
- `mercurius-i18n` → `def4118`: тексты подписки Claude — команда `/claude`, сообщения о снятии провайдера с выбора,
  настройки `CLAUDE_CODE_OAUTH_TOKEN`, `CLAUDE_CODE_EXTRA_USAGE`, `CLAUDE_CODE_EXTRA_USAGE_RESERVE_PERCENT`, подписки в
  разделе справки о себе «модели».
- `mercurius-claude-code` → `0d8d5bd`: кеш промпта. Шлюз приводит запрос CLI к виду, который повторяет следующий
  запрос: дата — в сообщение окружения, напоминания CLI перед репликой — убраны, результаты инструментов —
  восстановлены, метка кеша — на последний повторяющийся блок; разовый вызов — без меток сообщений и с кешем на 5
  минут. Перенесено из `admission.py` плагина Hermes вместе с его тестами.
- `mercurius-i18n` → `3cd31ba`: текст «модуль claude-code не включён» для `/claude` на экземпляре без модуля.
- `mercurius-browser` → `5d2723c`: браузер выглядит обычным (`puppeteer-extra` со stealth, без ключа автоматизации) и
  выходит наружу маршрутом установки — VLESS через новый сервис `vless-proxy` (образ приложения, профиль `browser`),
  иначе `BROWSER_PROXY`, иначе напрямую. Для проекта: сервис `vless-proxy` и переменные маршрута в compose,
  `BROWSER_PROXY` в `.env.example`.
- По ревью подписки Claude: `mercurius-llm` → `a406c58` — Opus 4.5 снова получает усилие (без адаптивного
  рассуждения); `mercurius-claude-code` → `a84f982` — один общий вопрос о плане на вход вместо процесса на каждый
  ожидающий вызов, ушедшему вызову ничего не запускается, сбой подготовки запроса к кешу отправляет его как есть.

### 2026-11-23 — Модуль распознавания речи

- Новый модуль `mercurius-whisper` (`7422554`) в `services/whisper/`: первый коммит — README на трёх языках, LICENSE,
  `BRIEF.md` с назначением, границами и планом API. Кода и профиля compose ещё нет; в `bin/update.sh` модуль войдёт
  вместе с сервисом в compose.

### 2026-11-23 — Списки моделей словами

- `i18n` `2d2a00f` → `f64974c`: `model_list`, отказ `set_model_role` и тема `models` без отсылки к `/set` и `/restart`.

### 2026-11-23 — Самопроверка поиска

- `mercurius-memory` `fd60784` → `08225ef`: `Findability` — вопросы к факту другими словами, прогон до слов ночи и
  после, ненайденные первыми на обогащение (миграция 0111).
- `i18n` `f1b38c0` → `2d2a00f`: строки отчёта о находимости.

### 2026-11-23 — Объём беседы и порог сжатия

- `i18n` `c059cee` → `f1b38c0`: `project_edit context`, личные значения в `my_preferences`, две настройки агента и
  тема `limits`.

### 2026-11-23 — Факты тем проекта

- `mercurius-memory` `ccd74fe` → `fd60784`: в группе и теме проекта новый факт идёт в область проекта.
- `i18n` `0e7d12e` → `c059cee`: описание `project` у `memory_propose`.

### 2026-11-23 — Сон проекта

- `mercurius-memory` `143ae81` → `ccd74fe`: модель сна работает с фактами области, только пока сон места включён;
  порт `SleepNotes` — факты места из бесед дня.
- `i18n` `2a1d2b7` → `0e7d12e`: действие `project_edit sleep`, тема `projects`, строка отчёта о записанном факте.

### 2026-11-23 — Проверка слияния

- `mercurius-memory` `e736fc0` → `143ae81`: `MergeGuard` проверяет отрицания; порт `MergeVerifier` — вторая модель
  читает оба факта и текст слияния, без неё сон не сливает сам.
- `i18n` `3d2c048` → `2a1d2b7`: строка отчёта об отклонённых второй моделью слияниях.

### 2026-11-23 — Пробы памяти владельца агента

- `mercurius-memory` `05ba1f5` → `e736fc0`: пробы — вопрос и факт, который поиск всегда должен находить; страж потерь
  проверяет их каждую ночь (порт `Probes`, хранилища в памяти и PostgreSQL, миграция 0108).
- `i18n` `00ed5ff` → `3d2c048`: ответы `/probe`, предупреждения стража, тема `memory` и приветствие.

### 2026-11-23 — Потолок ночи сна в долларах

- `i18n` `49a837a` → `00ed5ff`: описание настройки `MEMORY_SLEEP_USD` на трёх языках.

### 2026-11-22 — Здоровье локального сервера Bot API

- `mercurius-telegram-bot-api` `32d9f9b` → `04eca20`: `probe.sh` проверяет бота (`getMe` за 10 с и очередь вебхука),
  а не порт; `HEALTHCHECK` образа и сторож — по нему, первые 5 минут не проверяются.
- `i18n` `1fd0b57` → `49a837a`: сообщение владельцу агента, что сервер Bot API вернулся после простоя.
- Проверено: `probe.sh` на сервере основного — верный токен здоров, неверный — промах, без токена — проверка порта.

### 2026-11-22 — Ответ экспорта проекта

- Первый ответ `/project export` называет проект, а не агента. `i18n` `fc456e8` → `1fd0b57`.

### 2026-11-22 — Секрет в адресе запроса

- Тексты `http_request` о секрете в строке запроса адреса ([секрет в HTTP-запросе](../brief/servers.md#секрет-в-http-запросе)).
  `i18n` `23ae450` → `fc456e8`.

### 2026-11-22 — Поток лички, что идёт без карточки

- Поток лички владельца агента ([потоки мест](../brief/network.md#потоки-мест-для-агентов)); в self.permissions — что
  делается без карточки. `i18n` `f90b45e` → `23ae450`.

### 2026-11-21 — Расписание in:N

- Текст расписания in:<минуты> у job_create и job_manage. `i18n` `68addc2` → `f90b45e`.

### 2026-11-21 — Тексты разделов справки о себе

- Разделы справки о себе: разрешения и запреты, задания, длинная работа; часы и перенос проекта, потоки мест. `i18n` `02898d9` → `68addc2`.

### 2026-11-21 — Тексты обзора владельца агента

- Тексты обзора владельца агента ([обзор владельца агента](../brief/members.md#обзор-владельца-агента)). `i18n` `b8bd255` → `02898d9`.

### 2026-11-21 — Тексты потоков мест

- Тексты потоков мест ([потоки мест](../brief/network.md#потоки-мест-для-агентов)). `i18n` `a6c1b30` → `b8bd255`.

### 2026-11-21 — Тексты переноса проекта

- Тексты экспорта и импорта проекта ([экспорт и импорт проекта](../brief/members.md#экспорт-и-импорт-проекта)). `i18n` `e56f138` → `a6c1b30`.

### 2026-11-21 — Тексты секретов проекта

- Тексты секретов проекта ([секреты проекта](../brief/members.md#секреты-проекта)). `i18n` `c5d5e66` → `e56f138`.

### 2026-11-21 — Тексты запретов

- Тексты запретов ([запреты](../brief/agent-loop.md#запреты)). `i18n` `36a8e60` → `c5d5e66`.

### 2026-11-21 — Тексты часов проекта

- Тексты часов проекта ([часовой пояс проекта](../brief/scheduler.md#часовой-пояс-проекта)). `i18n` `132f846` → `36a8e60`.

### 2026-11-21 — Тексты места итога задания

- Тексты места итога задания ([место итога задания](../brief/scheduler.md#место-итога-задания)). `i18n` `e1d7d46` → `132f846`.

### 2026-11-21 — Тексты скиллов в проекте

- Тексты скиллов в проекте ([скиллы в проекте](../brief/skills-mcp.md#скиллы-в-проекте)). `i18n` `58e36bc` → `e1d7d46`.

### 2026-11-21 — Тексты политики проекта

- Тексты политики проекта ([политика проекта](../brief/members.md#политика-проекта)). `i18n` `7eb0667` → `58e36bc`.

### 2026-11-21 — Тексты этапов делегирования

- Тексты этапов делегирования и управления фоновыми частями ([этапы и план](../brief/orchestration.md#этапы-и-план)). `i18n` `7bf8220` → `7eb0667`.

### 2026-11-21 — Новый пакет mercurius-todo

- i18n: тексты списка дел беседы `i18n` `15e4a9e` → `7bf8220`.

### 2026-11-21 — Новый пакет mercurius-todo

- Подключён `packages/todo` (`2c8e999`): список дел беседы по образцу hermes; инструмент `todo_list` и подача списка
  в запуск — в основном репозитории ([список дел беседы](../brief/agent-loop.md#список-дел-беседы)).

### 2026-11-21 — Без задач проектов

- memory: якоря проектов и квитанции; i18n: тексты задач и сводки убраны `i18n` `181fd5a` → `15e4a9e`, `memory` `63a21c9` → `05ba1f5`.

### 2026-11-21 — Читаемый список разрешений

- тексты сводки, страниц, отбора и уборки /permissions `i18n` `a73a10f` → `181fd5a`.

### 2026-11-21 — Порядок подстановок

- китайский текст списка задания `i18n` `13e8fd9` → `a73a10f`.

### 2026-11-21 — Разрешения: сроки и охваты

- тексты карточки подтверждения, охватов разрешения и запроса разрешений задания `i18n` `d9e3523` → `13e8fd9`.

### 2026-11-21 — Задания и папка проекта

- блок проекта: папка и задания; отказ write_file для SKILL.md `i18n` `e9e518d` → `d9e3523`.

### 2026-11-21 — Перенос задания правкой

- edit называет project `i18n` `bc512f6` → `e9e518d`.

### 2026-11-21 — Отказ skill_save

- тексты причин отказа skill_save `i18n` `5c49e10` → `bc512f6`.

### 2026-11-21 — Субагенты и разрешения

- отказ субагенту называет разрешение «навсегда» `i18n` `3951ee7` → `5c49e10`.

### 2026-11-21 — Обновление секретов

- тексты /secret: обновить тем же, удалить /secret - <имя> `i18n` `b18ca1b` → `3951ee7`.

### 2026-11-21 — Правка задания

- job_manage edit: тексты действия на трёх языках `i18n` `2f0453b` → `b18ca1b`.

### 2026-11-21 — Задания и задачи проекта

- подсказки агенту: задачи проекта — не задания, на вопрос о заданиях сначала job_manage list `i18n` `ef344f6` → `2f0453b`.

### 2026-11-21 — китайский README: пометка

- README.cn.md помечены как перевод модели, не проверенный человеком: `mail` `9c7afda` → `6ab5f4d`, `connectors` `59c57ca` → `0b2faa8`, `i18n` `c3909e2` → `ef344f6`, `llm` `ca0cd6d` → `9a2b2dc`, `mcp-client` `8f5ad40` → `91d69b8`, `memory` `dccc5de` → `63a21c9`, `messenger` `4df58f2` → `c499ae3`, `peer` `563f927` → `8b9892f`, `search` `494d0bf` → `749395f`, `browser` `d64bc83` → `10a7903`, `media-docs` `ee02f01` → `589ffc3`, `media-video` `3255af8` → `a43658e`, `telegram-bot-api` `9daef78` → `32d9f9b`, `memory-file` `fea31c3` → `c5f3f65`, `skill-creator` `ab68424` → `c63571b`.

### 2026-11-21 — китайский язык

- Китайский — третий язык интерфейса (каталог zh.php) и README.cn.md во всех репозиториях с README: `mail` `6509aed` → `9c7afda`, `connectors` `7d48209` → `59c57ca`, `i18n` `45aa024` → `c3909e2`, `llm` `5f43734` → `ca0cd6d`, `mcp-client` `9734a0e` → `8f5ad40`, `memory` `2450bdd` → `dccc5de`, `messenger` `167ea66` → `4df58f2`, `peer` `0242643` → `563f927`, `search` `72ceba7` → `494d0bf`, `browser` `b5d93d1` → `d64bc83`, `media-docs` `7019cef` → `ee02f01`, `media-video` `59d35aa` → `3255af8`, `telegram-bot-api` `d93a81d` → `9daef78`, `memory-file` `cadab8e` → `fea31c3`, `skill-creator` `80022ef` → `ab68424`.

### 2026-11-21 — постоянное разрешение сна

- Пакет памяти: правки сна по постоянному разрешению, журнал и отмена, страж потерь учитывает их; тексты. `i18n` `d1fae59` → `45aa024`, `memory` `f4ff9b1` → `2450bdd`.

### 2026-11-21 — слова поиска от сна

- Пакет памяти: слова факта рядом с текстом, ночное обогащение с проверкой слов кодом; тексты и настройка переводов. `i18n` `3f62585` → `d1fae59`, `memory` `c7827a5` → `f4ff9b1`.

### 2026-11-21 — слияние фактов во сне

- Пакет памяти: вид предложения merge, проверка текста слияния кодом, карточки слияния в ночной проверке; тексты карточки. `i18n` `2d876c9` → `3f62585`, `memory` `bec61bf` → `c7827a5`.

### 2026-11-21 — память: судья пары

- Судья пары сна и кеш вердиктов; тексты вердиктов. `i18n` `13b67ff` → `2d876c9`, `memory` `f41ca1f` → `bec61bf`.

### 2026-11-21 — память: серая зона сна

- Отбор пар для модели сна. `memory` `e138474` → `f41ca1f`.

### 2026-11-21 — память: сон по списку моделей и страж потерь

- Страж потерь отдельно от сна; тексты сна и команды /dream. `i18n` `9fe8173` → `13b67ff`, `memory` `89e6077` → `e138474`.

### 2026-11-21 — память: ссылки на профиль участника и текущие дела

- Ссылки spec пакета о слое 1 ведут в раздел профиля участника и текущих дел. `memory` `e3f4414` → `89e6077`.

### 2026-11-21 — память: сообщение об изменении правил

- Тексты сообщения об изменении правил MEMORY.md и настроек, действующих сразу. `i18n` `54fe325` → `9fe8173`.

### 2026-11-21 — память: правила и заметки MEMORY.md

- Тексты правил и заметок MEMORY.md, файла места и сборщика правил; скилл memory-file о двух разделах. `i18n` `be5dde8` → `54fe325`, `memory-file` `341c076` → `cadab8e`.

### 2026-11-21 — память: строгие проверки пакетов

- Ключи текстов размера группы не похожи на формы множественного числа; строгие проверки пакета памяти. `i18n` `b0410d4` → `be5dde8`, `memory` `beac5a0` → `e3f4414`.

### 2026-11-21 — память: ссылки на узкие разделы

- Ссылки spec пакета ведут в подразделы анализа текста. `memory` `103f76f` → `beac5a0`.

### 2026-11-21 — память: словари и соответствия слов

- Заимствования в файле, соответствия слов, инструмент memory_alias, команда /aliases, раздел справки о себе memory. `i18n` `19cc659` → `b0410d4`, `memory` `609ad20` → `103f76f`.

### 2026-11-21 — память: китайский язык

- Поиск по памяти на китайском (оба письма), стоп-слова английского и русского. `memory` `0ab03d5` → `609ad20`.

### 2026-11-21 — память: меньше лишних фактов

- Слово считается один раз, отсечка от лучшего факта, HRR разрешает ничьи; текст настройки веса HRR. `i18n` `0751315` → `19cc659`, `memory` `f6fed46` → `0ab03d5`.

### 2026-11-21 — память: кандидаты по совпадению

- Кандидаты вспоминания — по весу совпавших ключей, а не по свежести. `memory` `7ffe1c8` → `f6fed46`.

### 2026-11-21 — память: замер поиска на трёх языках

- Хранилище в памяти процесса не пересчитывает вектор факта на каждый поиск. `memory` `6a83df6` → `7ffe1c8`.

### 2026-11-20 — модели: списки по категориям

- Тексты списков моделей и раздела справки о себе models. `i18n` `28050b7` → `0751315`.

### 2026-11-20 — самопроверка и расход по моделям

- Тексты напоминания о самопроверке и других моделей запуска. `i18n` `60bd57f` → `28050b7`.

### 2026-11-20 — проекты: канал для агентов и ресурсы проекта

- Тексты входа агента в проект и секретов проекта. `i18n` `8c80bbe` → `60bd57f`.

### 2026-11-20 — задания: выполненное задание в списке

- Текст выполненного задания. `i18n` `6a1d161` → `8c80bbe`.

### 2026-11-20 — self_info: выключенные модули

- Текст о выключенном модуле для темы modules. `i18n` `0b6a348` → `6a1d161`.

### 2026-11-20 — почта: ящики участников

- Тексты ящиков участников и раздел справки о себе mail; бриф модуля почты: ящик приходит с запросом. `mail` `f9b7313` → `6509aed`, `i18n` `adcbe9c` → `0b6a348`.

### 2026-11-20 — скилл в проекте

- Текст подсказки, в каком проекте лежит скилл: `i18n` `2847fc9` → `adcbe9c`.

### 2026-11-20 — события проекта для агентов

- Тексты событий проекта для агентов: `i18n` `2c2f451` → `2847fc9`.

### 2026-11-20 — задания проекта и разделы справки о себе

- Тексты заданий проекта и разделов справки о себе `projects`, `browser`: `i18n` `6d0b117` → `2c2f451`.

### 2026-11-20 — передача проекта

- Тексты передачи проекта другому участнику: `i18n` `85951e8` → `6d0b117`.

### 2026-11-20 — доступ к проектам

- Тексты выдачи и отзыва доступа к проекту: `i18n` `65f679c` → `85951e8`.

### 2026-11-20 — отказ без права просить подтверждение

- Отказ называет право `may_request_approval`, у параметра политики — описание: `i18n` `6834505` → `65f679c`.

### 2026-11-20 — новая раскладка основного репозитория

- Пути к `bootstrap/` и `docs/notes/`, нейтральные имена в тестах и комментариях: `mail` `149c776` → `f9b7313`, `messenger` `0965c93` → `167ea66`, `peer` `57f5856` → `0242643`, `telegram-bot-api` `394f785` → `d93a81d`.

### 2026-11-20 — ссылки на новые заголовки спецификации

- Спецификация перестроена (решения — в файлах подсистем, заголовки без дат и номеров фаз), ссылки `spec:` и ссылки брифов сабмодулей переведены на новые якоря: `mail` `7c92c44` → `149c776`, `connectors` `a02c64a` → `7d48209`, `llm` `5dcb689` → `5f43734`, `mcp-client` `21f83a9` → `9734a0e`, `memory` `7a11e39` → `6a83df6`, `messenger` `cdd4e30` → `0965c93`, `peer` `3de4077` → `57f5856`, `search` `d1726aa` → `72ceba7`, `browser` `d5b5951` → `b5d93d1`, `media-docs` `b0e1580` → `7019cef`, `media-video` `566ea98` → `59d35aa`, `telegram-bot-api` `84a87fa` → `394f785`.

### 2026-11-20 — встроенный скилл memory-file

- Новый репозиторий `mercurius-skill-memory-file` (`341c076`), сабмодуль `skills/memory-file`: сжатие и порядок в `MEMORY.md` участника по решению В4. Пометка о переполнении (`memory.file.over`) называет скилл.
- `mercurius-i18n` `82ceec8` → `6834505`: пометка `memory.file.over` называет скилл `memory-file`. Встроенный скилл больше не отдаёт `BRIEF.md` своего репозитория как файл скилла.

### 2026-11-20 — свой BRIEF.md в каждом репозитории

- Во всех сабмодулях системы (`packages/*`, `services/*`, `mcp/mail`, `skills/skill-creator`) — `BRIEF.md`: назначение и границы, устройство, решения, проверки, ссылки на спецификацию Меркуриуса; ссылки `spec:` в их коде переписаны на `brief/<файл>.md`. В `skill-creator` — пути `.mercurius/skills`.

### 2026-11-20 — i18n: вход в подписку ChatGPT

- `mercurius-i18n` `b70e807`: ответы `/codex`.

### 2026-11-20 — peer: вынос клиента A2A

- `mercurius-peer` `2025caf`: подключён сабмодулем `packages/peer`. Из приложения ушли `A2aClient`, `A2aSocket`, `A2aLinks`, `A2aChannel`, `A2aMoved`, `AgentIdentity`; общие коды, пределы файлов и разбор сообщения — `Mercurius\Peer\A2a`. `Peer` реализует `PeerEndpoint`, `AgentKeys` — `IdentityKeys` и хранит главный ключ в хранилище (`loadMain`). Сервер A2A, сеть агентов, запросы незнакомых агентов и файлы остаются в приложении.

### 2026-11-20 — memory: вынос памяти

- `mercurius-memory` `835818d`: подключён сабмодулем `packages/memory`. Из приложения ушли `src/Memory/`, семь миграций памяти (номера те же — у работающих баз ничего не меняется), словарь `resources/dictionaries/`, двойники хранилища и контрактный тест, девять модульных тестов. Пространство имён `OpenCCK\Memory` → `Mercurius\Memory`.

### 2026-11-20 — mcp-client: вынос клиента MCP

- `mercurius-mcp-client` `05225c3`: подключён сабмодулем `packages/mcp-client`. Из приложения ушли `McpClient`, `McpRpcClient`, `HttpMcpClient`; `McpServer` реализует `McpEndpoint` пакета, тексты — `App\Mcp\McpLanguage`. Транспорт stdio через песочницу, фильтры, предохранитель и проверка OSV остаются в приложении.

### 2026-11-20 — i18n: устаревшие настройки

- `mercurius-i18n` `b2b13b6`: строка `/doctor` об устаревших сохранённых настройках и ответ на их удаление.

### 2026-11-20 — i18n: частичный импорт

- `mercurius-i18n` `feb0be3`: ответы `/import memory` и `/import skills`.

### 2026-11-20 — i18n: импорт агента

- `mercurius-i18n` `3ab85c9`: ответы `/import`, строка `/doctor` о каталоге данных, `docker compose cp` вместо пути на хосте экземпляра.

### 2026-11-20 — i18n: команда экспорта

- `mercurius-i18n` `590dbed`: ответы `/export` и команда в списке владельца агента.

### 2026-11-20 — i18n: архив агента

- `mercurius-i18n` `be16ea8`: тексты запечатанного архива.

### 2026-11-20 — i18n: ведущий в трассе

- `mercurius-i18n` `c3eb458`: строка трассы о задаче соседа.

### 2026-11-20 — i18n: протокол задачи соседу

- `mercurius-i18n` `571fd82`: `reply_to`, `peer_cancel`, срок задачи.

### 2026-11-20 — i18n: вызов и раздача соседям

- `mercurius-i18n` `8ca4669`: тексты `peer_call` и `peer_orchestrate`.

### 2026-11-20 — i18n: предложения и история ролей

- `mercurius-i18n` `95ddc5b`: возврат зависших предложений, отказ повторить отклонённое, `/models` и откат роли.

### 2026-11-20 — i18n: оценки версий заметок

- `mercurius-i18n` `25a6519`: тексты `/prompt scores`.

### 2026-11-20 — i18n: правила разбора трасс

- `mercurius-i18n` `8bf0af2`: разделы `trace_review` о вызовах, не разрешённых политикой, и о действии после отказа.

### 2026-11-20 — i18n: боты группы в self_info

- `mercurius-i18n` `e661ec1`: `self.channels` говорит, как агент слышит других ботов группы.

### 2026-11-20 — messenger и i18n: боты в группах

- `mercurius-messenger` `c4e007e`: `UpdateParser` с `allowBots` пропускает сообщения других ботов в группах с флагом `fromBot`.
- `mercurius-i18n` `a9bf268`: тексты `group_ignore`.

### 2026-11-20 — i18n: переименование проекта

- `mercurius-i18n` `5554d32`: тексты `project_edit rename`.

### 2026-11-20 — i18n: фильтры webhook и модель задания

- `mercurius-i18n` `572b315`: тексты фильтра событий, слияния всплеска и действий `job_manage filter`/`model`.

### 2026-11-20 — i18n: доставка заданий

- `mercurius-i18n` `a8d2c5e`: пометки «отчёт опоздал» и «чат не принимает отчёт» с причиной.

### 2026-11-19 — messenger: живучий polling и квитанции обновлений

- `mercurius-messenger` `90c0574`: long polling переживает любую ошибку и пропускает обновление, которое не разобрать; `b38c0c8`: `Deduplicator` с `firstSeen` — ключи обновлений в хранилище, повторная доставка после перезапуска отбрасывается.
- `mercurius-i18n` `201f766`: пометка «ответ целиком в файле».

### 2026-11-19 — messenger: склейка разрезанных текстов

- `mercurius-messenger` `4ee1db2`: `ChatDispatcher` с `splitDelay` склеивает текст, который клиент разрезал на пределе: часть от 4000 символов ждёт продолжения от того же человека в том же чате и теме.

### 2026-11-19 — messenger: необязательные возможности канала

- `mercurius-messenger` `4b9a55c`: темы, опросы, контакты и геоточки вынесены в `ForumChannel`, `PollChannel`, `ContactChannel`, `LocationChannel` (проверка `instanceof`); у Telegram `supportsButtons: true`. Несовместимо: у `Channel` больше нет этих методов, приложение проверяет интерфейс.
- `mercurius-i18n` `6a58e5d`: тексты «в канале нет тем» и «канал так не умеет».

### 2026-11-19 — i18n: учёт скиллов

- `mercurius-i18n` `e65710e`: `tool.trace_review.unused_skills`, пометка «давно не открывался» говорит о `off` и `pin`.

### 2026-11-19 — i18n: проверка пакетов MCP

- `mercurius-i18n` `6a77db8`: текст `mcp.osv.blocked` — сервер не одобрен из-за предупреждения OSV.

### 2026-11-19 — i18n: поиск инструментов MCP

- `mercurius-i18n` `04aab43`: тексты мостов `tool_search`, `tool_describe`, `tool_call`; `self.tools` говорит о мосте.

### 2026-11-19 — i18n: обновление скилла

- `mercurius-i18n` `a64f11e`: тексты `/skill <имя> update`.

### 2026-11-19 — i18n: журнал правок скиллов

- `mercurius-i18n` `77775ce`: тексты `/skill <имя> history` и `rollback`.

### 2026-11-19 — i18n: выключение и удаление скилла

- `mercurius-i18n` `dd6ba20`: тексты `/skill <имя> off`, `on`, `remove`.

### 2026-11-19 — i18n: папки скиллов

- `mercurius-i18n` `00f5b86`: тексты называют `.mercurius/skills` вместо `skills/`.

### 2026-11-19 — mail-mcp и i18n: вложения писем

- `mercurius-mail-mcp` `10c83be`: `mail_attachment` (вложение встроенным ресурсом), `files` у `mail_send`
  (`multipart/mixed`, до 10 и 25 МБ), номера вложений и authserv-id в `mail_read`.
- `mercurius-i18n` `02450ed`: тексты файлов MCP-инструментов и строки почты в `doctor`.

### 2026-11-19 — i18n: окна длинной страницы

- `mercurius-i18n` `035ec9e`: `offset` у `web_read`, строки окна и продолжения.

### 2026-11-19 — search: расход поиска через модель

- `mercurius-search` `6160633`: `SearchUsage` (модель, токены, деньги) в `SearchResult::$usage`; `OpenRouterProvider`
  просит `usage`; ответ из `CachedSearch` расхода не несёт.

### 2026-11-19 — i18n: правило «действуй инструментами»

- `mercurius-i18n` `f2fda1d`: текст правила для моделей, склонных отвечать текстом, и описание настройки `AGENT_TOOL_USE_GUIDANCE`.

### 2026-11-19 — i18n: проверка себя перед отказом

- `mercurius-i18n` `bff0e50`: напоминание вызвать `self_info`, прежде чем сказать, что возможности нет.

### 2026-11-19 — browser и i18n: окна, вкладки, списки, прокрутка, назад

- `mercurius-browser` `e45c771`: окно страницы закрывается сразу, его текст приходит со следующим ответом; новая вкладка
  становится текущей; `POST /select`, `POST /scroll`, `POST /back`; у списка в снимке видны варианты.
- `mercurius-i18n` `758a1f5`: описание `select`, `scroll`, `back` и строка закрытых окон.

### 2026-11-19 — i18n: расход по запускам

- `mercurius-i18n` `33919a6`: `spending action=runs` и строки итога по запускам.

### 2026-11-19 — i18n: предел файлов скилла

- `mercurius-i18n` `75cb1f1`: настройка `SKILL_MAX_FILES`, отказ называет её; тексты о размере скилла убраны.

### 2026-11-19 — i18n: отчёт вместо молчания

- `mercurius-i18n` `f63a61e`: напоминание запуску, который выполнил действия и хотел промолчать.

### 2026-11-19 — i18n: цепочка журнала команд

- `mercurius-i18n` `3cf9f45`: строки `doctor` и ежедневной сводки о цепочке хешей журнала команд.

### 2026-11-19 — i18n: правка и удаление сервера

- `mercurius-i18n` `f61905b`: тексты `server_edit`, `server_remove` и `/server - <имя>`.

### 2026-11-19 — i18n: противоречие по отрицанию

- `mercurius-i18n` `f00ec89`: строка ночного отчёта о фактах, которые расходятся отрицанием.

### 2026-11-19 — i18n: выдача факта на карточке

- `mercurius-i18n` `3d01dcf`: строка карточки — сколько раз факт выдавался в ответах, помог и не помог.

### 2026-11-19 — i18n: происхождение и повторы на карточке памяти

- `mercurius-i18n` `6940d85`: строки карточки предложения памяти — происхождение факта и число дней, в которые человек
  это говорил.

### 2026-11-19 — i18n: смена модели роли и открытые беседы

- `mercurius-i18n` `962faa0`: описание `set_model_role` — новая модель действует и для открытых бесед роли со следующего
  запуска; ответ называет число переведённых бесед.

### 2026-11-19 — i18n: сбои окружения и слабые факты

- `mercurius-i18n` `bec3418`: промпт сборщика фактов без сбоев окружения, слабые факты в `self-review`, `faded` у `memory_search`.

### 2026-11-19 — i18n: страницы и поиск /memory

- `mercurius-i18n` `afee59f`: страница и поиск `/memory`, метки происхождения, метка «(забыто)».

### 2026-11-19 — i18n: происхождение и ключевые слова факта

- `mercurius-i18n` `51890fc`: поля `source` и `keywords` у `memory_propose`, их ошибки.

### 2026-11-19 — i18n: факты проекта

- `mercurius-i18n` `ad3556b`: поле `project` у `memory_propose` и отказ, когда проекта нет.

### 2026-11-19 — i18n: файл памяти MEMORY.md

- `mercurius-i18n` `b097325`: блок `MEMORY.md` в промпте, слово о сжатии, настройка `MEMORY_FILE_LIMIT`.

### 2026-11-19 — i18n: правки слоя 1 по записям

- `mercurius-i18n` `d112293`: ошибки правки записи, поля `edit` и `old_text` у `memory_propose`.

### 2026-11-19 — i18n: очередь предложений памяти в сводке

- `mercurius-i18n` `8a59c35`: строка «Память: ждут решения N, старейшему D дн.» ежедневной сводки.

### 2026-11-19 — i18n: аргументы /runs и /trace

- `mercurius-i18n` `0a5344d`: `/runs [число] [статус]`, `/trace <номер> [шаг]` в приветствии и подвале трассы; текст шага без промпта.

### 2026-11-19 — i18n: инструменты и долгие шаги в отчётах

- `mercurius-i18n` `c1e8926`: разделы инструментов и самых долгих шагов в `/usage`, доля оркестратора в `/delegation`.

### 2026-11-19 — i18n: отчёты по версии промпта

- `mercurius-i18n` `ea7339c`: раздел «По версии системного промпта» в `/usage` и `/delegation`.

### 2026-11-19 — i18n: ориентир числа частей

- `mercurius-i18n` `7b5aedd`: в описании `delegate_task` — одна часть не делегируется, 2–4 — сравнения, 5 — потолок.

### 2026-11-19 — i18n: схема ответа субагента

- `mercurius-i18n` `493a581`: поле `output_schema`, контракт ответа, ход на исправление, строка о схеме в отчёте.

### 2026-11-19 — i18n: права субагента

- `mercurius-i18n` `fb76f3b`: поля `mode`, `memory`, `context_of` у `delegate_task` и строка «ТВОИ ПРАВА» субагента.

### 2026-11-19 — llm: картинки от моделей изображений

- `mercurius-llm` `e703b85`: `OpenRouter\ImageClient` — `POST /images`, картинки base64 в ответе; `ImageRequest`,
  `ImageResult`.
- `mercurius-i18n` `e18a6c5`: тексты инструмента `image_generate` и настроек `MEDIA_IMAGE_*`.

### 2026-11-19 — llm: OpenAI Responses API

- `mercurius-llm` `757ae67`: `OpenAI\ResponsesClient` — Responses API (`store: false`, `instructions`, элементы
  `function_call`/`function_call_output`, `reasoning.effort`); `OpenAICatalog` с `responses: true` — семейства codex
  и `-pro`, инструменты у моделей, которые рассуждают всегда; `EventStream` — общий разбор потока с таймером
  простоя для клиентов Anthropic и Responses.

### 2026-11-19 — llm: Claude в Amazon Bedrock

- `mercurius-llm` `5de2415`: `AnthropicClient::bedrock()` — Messages API по адресу bedrock-mantle региона с ключом
  Bedrock API; `BedrockCatalog` — модели Claude из каталога OpenRouter в написании Bedrock.
- `mercurius-i18n` `75cc174`: тексты ключа и региона Bedrock для настроек и `doctor`.

### 2026-11-19 — llm: провайдер Anthropic

- `mercurius-llm` `7a16bdf`: `Anthropic\AnthropicClient` — Messages API на HTTP-клиенте AMPHP (`x-api-key`,
  `anthropic-version: 2026-10-21`, усилие в `output_config.effort`, без температуры, слияние реплик одной роли,
  картинки base64, разбор потока); `HttpTransport` принимает дополнительные заголовки.
- `mercurius-llm` `7d1af68`: `ModelCatalog\AnthropicCatalog` — модели ключа, описанные каталогом OpenRouter (версии
  через точку, идентификатор с датой — без даты).
- `mercurius-i18n` `792cd92`: тексты `settings.about.anthropic_api_key`, `service.doctor.klyuch_anthropic_zadan`, проверка
  ключей в `doctor` называет `ANTHROPIC_API_KEY`.

### 2026-11-19 — llm: изображения и видео в сообщении

- `mercurius-llm` `832c2ef`: `MediaPart` (изображение или видео) в `Message::user`; сообщение уходит частями — текст и
  `image_url`/`video_url` с data: URL. Приложение шлёт через это картинки и видео моделям зрения.

### 2026-11-19 — llm: модели, хорошо вызывающие инструменты

- `mercurius-llm` `466179d`: `OpenRouterCatalog::toolReliable` — модели каталога с долей вызовов инструментов,
  прошедших схему, не ниже заданной (`min_tool_success_rate`).

### 2026-11-19 — i18n: почему выбрана модель

- `mercurius-i18n` `964de3b`: строка `/trace` о каждом решении о модели запуска.

### 2026-11-19 — i18n: команды ролей в приветствии

- `mercurius-i18n` `134f750`: `/roles` и `/role` в списке команд владельца агента.

### 2026-11-19 — i18n: выдача своих ролей

- `mercurius-i18n` `6d47571`: роль, выданная на карточке посетителя; отказ выдать роль выше своей; роль агента — из списка.

### 2026-11-19 — i18n: роли участников

- `mercurius-i18n` `bee7529`: тексты `/roles` и `/role add|set|remove` — список, справка, ответы.

### 2026-11-19 — i18n: передача владения

- `mercurius-i18n` `d13628e`: тексты `/owner` — карточка, кнопки, ответы, уведомление новому владельцу агента; `/owner` в
  приветствии среди команд владельца агента.

### 2026-11-19 — i18n: итог задания

- `mercurius-i18n` `c09889d`: запуск задания знает, что итог сам придёт туда, где задание поставлено (чат или тема), и
  не отправляет его отдельно.

### 2026-11-19 — llm: метка кеша на сообщении

- `mercurius-llm` `14136c6`: `Message::cached()` — точка кеша в конце сообщения; системное или пользовательское
  сообщение с меткой уходит одной текстовой частью с `cache_control`. Приложение ставит её на системный промпт Claude
  через OpenRouter, кроме разовых вызовов.

### 2026-11-19 — i18n: повтор результата

- `mercurius-i18n` `a8de667`: ссылка на вызов, чей результат повторился.

### 2026-11-19 — i18n: поиск по файлам

- `mercurius-i18n` `ed2e6d4`: описание инструмента `search_files`.

### 2026-11-18 — i18n: самоизменение навсегда

- `mercurius-i18n` `a8ea53c`: кнопка «Разрешать всегда» у улучшений, уведомление о принятом по разрешению, настройка `IMPROVE_GATE`.

### 2026-11-18 — i18n: агент сам записывает новые факты

- `mercurius-i18n` `fc8253b`: уведомление о записанном факте с кнопкой «Забыть», описание `memory_propose`.

### 2026-11-18 — i18n: решение получено, разрешений нет

- `mercurius-i18n` `992e8f4`: статус после решения владельца и пустой список разрешений.

### 2026-11-18 — i18n: правила недопустимых команд

- `mercurius-i18n` `6bc9efc`: правила удаления домашнего каталога и `kill -1`, настройка `SSH_NEVER_OFF`.

### 2026-11-18 — i18n: подтверждения браузера и потерянная карточка

- `mercurius-i18n` `159be82`: настройка `BROWSER_CONFIRM`; отказ «карточка не дошла» велит не повторять действие.

### 2026-11-18 — i18n: сведения о другом человеке

- `mercurius-i18n` `085e27e`: флаг `about_person` у `memory_propose`, пометка на карточке, отказ вне памяти владельца агента.

### 2026-11-18 — i18n: белый список субагента

- `mercurius-i18n` `4262bb3`: описание настройки `AGENT_SUBAGENT_TOOLS`.

### 2026-11-18 — media-video: только файлы

- `mercurius-media-video` `7be2f90`: `ffmpeg` и `ffprobe` читают вход с `-protocol_whitelist file` — плейлист внутри
  файла не уведёт их в сеть.

### 2026-11-18 — browser: соединение на проверенный адрес

- `mercurius-browser` `81a1866`: локальный прокси на профиль — имя резолвится один раз, соединение идёт на
  проверенный адрес; вкладки, открытые страницей, проверяются так же, как первая.

### 2026-11-18 — i18n: команда песочницы через stdin

- `mercurius-i18n` `d633030`: обёртка песочницы читает команду со stdin до NUL; отказ для команды с нулевым байтом.

### 2026-11-18 — browser и i18n: профили по участникам

- `mercurius-browser` `c5e506f`: профиль — только `p<участник>/<имя>` или `p<участник>/projects/<проект>/<имя>`,
  `POST /adopt` переносит профили плоской раскладки в набор владельца агента.
- `mercurius-i18n` `4354efe`: описание профиля у инструмента `browser`.

### 2026-11-18 — i18n: доверие источнику задания

- `mercurius-i18n` `25b7b7f`: действия `trust`/`distrust` у `job_manage` и их ответы.

### 2026-11-18 — i18n: чтение git без программ репозитория

- `mercurius-i18n` `80a790b`: текст отказа читающей команды git, когда в конфиге репозитория есть фильтры или программы diff.

### 2026-11-18 — i18n: токен форм в http_request

- `mercurius-i18n` `3efa6b5`: описание `http_request` — токен `csrf-token` страницы код отправляет сам, длинные значения
  копируются целиком.

### 2026-11-18 — browser: ввод только в поля

- `mercurius-browser` `8a9f8d8`: `/type` пишет только в текстовые поля (кнопки и ссылки — отказ), фокус без щелчка,
  текст вставляется как текст — перевод строки не отправляет форму; отправка только по `submit`.

### 2026-11-18 — i18n: секреты в теле запроса и cookie

- `mercurius-i18n` `eac343d`: описания `http_request` о метках `{{secret:имя}}` и хранимых cookie.

### 2026-11-18 — i18n: карточка соседа без доказательства ключа

- `mercurius-i18n` `1ae7930`: текст отказа добавить соседа, чья карточка не доказывает ключ подписью.

### 2026-11-18 — i18n: политика участника только в личном чате

- `mercurius-i18n` `ef6dc63`: текст отказа менять политику участника вне личного чата владельца агента.

### 2026-11-18 — i18n: грамматика читающих команд

- `mercurius-i18n` `be0e0b7`: текст классификатора команд об аргументе вне грамматики чтения.

### 2026-11-18 — i18n: команды клиентов SQL и секреты git

- `mercurius-i18n` `b199e33`: тексты отказа `sql_query` для команд клиентов psql и mysql и незакрытой строки, текст
  `git` о командах, которым даётся секрет.

### 2026-11-18 — browser: внутренние адреса IPv4 в записи IPv6

- `mercurius-browser` `2bf1a94`: страж адресов пропускал `http://[::ffff:169.254.169.254]/`, `[::ffff:127.0.0.1]`,
  NAT64 и `fec0::` — разбор URL переписывает адрес в шестнадцатеричную запись, а проверка ждала запись с точками
  (найдено сверкой роадмапа). Теперь адрес разбирается в 16 байт и сверяется с сетями, как `AddressGuard` приложения.

### 2026-11-18 — i18n: ключи агентов в списке участников

- `mercurius-i18n` `253a20b`: строка о возвращённом ключе (`peer.agent_requests.restored`) и отметки ключа агента в
  инструменте `participants`.

### 2026-11-18 — i18n: оценка фактов и фоновое предложение фактов

- `mercurius-i18n` `3e4a3ff`: тексты инструмента `memory_feedback`, промпт дешёвой модели фонового разбора беседы
  (`agent.fact_nudge.*`) и описание настройки `MEMORY_NUDGE_TURNS`.

### 2026-11-18 — i18n: итог по цепочке агентов

- `mercurius-i18n` `2c82e95`: текст `peer.a2a_server.chain_answered` — запуск, который сводит ответы соседей и даёт итог
  задачи агенту, который её поставил.

### 2026-11-18 — messenger: файлы локального Bot API

- `mercurius-messenger` `efdba72`: путь файла локального сервера содержит каталог бота `<id>:<токен>/`; двоеточие не
  проходило проверку пути, и голосовые, фото и документы не читались. Теперь двоеточие допускается только в абсолютном
  пути локального сервера.

### 2026-11-18 — i18n: /proposals

- `mercurius-i18n` `7904109`: текст «нерешённых предложений нет».

### 2026-11-18 — скиллы как папки

- `mercurius-skill-creator` `f110a21`: сохранение через `skill_save` в папку участника или проекта.
- `mercurius-i18n` `2f50ba1`: тексты индекса скиллов по местам, `skill_view`, `skill_save`, `skill_import`, тема `skills`.

### 2026-11-18 — i18n: расход соседа в трассе

- `mercurius-i18n` `eb71178`: строка трассы с запуском и расходом соседа; тексты архивов скиллов.

### 2026-11-18 — встроенный скилл skill-creator

- Новый репозиторий `mercurius-skill-creator` (`00447ca`), сабмодуль `skills/skill-creator`: как агент создаёт и
  дорабатывает скиллы (замысел, расспрос, SKILL.md с файлами, проверка со скиллом и без через `delegate_task`,
  описание, `skill_propose`). Загружается при старте `BuiltinSkills`.
- `mercurius-i18n` `7115600`: тексты файлов предлагаемого скилла.

### 2026-11-18 — i18n: использование скиллов

- `mercurius-i18n` `d8e7292`: открытия, «давно не открывался», закрепление скилла.

### 2026-11-18 — i18n: знания агента о себе

- `mercurius-i18n` `aed8d4d`: указатель на `self_info` в промпте, разделы справки о себе и их тексты.

### 2026-11-18 — i18n: пояс и тихие часы участника

- `mercurius-i18n` `d209e96`: тексты инструмента `my_preferences`.

### 2026-11-18 — i18n: самоулучшение и сеть агентов в промпте

- `mercurius-i18n` `98ffa41`: предложения улучшения, ворота промпта, `/prompt`, `trace_review`, задание `self-review`,
  блок «как подключить ко мне другого агента».

### 2026-11-18 — i18n: потолок расхода участника

- `mercurius-i18n` `bea91bb`: тексты потолка расхода участника.

### 2026-11-18 — messenger и i18n: WebSocket API

- `mercurius-messenger` `ea23faf`: канал `Websocket\WebsocketChannel` (JSON-кадры, личный чат клиента, очередь без
  клиента, файлы в обе стороны, нажатия) и `RoutingChannel` (канал по приставке чата). Ядро держит один `Channel`.
- `mercurius-i18n` `5335568`, `40c545c`: тексты `/apikey`, канал WebSocket API в промпте.

### 2026-11-18 — i18n: инициатива, сводная карточка, скилл проекта

- `mercurius-i18n` `44a7efb`: промпт задания инициативы и его настройки, сводная карточка посетителей группы,
  привязка скилла к проекту.

### 2026-11-18 — i18n: инструмент git

- `mercurius-i18n` `abfb7d9`: тексты инструмента `git` — описание, параметры, отказы.

### 2026-11-18 — i18n: doctor и модули

- `mercurius-i18n` `7fdf0ff`: подсказка о профиле compose у модуля, который не отвечает.

### 2026-11-18 — i18n: снимки папки

- `mercurius-i18n` `e6d6888`: инструмент `checkpoint`.

### 2026-11-18 — i18n: наблюдение в заданиях

- `mercurius-i18n` `d868f58`: параметр `watch` у `job_create`, тексты наблюдаемой страницы.

### 2026-11-18 — telegram-bot-api: сторож

- `mercurius-telegram-bot-api` `7e43a9f`: сторож в контейнере — три пропущенных ответа подряд, и сервер перезапускается
  (2026-11-18 сервер завис и перестал доставлять вебхуки до ручного перезапуска).

### 2026-11-18 — i18n: файлы в peer_delegate

- `mercurius-i18n` `a408371`: файлы к задаче соседу, ошибка задачи без `peer`.

### 2026-11-18 — i18n: файлы между агентами

- `mercurius-i18n` `1e7f422`: файл в ответ на задачу агента, ошибки загрузки и скачивания файлов соседа.

### 2026-11-18 — mail-mcp стал модулем

- `mercurius-mail-mcp` `1406472`: свой Dockerfile; сабмодуль переехал из `packages/mail-mcp` в `mcp/mail`, сервис — в
  профиле `mail`, приложение больше не ставит его через Composer.

### 2026-11-18 — модули browser и telegram-bot-api, i18n: скриншот глазами агента

- `mercurius-browser` `429aa10`: каталог `browser/` вынесен с историей (`git subtree split`), README, LICENSE, CI;
  сервис теперь в профиле `browser`.
- `mercurius-telegram-bot-api` `ecc9627`: каталог `docker/telegram-bot-api/` вынесен с историей, README, LICENSE, CI.
- `mercurius-i18n` `4143896`: аргументы `question` и `send` у `browser screenshot`.

### 2026-11-18 — модуль media-docs, i18n: инструмент documents

- `mercurius-media-docs` `479b35c` (новый, `services/media-docs`, профиль `media-docs`): `POST /extract`, `POST /build`,
  `GET /health`, токен `MEDIA_DOCS_TOKEN`. Библиотеки документов и `extract_text.py` убраны из песочницы.
- `mercurius-i18n` `0eb2d3c`: тексты инструмента `documents`, `media.intake.no_docs_module`, `run_command` больше не обещает
  python-pptx в песочнице.

### 2026-11-17 — модуль media-video, i18n: как включить модуль

- `mercurius-media-video` `cc4c9a9` (новый, `services/media-video`, профиль `media-video`): `POST /frames`, `POST /audio`,
  `GET /health`, токен `MEDIA_VIDEO_TOKEN`. ffmpeg и `video_frames.sh` убраны из песочницы.
- `mercurius-i18n` `2f8986c`: `tool.media.no_video_module` — что сказать владельцу агента, если модуля нет.

### 2026-11-17 — i18n: инструмент media

- `mercurius-i18n` `a83d8c0`: описание и ответы инструмента `media`.

### 2026-11-17 — i18n: обработка вложений моделями

- `mercurius-i18n` `53b3b2b`: описание фото, речь, принципы выбора модели, режимы участника.

### 2026-11-17 — i18n: ошибки медиамоделей

- `mercurius-i18n` `26a1fab`: нет ключа, нет адреса, пустой ответ.

### 2026-11-17 — i18n: принципы выбора медиамоделей

- `mercurius-i18n` `73d78ce`: настройки `MEDIA_*_RULES`, инструмент `media_prefs`.

### 2026-11-17 — i18n: заметка системы о действиях

- `mercurius-i18n` `2912123`: заметка о сделанном — от системы; напоминание, если действие написано текстом.

### 2026-11-17 — messenger и i18n: файлы сообщения, на которое ответ

- `mercurius-messenger` `dbbb7af`: `IncomingMessage::$repliedAttachments`.
- `mercurius-i18n` `b3e3ac1`: пометка «из сообщения, на которое этот ответ».

### 2026-11-17 — messenger и i18n: локальный сервер Bot API

- `mercurius-messenger` `22f88a9`: файлы локального сервера (`--local`) читаются с его диска замыканием `localFile`.
- `mercurius-i18n` `80edb3a`: предел файла бота называет локальный сервер Bot API.

### 2026-11-17 — i18n: приём вложений

- `mercurius-i18n` `41a3fe2`: виды файлов, пометка «модель не назначена» с подсказкой, почему файл не скачан или не прочитан.

### 2026-11-17 — i18n: настройки вложений

- `mercurius-i18n` `c25e8ef`: группа «вложения» и описания восьми настроек `MEDIA_*`.

### 2026-11-17 — messenger: вложения входящих

- `mercurius-messenger` `ea24da8`: `IncomingMessage::$attachments` (голос, аудио, кружок, фото, видео, анимация, документ) и `Channel::download(fileId, maxBytes)`.

### 2026-11-17 — i18n: сосед на моём подключении

- `mercurius-i18n` `2739b4b`: карточка «Сосед X, к которому я подключён, хочет ставить мне задачи».

### 2026-11-17 — i18n: участник просит инструмент

- `mercurius-i18n` `375652d`: `request_tool` — описание, карточка, ответы; задача соседа говорит, как пришла.

### 2026-11-17 — i18n: карточка допуска агента

- `mercurius-i18n` `c810057`: «Ко мне подключается агент…» — направление в первой строке; заметки для беседы владельца агента о карточке и решении.

### 2026-11-17 — i18n: скрипты браузера

- `mercurius-i18n` `3ea139f`, `51a0977`: действие `script` инструмента `browser` — описание, ошибки пути и сайта, результат.

### 2026-11-17 — i18n: незнакомый агент стучится

- `mercurius-i18n` `1097a50`: карточка владельцу агента о незнакомом агенте — транспорт, имя, адрес, отпечаток; кнопки ролей и отказа.

### 2026-11-17 — i18n: длинные скрипты в песочнице

- `mercurius-i18n` `bd4f3ef`: подсказка `run_command` про библиотеки документов и скрипты через файл.

### 2026-11-17 — i18n: всё, что умеет мессенджер

- `mercurius-i18n` `80fa21d`: `send_file` по виду и адресату, инструмент `send_content`.

### 2026-11-17 — messenger: фото, аудио, видео, геопозиция, контакт, опрос

- `mercurius-messenger` `6d17da7`: `sendMedia` по виду (`MediaKind`), `sendLocation`, `sendContact`, `sendPoll`.
  Нужно инструментам `send_file` и `send_content`.

### 2026-11-17 — i18n: файлы людям и агентам

- `mercurius-i18n` `eac2676`: файлы в `send_message`, сообщения агентам, вложения задачи, скриншот браузера.

### 2026-11-17 — i18n: файлы в чат

- `mercurius-i18n` `0fc3773`: тексты инструмента `send_file`.

### 2026-11-17 — messenger: документ в тему форума

- `mercurius-messenger` `a3a9b3d`: `Channel::sendFile` принимает тему форума, Telegram шлёт документ с `message_thread_id`.
  Нужно инструменту `send_file`: файл из песочницы приходит в ту тему, где его просили.

### 2026-11-17 — i18n: подключения агентов

- `mercurius-i18n` `ca3b289`: инструмент `peer_links`, команды `/peer open|close`, подключения в `/peers`.

### 2026-11-17 — i18n: ключи агента и WebSocket

- `mercurius-i18n` `0f39cc5`: инструмент `peer_keys`, команда `/peer key`, связь и ключ соседа в `/peers`.

### 2026-11-17 — i18n: разбивка расхода

- `mercurius-i18n` `48e1255`: тексты разбивки расхода по темам, проектам, участникам, моделям и дням.

### 2026-11-17 — i18n: потоковый API и stdio-серверы MCP

- `mercurius-i18n` `25c4849`: отказы потокового API исполнителя, ошибки stdio-процесса MCP, справка `/mcp stdio`.

### 2026-11-17 — i18n: ресурсы MCP

- `mercurius-i18n` `fde2382`: тексты инструмента `mcp_resources`.

### 2026-11-17 — i18n: заметка о сделанном и сообщения без текста

- `mercurius-i18n` `1f36ce8`: строка «Сделано в этом запуске», ожидание ответа по умолчанию в `send_message`, пометки
  стикеров, фото, голосовых и других сообщений без текста.

### 2026-11-17 — i18n: личные сообщения участникам

- `mercurius-i18n` `a0b3349`: тексты инструмента `send_message` и возврата ответа тому, кто просил.

### 2026-11-17 — i18n: решения владельца об опасных действиях

- `mercurius-i18n` `6c22e33`: предупреждение «ОПАСНО» и пометка внутреннего адреса на карточке, заметка о прочитанных
  внешних данных, новые описания инструментов и правило системного промпта: владелец агента может разрешить любое действие.

### 2026-11-17 — i18n: карточка дневного лимита группы

- `mercurius-i18n` `f0cdc30` (после `019f0de` были ещё правки текстов отказов и безопасности): тексты карточки о
  достигнутом дневном лимите группы с кнопками «Поднять до …» и «Снять лимит навсегда».

### 2026-11-17 — i18n: тексты новых возможностей

- `mercurius-i18n` `16b5116`, `743c104`, `019f0de`: тексты карточки гостя из группы и решения о правах участника,
  импорта скиллов и файлов скилла, секрета в `http_request`.

### 2026-11-17 — i18n: все тексты агента

- `mercurius-i18n` `c9c21df`: каталоги `ru` и `en` — 1146 текстов, перенесённых из кода приложения; проверка
  совпадения учитывает форматы `sprintf` и их порядок.

### 2026-11-17 — подключён i18n

- Новый пакет `mercurius-i18n` (`1ceb9bd`, требование владельца агента 2026-11-17 — язык агента настраивается):
  `Translator`, `CatalogTranslator`, `Plural`, `Lang` с `t()`/`tp()`, каталоги `lang/ru.php` и `lang/en.php`
  (пока ответы чата); проверка одинаковых ключей и подстановок. Как устроено — [Язык агента](../brief/operations.md#язык-агента).

### 2026-11-17 — messenger: посты канала и права бота

- `mercurius-messenger` `7e046dc`: `IncomingPost`, `PostHandler`, `UpdateParser::parsePost()`,
  `ChatDispatcher::dispatchPost()` — `channel_post` и `edited_channel_post` в обход очереди чата;
  `IncomingMembership::$rights` — права администратора. Приложение: `ChannelRegistry` и инструмент `channel_post`.

### 2026-11-17 — messenger: темы форума

- `mercurius-messenger` `d29de6d`: `Channel::createTopic()` (номер темы или null), `editTopic`, `closeTopic`,
  `reopenTopic`, `deleteTopic`; имя темы обрезается до 128 символов. Приложение: проекты ведут свои темы.

### 2026-11-17 — messenger: добавление и удаление бота

- `mercurius-messenger` `5c4993d`: `IncomingMembership`, `MembershipHandler`, `UpdateParser::parseMembership()`,
  `ChatDispatcher::dispatchMembership()` — обновления `my_chat_member` в обход очереди чата; long polling
  запрашивает их по умолчанию. Приложение передаёт их в `GroupGate`: карточка владельцу агента — сразу при добавлении.

### 2026-11-17 — messenger: выход из чата

- `mercurius-messenger` `3e5a367`: `Channel::leave()` и `TelegramApi::leaveChat()` — бот выходит из группы, которую
  владелец агента не одобрил.

### 2026-11-17 — подключён mail-mcp

- Новый пакет `mercurius-mail-mcp` (`6a68991`, решение владельца 2026-11-17 — почта встроенным клиентом IMAP/SMTP в
  виде MCP): `mail_folders`, `mail_list`, `mail_read` (только чтение, письма не помечаются прочитанными), `mail_send`
  (необратимое — карточка владельца агента); проверка подлинности отправителя по `Authentication-Results` (образец — почтовый
  адаптер hermes). Учётные данные сервер не хранит: приложение шлёт ящик из настроек агента в заголовках.
- В приложении — сервис `mail-mcp` в compose и встроенный MCP-сервер `mail`; ящик — настройки `MAIL_*`.

### 2026-11-17 — подключён search

- Новый пакет `mercurius-search` (`47e3d0c`, решение владельца 2026-11-17 — поиск через интерфейс): `SearchProvider`,
  поставщики SearXNG, Brave, Tavily, OpenRouter (веб-плагин), `FallbackSearch` по порядку, `CachedSearch` на 10 минут.
  Образец — поставщики поиска hermes (`agent/web_search_provider.py`, `plugins/web/*`).
- В приложении `web_search` работает через пакет; порядок — `SEARCH_PROVIDERS`, по умолчанию `openrouter` (как было).

### 2026-11-17 — messenger: удаление сообщения

- `mercurius-messenger` `7ecab10`: `Channel::delete()` и `TelegramApi::deleteMessage()` — бот удаляет сообщение, в
  котором владелец агента прислал секрет (`/secret`); сбой пишется в журнал, а не бросается.

### 2026-11-17 — messenger: тест правок после склеенных

- `mercurius-messenger` `f0380d8`: тест — две правки одного сообщения, начатые вместе, склеиваются в один вызов, а
  следующие правки (поток и итог с разметкой) всё равно уходят. Поводом был ответ агента, не дошедший в Telegram после
  двух инструментов, запущенных разом; канал ошибку не воспроизвёл, в приложении добавлена запись в журнал о
  недоставленном итоге.

### 2026-11-16 — llm: инструменты OpenAI без рассуждения

- `mercurius-llm` `0907de0`: запрос OpenAI с инструментами — `reasoning_effort: none` (иначе 400 в Chat Completions,
  проверено ключом владельца агента); модели, которые рассуждают всегда, в каталоге OpenAI без инструментов.

### 2026-11-16 — llm: таймаут потока без событий

- `mercurius-llm` `d8d6d67`: поток без событий с данными дольше `firstEventTimeout` (240 с) или `eventTimeout`
  (120 с) — повторяемый `Timeout`; keep-alive-комментарии OpenRouter не продлевают вызов (фаза 5а).

### 2026-11-16 — llm: клиент и каталог OpenAI

- `mercurius-llm` `d0ae5b6`: исчерпанный баланс OpenAI (429 `insufficient_quota`) — `InsufficientCredits`, а не повтор;
  усилие `max` для OpenAI — `xhigh`; из каталога OpenAI исключены семейства только для `/v1/responses` (codex, `-pro`,
  поиск, звук, изображения) — по ревью.

- `mercurius-llm` `96f5145`: `OpenAI\OpenAIClient` на общем с OpenRouter коде протокола Chat Completions
  (`max_completion_tokens`, `reasoning_effort` строкой, без `temperature` при усилии рассуждения),
  `ModelCatalog\OpenAICatalog` — модели ключа, описанные открытым каталогом OpenRouter.
- Для Меркуриуса: второй провайдер моделей, любой из двух ключей достаточен
  ([BRIEF](../brief/models.md#провайдеры-моделей-openrouter-и-openai)).

### 2026-11-16 — llm: индексы моделей в каталоге

- `mercurius-llm` `83c021f`: `ModelInfo` получил индексы Artificial Analysis (интеллект, код, агентность) из
  `benchmarks.artificial_analysis` ответа `/models`. Нужно выбору модели по профилю части (фаза 5, часть 2).

### 2026-11-16 — messenger: кнопки, нажатия, файлы

- `mercurius-messenger` `6744d13`: `Button` и кнопки у `OutgoingMessage` и `edit()` (правка без кнопок убирает их);
  `IncomingCallback`, `CallbackHandler` и `ChatDispatcher::dispatchCallback` — нажатия идут в обход очереди чата;
  `Channel::answerCallback`, `Channel::sendFile`. Нужно подтверждениям агента.

### 2026-11-16 — messenger: разметка сверена с hermes

- `mercurius-messenger` `cbb9e93`: конвертер сверен с адаптером Telegram в hermes-agent (`telegram_markdown.py`,
  `telegram_split.py`, `gateway/platforms/helpers.py`): плоский текст без маркеров при отказе разметки, проверка адресов
  ссылок, голые URL вне выделения, таблицы — группами пунктов. Ссылки `ref:` — в коде.

### 2026-11-16 — messenger: разметка ответов модели

- `mercurius-messenger` `0e50a11`: режим `ParseMode::Markdown` и `MarkdownToTelegramHtml` — Markdown, который пишет
  модель, уходит в Telegram как HTML; при отказе Telegram — исходный текст без разметки. Приложение отправляет ответы
  модели в этом режиме, служебные тексты — плоским текстом.

### 2026-11-16 — подключены llm, connectors, messenger

- `mercurius-llm` `cdc9a0b`: `LlmClient`, потоковый клиент OpenRouter, `RetryingClient`, каталог моделей.
- `mercurius-connectors` `6920581`: маршруты напрямую, HTTP CONNECT, SOCKS5, VLESS и их цепочки.
- `mercurius-messenger` `a1a2f2a`: `Channel`, адаптер Telegram (вебхук, long polling, разбиение сообщений, очередь по чатам).
