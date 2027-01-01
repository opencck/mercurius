# Спецификация: база знаний

## База знаний

Результат исследовательского этапа: статьи (`docs/`), репозитории (`references/`) и конспекты по каждому
материалу (`docs/notes/`). Три раздела ниже — её сводка: [карта конспектов](#карта-конспектов),
[ключевые выводы](#ключевые-выводы), [расхождения между источниками](#расхождения-между-источниками).

Что покрыто:

- Паттерны мультиагентной оркестрации (в первую очередь orchestrator-workers).
- Когда нужен агент, а когда достаточно workflow.
- Декомпозиция задач, делегирование, агрегация результатов.
- Надёжность: обработка ошибок, ретраи, контроль стоимости, наблюдаемость.
- Бэкенд-реализация: очереди, состояние, параллелизм.
- Фреймворки: Claude Agent SDK, LangGraph, Swarms, Azure/Microsoft Agent Framework.
- Библиотеки и образцы под сетевые инструменты агента: SSH, VLESS, политика команд и аудит.

- Материалы хранятся в трёх слоях: источник (`docs/`, `references/`) → конспект (`docs/notes/`) → сводка (этот файл).

Чего в базе нет — в [открытых вопросах](decisions.md#открытые-вопросы).

## Карта конспектов

Порядок чтения: сначала конспект, из него — по номерам строк в статью или по ссылкам в репозиторий.

### По источникам

| Конспект | Источник | Что это | Тип и оценка |
|----------|----------|---------|--------------|
| [hermes-agent](../docs/notes/hermes-agent.md) | [репозиторий](../references/hermes-agent/) | Образец ядра: архитектура, агентский цикл, промпт и контекст, провайдеры, инструменты, делегирование, состояние | Главный образец ядра: мессенджер, модель, цикл, делегирование; репозиторий огромный, прочитан прицельно |
| [hermes-agent-ui](../docs/notes/hermes-agent-ui.md) | [репозиторий](../references/hermes-agent/) (`apps/`, `ui-tui/`, `tui_gateway/`) | Интерфейсы Hermes: Desktop и он же в браузере, терминальный интерфейс, протокол JSON-RPC с запросами сервера к клиенту и досылкой событий, плитка панелей, лента, инструменты, ввод | Образец приложения Меркуриуса: что берём и от чего отступаем — раздел 7 конспекта |
| [hermes-agent-memory-skills](../docs/notes/hermes-agent-memory-skills.md) | [репозиторий](../references/hermes-agent/) | Встроенная память, контракт провайдера памяти, скиллы, цикл самоулучшения, cron, плагины | Образец памяти, скиллов, планировщика и самоулучшения |
| [hermes-agent-gateway-security](../docs/notes/hermes-agent-gateway-security.md) | [репозиторий](../references/hermes-agent/) | Шлюз и адаптеры мессенджеров, Telegram, подтверждения, окружения исполнения, браузер, MCP, секреты, развёртывание | Образец мессенджера, подтверждений, серверов, браузера и MCP |
| [hermes-plugin-holographic](../docs/notes/hermes-plugin-holographic.md) | [репозиторий](../references/hermes-plugin-holographic/) | Память как хранилище фактов: схема, поиск, гейт релевантности, доверие, версии, забывание; анализ переноса на PHP и PostgreSQL | Образец памяти; ядро кода прочитано, тесты и часть модулей — нет |
| [hermes-dreaming](../docs/notes/hermes-dreaming.md) | [репозиторий](../references/hermes-dreaming/) | Ночная консолидация: конвейер, правила решений, паузы, безопасность изменений; что применять автоматически, а что предлагать владельцу агента | Образец консолидации; главный скрипт прочитан на треть |
| [hermes-claude-subscription-directsdk](../docs/notes/hermes-claude-subscription-directsdk.md) | [репозиторий](../references/hermes-official-plugins/claude-subscription-directsdk/) | Claude по подписке через неизменённый официальный Claude Code: запуск на вызов, шлюз допуска, история кадрами, окружение процесса, лимиты плана, кеш | Образец сервиса подписки Claude; плагин экспериментальный и привязан к версиям CLI |
| [gemini-api-cli](../docs/notes/gemini-api-cli.md) | [репозиторий](../references/gemini-api-cli/) | Клиент Gemini Developer API по ключу: команды медиа, фоновые агенты, режим для агентов, коды выхода, классификация ошибок и повторы | Основа MCP `gemini-api`; подписку Google не даёт |
| [hermes-antigravity-subscription](../docs/notes/hermes-antigravity-subscription.md) | [репозиторий](../references/hermes-antigravity-subscription/) | Подписка Google через официальный `agy` 1.5: окружение процесса, вход, квоты, ошибки, длинный ввод, медиа, уборка процессов | Факты о свежем `agy`; конструкцию (долгоживущий процесс, линк файла входа) не берём |
| [hermes-antigravity-agy](../docs/notes/hermes-antigravity-agy.md) | [репозиторий](../references/hermes-plugin-antigravity-agy/) | `agy` как модель: один процесс на вызов, свой агент без встроенных инструментов, инертный MCP, прогрев, замеры | Образец конструкции сервиса подписки Google; автором не поддерживается, `agy` 1.2 |
| [kimi-code](../docs/notes/kimi-code.md) | [репозиторий](../references/kimi-code/) | Официальный клиент Kimi Code: список моделей с признаками, квота `/usages`, ошибки квоты, регионы, очистка схем, возврат рассуждения; заголовки устройства; наблюдение запроса и промах кеша, счёт размера контекста, напоминание о списке дел | Первоисточник для провайдеров `moonshot:` и `kimi:`; вход OAuth и заголовки устройства не берём |
| [file-icons-atom](../docs/notes/file-icons-atom.md) | [репозиторий](../clients/ui/references/file-icons-atom/) | Значки файлов по именам: таблица соответствий, цвета, шрифты и их лицензии; чего в наборе нет | Источник значков обозревателя файлов; папки и неизвестный файл рисуем сами |
| [codemirror](../docs/notes/codemirror.md) | [репозитории](../clients/ui/packages/editor/references/) | CodeMirror 6: высоты строк, видимая область, выделение, ввод, история правок, сравнение текстов | Образец своего редактора; зависимостью не ставится |
| [kimi-api](../docs/notes/kimi-api.md) | статьи `docs/kimi-platform-*.md`, `docs/kimi-code-*.md` | API Kimi Platform и Kimi Code: адреса, модели, мышление, кеш, ошибки, условия подписки | Документация Moonshot; расхождения с клиентом отмечены |
| [nvidia-api](../docs/notes/nvidia-api.md) | статьи `docs/nvidia-nim-*.md`, `docs/nvidia-build-*.md` | API каталога NVIDIA NIM: адреса, строгие схемы чата по моделям, усилие по семействам, медиа, ответ 202, эмбеддинги, ранжирование, картинки, условия доступа | Справки NVIDIA; о лимитах и ошибках входа молчат — раздел «Проверено вживую» |
| [slack-agents](../docs/notes/slack-agents.md) | статьи `docs/slack-*.md` | Slack для агента: Socket Mode и Events API, события, сессии и статус, стриминг, Block Kit, интерактив, файлы, лимиты, scopes, манифест, бесплатный план | Документация Slack (docs.slack.dev), скачана в markdown; что закрыто на бесплатном плане, в ней не перечислено |
| [hermes-agent-slack](../docs/notes/hermes-agent-slack.md) | [репозиторий](../references/hermes-agent/plugins/platforms/slack/) | Адаптер Slack Hermes: Socket Mode, входящие и упоминания, разметка и Block Kit, стриминг и карточки задач, статус, кнопки, файлы | Главный образец адаптера Slack; на Python и slack-bolt, несколько пространств |
| [tinyasr](../docs/notes/tinyasr.md) | [репозиторий](../clients/tinyasr/references/tinyasr/), [сервер-образец](../clients/tinyasr/references/tinyasr-server/) | Распознавание речи на устройстве: API потока и событий, модели по группам языков, определитель языка, WebAssembly, лицензия GPL | Основа спутника локальной диктовки |
| [parakeet](../docs/notes/parakeet.md) | [parakeet-rs](../services/parakeet/references/parakeet-rs/), статьи `docs/nvidia-hf-*.md`, `docs/cohere-hf-*.md`, `docs/nvidia-nim-speech-asr-support-matrix.md` | Модели Parakeet и Nemotron на процессоре: Unified (25 языков, запись и поток), китайский, NIM; движок `parakeet-rs`, ONNX-сборки и их лицензии | Основа сервиса `parakeet` |
| [browser-harness](../docs/notes/browser-harness.md) | [browser-harness](../services/browser/references/browser-harness/), [browser-use](../services/browser/references/browser-use/) | Один браузер на несколько агентов: вкладка с хозяином, отказ на чужой, отметки «человек действует сейчас» и «оставить человеку», освобождение вкладок, простой хозяина; капча и облачный браузер Browser Use — что не берём |
| [speaker-recognition](../docs/notes/speaker-recognition.md) | [coro](../services/voiceprint/references/coro/), `parakeet-rs` (`sortformer`), статьи `docs/sherpa-onnx-*.md`, `docs/openmdw-license-1.1.md` | Диаризация Nemotron-3 (до 8 голосов, поток), склейка слов с говорящими, голосовые отпечатки, право на биометрию | Основа сервиса `voiceprint` |
| [hermes-agent-voice](../docs/notes/hermes-agent-voice.md) | [репозиторий](../references/hermes-agent/) (`voice-mode.md`, `agent/voice_turn_route.py`) | Голосовой разговор hermes: конец реплики, перебивание, эхо, голосовой канал Discord | Основа живого разговора |
| [python-slack-sdk](../docs/notes/python-slack-sdk.md) | [репозиторий](../references/python-slack-sdk/) | Официальный SDK: протокол Socket Mode, повторы Web API, помощник стриминга, загрузка файлов, проверка подписи | Первоисточник протокола для реализации на PHP |
| [slack-support-agent](../docs/notes/slack-support-agent.md) | [репозиторий](../references/bolt-python-support-agent/) | Официальный образец агента: манифест, сессии, статус, стрим, остановка, вкладка сообщений, обратная связь, правила показа хода работы | Образец агентского интерфейса Slack |
| [messengers-capabilities](../docs/notes/messengers-capabilities.md) | Telegram, Slack, WhatsApp Cloud API, MAX | Сравнение возможностей мессенджеров для общей модели мессенджера | Опора модели возможностей; WhatsApp и MAX — обзорно |
| [amphp-ssh](../docs/notes/amphp-ssh.md) | [репозиторий](../references/amphp-ssh/) | SSH-клиент на AMPHP: API, аутентификация, туннели, свой транспорт; чего в библиотеке нет | Основа SSH-инструмента; код не запускался |
| [amphp-vless](../docs/notes/amphp-vless.md) | [репозиторий](../references/amphp-vless/) | VLESS-клиент: транспорты, `vless-proxy`, произвольный TCP через туннель, ограничения | Основа маршрутов через VLESS; код не запускался |
| [ssh-mcp](../docs/notes/ssh-mcp.md) | [репозиторий](../references/ssh-mcp/) | MCP-сервер SSH: инструменты, классификация команд, политика, подтверждения, квоты, аудит и слабые места подхода | Образец политики команд и справка по MCP, которым пользуется Claude |
| [remote-connections](../docs/notes/remote-connections.md) | документация и репозитории аналогов (ссылки в конспекте) | Сравнение способов подключить машину к серверу: туннели, раннеры, узлы агентов, удалённый рабочий стол; что берём и что нет | Сводка исследования для машин; часть лицензий и чисел не проверена — отмечено |
| [chisel](../docs/notes/chisel.md) | [репозиторий](../references/chisel/) | Клиент на Go, звонящий наружу по WebSocket: цикл соединения и паузы, пинг, отпечаток сервера, белый список направлений, прокси для исходящего соединения | Ближайший образец клиента машины; SSH внутри WebSocket не берём |
| [yamux](../docs/notes/yamux.md) | [репозиторий](../references/yamux/) | Мультиплексор потоков: заголовок кадра, окна и их продление, пинг, очередь отправки, состояния потока | Образец управления потоком для своего протокола; библиотеку не подключаем |
| [progressive-disclosure](../docs/notes/progressive-disclosure.md) | статьи `docs/agentskills-*.md`, `docs/anthropic-agent-skills.md`, `docs/claude-code-skills.md`, `docs/claude-platform-agent-skills-*.md`, `docs/devin-*.md`, `docs/mcsee-*.md`, `docs/habr-codex-*.md`, `docs/mindstudio-*.md`, `docs/miaoshuyo-*.md`, `docs/colemedin-*.md` | Постепенное раскрытие скиллов: три уровня, места поиска и одноимённые скиллы, подгрузка по каталогам, бюджет списка, доверие | Опора скиллов машины и аудита раскрытия; первоисточники — спецификация, Anthropic, Claude Code, статьи их пересказывают |
| [remote-agents-enrolment](../docs/notes/remote-agents-enrolment.md) | статьи `docs/openclaw-*.md`, `docs/teleport-*.md`, `docs/meshcentral-*.md`, `docs/github-runner-registration.md`, `docs/claude-code-remote-control.md` | Регистрация устройств и узлов: одноразовые токены, обмен на ключ, вызов и подпись, два одобрения, список устройств и отзыв; согласие пользователя | Первоисточники для регистрации машин; статья Intel о согласии MeshCentral не скачана |
| [computer-use-api](../docs/notes/computer-use-api.md) | статьи `docs/anthropic-computer-use-tool.md`, `docs/openai-computer-use*.md`, `docs/gemini-computer-use.md`, `docs/openrouter-tool-results-images.md`, `docs/cua-computer-interface.md` | Инструменты computer use трёх провайдеров: действия, координаты, размеры снимка, изображение в результате инструмента | Основа инструмента экрана; передача изображения через OpenRouter Chat Completions вживую не проверена |
| [windows-shells](../docs/notes/windows-shells.md) | статьи `docs/powershell-*.md`, `docs/cmd-*.md` | Синтаксис PowerShell и CMD: что делает команду больше чем чтением, читающие команды, повышение прав, список недопустимых команд для Windows | Основа классификаторов CMD и PowerShell; списки команд — наши предложения, не утверждения справки |
| [telegram-mini-apps](../docs/notes/telegram-mini-apps.md) | страницы core.telegram.org/bots/webapps, docs.telegram-mini-apps.com, core.telegram.org/widgets/login (копий нет) | Запуск Mini App, проверка `initData` токеном бота и Ed25519, поля `WebAppInitData`; методы и события без скрипта Telegram; вход на сайте: ссылка на бота, прежний виджет, OpenID Connect | Первоисточник входа веб-приложения через Telegram (этап 9а); порядок ключей HMAC сверен по двум источникам |
| [anthropic-building-effective-agents](../docs/notes/anthropic-building-effective-agents.md) | [статья](../docs/anthropic-building-effective-agents.md) | Определения workflow/agent, каталог из пяти паттернов workflow и автономного агента, три принципа | Первоисточник терминологии; концептуально, без кода и цифр |
| [claude-cookbooks](../docs/notes/claude-cookbooks.md) | [репозиторий](../references/claude-cookbooks/) | Карта репозитория, разбор `patterns/agents/`, Agent SDK, Managed Agents, таблица «вопрос → файл» | Первоисточник с кодом; агентская часть (паттерны, Agent SDK, Managed Agents, память, компакция, стоимость) прочитана полностью, остальное обзорно |
| [claude-cookbook-orchestrator-workers](../docs/notes/claude-cookbook-orchestrator-workers.md) | [статья](../docs/claude-cookbook-orchestrator-workers.md) | Веб-версия ноутбука orchestrator-workers | Вводный пример; в копии нет кода — код в [ноутбуке](../references/claude-cookbooks/patterns/agents/orchestrator_workers.ipynb) |
| [swarms-orchestrator-worker-pattern](../docs/notes/swarms-orchestrator-worker-pattern.md) | [статья](../docs/swarms-orchestrator-worker-pattern.md) | `PhasedFanOutWorkflow`: план как валидируемый JSON, сотни субагентов, верификаторы | Глубоко, но про один продукт; блог вендора |
| [backendbytes-multi-agent-orchestrator-backend](../docs/notes/backendbytes-multi-agent-orchestrator-backend.md) | [статья](../docs/backendbytes-multi-agent-orchestrator-backend.md) | Оркестратор как бэкенд-компонент на Go: девять листингов | Самая инженерная статья; концепция и цифры — из Anthropic |
| [metacto-ai-agent-orchestration-patterns](../docs/notes/metacto-ai-agent-orchestration-patterns.md) | [статья](../docs/metacto-ai-agent-orchestration-patterns.md) | Четыре топологии, их отказы и ранние сигналы, пять вопросов для выбора | Обзор без своих данных и кода; явный маркетинг |
| [microsoft-azure-ai-agent-design-patterns](../docs/notes/microsoft-azure-ai-agent-design-patterns.md) | [статья](../docs/microsoft-azure-ai-agent-design-patterns.md) | Пять паттернов Azure, «когда избегать», сквозные требования | Вендорское руководство; самый широкий охват, без кода и цифр |
| [vantaige-orchestrator-workers-2026](../docs/notes/vantaige-orchestrator-workers-2026.md) | [статья](../docs/vantaige-orchestrator-workers-2026.md) | Паттерн на примере Claude Code: `.claude/agents/`, изоляция контекста | Пересказ Anthropic; неглубоко, SEO |
| [glukhov-multi-agent-orchestration-patterns](../docs/notes/glukhov-multi-agent-orchestration-patterns.md) | [статья](../docs/glukhov-multi-agent-orchestration-patterns.md) | Шесть паттернов по схеме «как работает / когда / как ломается», MAST, A2A, шесть диаграмм | Компиляция; цифры без источников, есть внутренние противоречия (перечислены в конспекте) |
| [compilenrun-agents-orchestrator-workers](../docs/notes/compilenrun-agents-orchestrator-workers.md) | [статья](../docs/compilenrun-agents-orchestrator-workers.md) | Сквозная реализация на Python: Plan → Execute → Review → Synthesize | Учебный материал, лучший по практике на Python; имена моделей и параметры API не проверены |
| [google-language-models-need-sleep](../docs/notes/google-language-models-need-sleep.md) | [arXiv 2606.03979](https://arxiv.org/abs/2606.03979), [arXiv 2504.13171](https://arxiv.org/abs/2504.13171) | «Сон» моделей: консолидация и «сновидения» Google, Sleep-time Compute Letta; что из них взято в сон памяти и что нет | Первоисточник идеи «проверять правку на задаче»; метод про веса, переносима методика; таблицы пересказаны, статьи не скачаны |
| — | [заглушка](../docs/plainenglish-langgraph-orchestrator-worker.md) | Built with LangGraph #31 | Не скачана (403), конспекта нет |
| Kimi Platform — Chat API, мышление, Messages API, кеш, ошибки, список моделей, баланс, подсчёт токенов, цены | [notes](../docs/notes/kimi-api.md) | `docs/kimi-platform-*.md` (9 статей) | [platform.kimi.ai](https://platform.kimi.ai/docs) |
| Kimi Code — обзор, условия, правила сообщества, FAQ, модели, справочник ошибок, подключение Hermes | [notes](../docs/notes/kimi-api.md) | `docs/kimi-code-*.md` (7 статей) | [kimi.com](https://www.kimi.com/code/docs/en/) |
| NVIDIA NIM — чат по моделям (Nemotron, DeepSeek, GLM, Kimi), опрос ответа 202, эмбеддинги, ранжирование, картинки, условия доступа, каталог речи | [notes](../docs/notes/nvidia-api.md) | `docs/nvidia-nim-*.md` (17 статей), `docs/nvidia-build-*.md` (2 статьи) | [docs.api.nvidia.com](https://docs.api.nvidia.com/nim/reference), [build.nvidia.com](https://build.nvidia.com) |

### По вопросам

| Вопрос | Куда идти |
|--------|-----------|
| Как устроить ядро агента: цикл, инструменты, контекст, состояние | [hermes-agent](../docs/notes/hermes-agent.md) |
| Как устроить мессенджер и Telegram-адаптер | [hermes-agent-gateway-security](../docs/notes/hermes-agent-gateway-security.md) |
| Как устроить адаптер Slack | [hermes-agent-slack](../docs/notes/hermes-agent-slack.md) (адаптер целиком), [slack-agents](../docs/notes/slack-agents.md) (API и лимиты), [python-slack-sdk](../docs/notes/python-slack-sdk.md) (Socket Mode, повторы, стрим), [slack-support-agent](../docs/notes/slack-support-agent.md) (агентский интерфейс) |
| Какие возможности мессенджеров учесть в общей модели мессенджера | [messengers-capabilities](../docs/notes/messengers-capabilities.md), [hermes-agent-gateway-security](../docs/notes/hermes-agent-gateway-security.md) (база адаптеров `base.py`) |
| Как устроить память: факты, поиск, доверие, версии, забывание | [hermes-plugin-holographic](../docs/notes/hermes-plugin-holographic.md), [hermes-agent-memory-skills](../docs/notes/hermes-agent-memory-skills.md) |
| Как консолидировать память в фоне | [hermes-dreaming](../docs/notes/hermes-dreaming.md), [claude-cookbooks](../docs/notes/claude-cookbooks.md) (dreaming с разделением ролей), [google-language-models-need-sleep](../docs/notes/google-language-models-need-sleep.md) (проверка правки на задаче, абляции, цена при равном качестве) |
| Как классифицировать команды и подтверждать опасные действия | [ssh-mcp](../docs/notes/ssh-mcp.md), [hermes-agent-gateway-security](../docs/notes/hermes-agent-gateway-security.md), [claude-cookbooks](../docs/notes/claude-cookbooks.md) (`CMA_gate_human_in_the_loop`) |
| Как работать с серверами по SSH, в том числе через VLESS | [amphp-ssh](../docs/notes/amphp-ssh.md), [amphp-vless](../docs/notes/amphp-vless.md) |
| Как подключить машину пользователя к агенту: регистрация, протокол, потоки | [remote-connections](../docs/notes/remote-connections.md) (сравнение и выбор), [remote-agents-enrolment](../docs/notes/remote-agents-enrolment.md) (коды, ключи, одобрение), [chisel](../docs/notes/chisel.md) (клиент на Go), [yamux](../docs/notes/yamux.md) (окна потоков), [kimi-code](../docs/notes/kimi-code.md) (remote-control, удалённый исполнитель) |
| Как классифицировать команды CMD и PowerShell | [windows-shells](../docs/notes/windows-shells.md), затем [ssh-mcp](../docs/notes/ssh-mcp.md) (история обходов классификатора) |
| Как дать модели экран и ввод (computer use) | [computer-use-api](../docs/notes/computer-use-api.md), [hermes-agent-gateway-security](../docs/notes/hermes-agent-gateway-security.md) (инструмент, запретные клавиши, аренда управления) |
| Как устроить клиент для рабочего стола | [hermes-agent-ui](../docs/notes/hermes-agent-ui.md) (один интерфейс в Electron и в браузере, протокол, плитка панелей, вид «консоль»), [kimi-code](../docs/notes/kimi-code.md) (приложение на Electron и его связь с сервером), [remote-agents-enrolment](../docs/notes/remote-agents-enrolment.md) (доверенные устройства) |
| Как устроить обозреватель файлов и git в клиентском приложении | [hermes-agent-ui](../docs/notes/hermes-agent-ui.md) (раздел 8: дерево, обновление, обзор изменений, безопасный git), [kimi-code](../docs/notes/kimi-code.md) (раздел 12: границы корня, пределы списка и diff), [file-icons-atom](../docs/notes/file-icons-atom.md) (значки), [codemirror](../docs/notes/codemirror.md) (просмотр и правка текста); форматы git — статьи `docs/git-*.md` |
| Как подключить модель по подписке | [hermes-claude-subscription-directsdk](../docs/notes/hermes-claude-subscription-directsdk.md) (Claude через официальный Claude Code), [hermes-agent](../docs/notes/hermes-agent.md) (режим OAuth адаптера Anthropic — что не берём и почему) |
| Как подключить модели Google по ключу | [hermes-agent](../docs/notes/hermes-agent.md) (дополнение о провайдерах `gemini` и `vertex`), [gemini-api-cli](../docs/notes/gemini-api-cli.md) (запросы, ошибки, повторы) |
| Как подключить подписку Google | [hermes-antigravity-agy](../docs/notes/hermes-antigravity-agy.md) (конструкция «процесс на вызов»), [hermes-antigravity-subscription](../docs/notes/hermes-antigravity-subscription.md) (факты о свежем `agy`), [hermes-claude-subscription-directsdk](../docs/notes/hermes-claude-subscription-directsdk.md) (исходный образец схемы) |
| Инструменты медиа Gemini | [gemini-api-cli](../docs/notes/gemini-api-cli.md) |
| Как подключить Kimi по ключу провайдера | [kimi-api](../docs/notes/kimi-api.md) (адреса, мышление, ошибки), [hermes-agent](../docs/notes/hermes-agent.md) (дополнение о Kimi и Moonshot), [kimi-code](../docs/notes/kimi-code.md) (разбор `/models`, схемы) |
| Как подключить подписку Kimi Code | [kimi-api](../docs/notes/kimi-api.md) (условия подписки, ошибки квоты), [kimi-code](../docs/notes/kimi-code.md) (квота `/usages`, регионы, чего не берём) |
| Как подключить модели NVIDIA | [nvidia-api](../docs/notes/nvidia-api.md) (схемы, усилие по семействам, 202, условия), [hermes-agent](../docs/notes/hermes-agent.md) (дополнение о NVIDIA NIM) |
| Как распознавать речь на своей машине (запись и поток) | [parakeet](../docs/notes/parakeet.md) |
| Как узнать, кто говорит и чей это голос | [speaker-recognition](../docs/notes/speaker-recognition.md) |
| Как распознавать речь на устройстве пользователя | [tinyasr](../docs/notes/tinyasr.md) |
| Как нескольким запускам делить один браузер и передать вкладку человеку | [browser-harness](../docs/notes/browser-harness.md) |
| Как вести разговор с агентом голосом | [hermes-agent-voice](../docs/notes/hermes-agent-voice.md) |
| Как устроить скиллы, MCP и самоулучшение | [hermes-agent-memory-skills](../docs/notes/hermes-agent-memory-skills.md), [claude-cookbooks](../docs/notes/claude-cookbooks.md) |
| Как раскрывать скиллы постепенно, из каких мест их собирать и кто важнее при одном имени | [progressive-disclosure](../docs/notes/progressive-disclosure.md), [hermes-agent-memory-skills](../docs/notes/hermes-agent-memory-skills.md) (раздел 6: места, доверие корню проекта, карантин) |
| Как версионировать промпты и ограничивать расходы | [claude-cookbooks](../docs/notes/claude-cookbooks.md) (`CMA_prompt_versioning_and_rollback`, `CMA_cap_session_spend`) |
| Что такое workflow, agent, какие бывают паттерны | [anthropic](../docs/notes/anthropic-building-effective-agents.md) → затем [microsoft-azure](../docs/notes/microsoft-azure-ai-agent-design-patterns.md) и [glukhov](../docs/notes/glukhov-multi-agent-orchestration-patterns.md) для других классификаций |
| Нужна ли мультиагентность вообще | [backendbytes](../docs/notes/backendbytes-multi-agent-orchestrator-backend.md) (три оси отказа одного агента, чек-лист из пяти «да»), [microsoft-azure](../docs/notes/microsoft-azure-ai-agent-design-patterns.md) (уровни сложности), [glukhov](../docs/notes/glukhov-multi-agent-orchestration-patterns.md) (четыре условия перехода) |
| Какую топологию выбрать | [metacto](../docs/notes/metacto-ai-agent-orchestration-patterns.md) (пять вопросов), [glukhov](../docs/notes/glukhov-multi-agent-orchestration-patterns.md) (decision framework), [claude-cookbooks](../docs/notes/claude-cookbooks.md) (агент / субагенты / workflow — `08_Dynamic_workflows`) |
| Как реализовать orchestrator-workers на Python | [compilenrun](../docs/notes/compilenrun-agents-orchestrator-workers.md), минимальный вариант — [claude-cookbooks](../docs/notes/claude-cookbooks.md) (`orchestrator_workers.ipynb`, с перечнем его дефектов) |
| Как реализовать на Go, с бюджетом, таймаутами, ретраями | [backendbytes](../docs/notes/backendbytes-multi-agent-orchestrator-backend.md) |
| Как писать задание субагенту (brief) | [compilenrun](../docs/notes/compilenrun-agents-orchestrator-workers.md), [claude-cookbooks](../docs/notes/claude-cookbooks.md) (`prompts/research_lead_agent.md`, `CMA_plan_big_execute_small`) |
| Как валидировать план до запуска, масштаб в сотни субагентов | [swarms](../docs/notes/swarms-orchestrator-worker-pattern.md) |
| Как устроить верификацию и оценку | [claude-cookbooks](../docs/notes/claude-cookbooks.md) (outcome grader, evaluator-optimizer), [swarms](../docs/notes/swarms-orchestrator-worker-pattern.md) (верификаторы), [microsoft-azure](../docs/notes/microsoft-azure-ai-agent-design-patterns.md) (maker-checker) |
| Как ломаются мультиагентные системы и по каким сигналам это видно | [metacto](../docs/notes/metacto-ai-agent-orchestration-patterns.md), [glukhov](../docs/notes/glukhov-multi-agent-orchestration-patterns.md) (MAST), [backendbytes](../docs/notes/backendbytes-multi-agent-orchestrator-backend.md) |
| Сколько это стоит и как экономить | [backendbytes](../docs/notes/backendbytes-multi-agent-orchestrator-backend.md) (4× / 15×), [claude-cookbooks](../docs/notes/claude-cookbooks.md) (`CMA_plan_big_execute_small`, `cost_optimization`), [glukhov](../docs/notes/glukhov-multi-agent-orchestration-patterns.md) (множители по паттернам, без источников) |
| Управление контекстом, компакция, память | [claude-cookbooks](../docs/notes/claude-cookbooks.md) (`tool_use/context_engineering`, memory) |
| Наблюдаемость | [backendbytes](../docs/notes/backendbytes-multi-agent-orchestrator-backend.md) (OpenTelemetry, метрики), [glukhov](../docs/notes/glukhov-multi-agent-orchestration-patterns.md), [swarms](../docs/notes/swarms-orchestrator-worker-pattern.md) (`last_plan`, `last_run`, `usage`) |
| Безопасность, least privilege, участие человека | [microsoft-azure](../docs/notes/microsoft-azure-ai-agent-design-patterns.md), [claude-cookbooks](../docs/notes/claude-cookbooks.md) (хуки, `CMA_gate_human_in_the_loop`, разграничение инструментов) |
| Субагенты в Claude Code и Agent SDK, Managed Agents | [claude-cookbooks](../docs/notes/claude-cookbooks.md), [vantaige](../docs/notes/vantaige-orchestrator-workers-2026.md) (`.claude/agents/`) |
| Межсервисное взаимодействие агентов (A2A), выбор фреймворка | [glukhov](../docs/notes/glukhov-multi-agent-orchestration-patterns.md), [microsoft-azure](../docs/notes/microsoft-azure-ai-agent-design-patterns.md) |

## Материалы: где что лежит

Версии сабмодулей и журнал их обновлений — в [references/README.md](../references/README.md).

### Референсные репозитории (`references/`, git-сабмодули)

Версии и журнал обновлений — в [references/README.md](../references/README.md).

| Репозиторий | Зачем проекту | Конспект | Локальная копия |
|-------------|---------------|----------|-----------------|
| [NousResearch/hermes-agent](https://github.com/NousResearch/hermes-agent) | Образец ядра: агентский цикл, инструменты, делегирование, шлюз, подтверждения, скиллы | [ядро](../docs/notes/hermes-agent.md), [память и скиллы](../docs/notes/hermes-agent-memory-skills.md), [шлюз и безопасность](../docs/notes/hermes-agent-gateway-security.md) | [references/hermes-agent/](../references/hermes-agent/) |
| [itpartypattaya/hermes-plugin-holographic](https://github.com/itpartypattaya/hermes-plugin-holographic) | Образец памяти: хранилище фактов, поиск, доверие, история версий | [docs/notes/hermes-plugin-holographic.md](../docs/notes/hermes-plugin-holographic.md) | [references/hermes-plugin-holographic/](../references/hermes-plugin-holographic/) |
| [itpartypattaya/hermes-dreaming](https://github.com/itpartypattaya/hermes-dreaming) | Образец фоновой консолидации памяти | [docs/notes/hermes-dreaming.md](../docs/notes/hermes-dreaming.md) | [references/hermes-dreaming/](../references/hermes-dreaming/) |
| [NousResearch/hermes-official-plugins](https://github.com/NousResearch/hermes-official-plugins) | Образец подключения Claude по подписке (плагин `claude-subscription-directsdk`) | [docs/notes/hermes-claude-subscription-directsdk.md](../docs/notes/hermes-claude-subscription-directsdk.md) | [references/hermes-official-plugins/](../references/hermes-official-plugins/) |
| [google-gemini/gemini-api-cli](https://github.com/google-gemini/gemini-api-cli) | Клиент Gemini API по ключу: основа MCP `gemini-api` | [docs/notes/gemini-api-cli.md](../docs/notes/gemini-api-cli.md) | [references/gemini-api-cli/](../references/gemini-api-cli/) |
| [soyelmismo/hermes-antigravity-subscription](https://github.com/soyelmismo/hermes-antigravity-subscription) | Факты о свежем `agy` для сервиса подписки Google | [docs/notes/hermes-antigravity-subscription.md](../docs/notes/hermes-antigravity-subscription.md) | [references/hermes-antigravity-subscription/](../references/hermes-antigravity-subscription/) |
| [Realtyxxx/hermes-plugin-antigravity-agy](https://github.com/Realtyxxx/hermes-plugin-antigravity-agy) | Образец конструкции «один процесс `agy` на вызов» (не поддерживается) | [docs/notes/hermes-antigravity-agy.md](../docs/notes/hermes-antigravity-agy.md) | [references/hermes-plugin-antigravity-agy/](../references/hermes-plugin-antigravity-agy/) |
| [MoonshotAI/kimi-code](https://github.com/MoonshotAI/kimi-code) | Официальный клиент Kimi Code: факты для провайдеров `moonshot:` и `kimi:` | [docs/notes/kimi-code.md](../docs/notes/kimi-code.md) | [references/kimi-code/](../references/kimi-code/) |
| [file-icons/atom](https://github.com/file-icons/atom) | Таблица значков файлов и шрифты для обозревателя файлов | [docs/notes/file-icons-atom.md](../docs/notes/file-icons-atom.md) | [clients/ui/references/file-icons-atom/](../clients/ui/references/file-icons-atom/) (референс модуля `mercurius-ui`) |
| [codemirror](https://github.com/codemirror) (`view`, `state`, `commands`, `merge`) | Образец своего редактора: приёмы показа, ввода и сравнения | [docs/notes/codemirror.md](../docs/notes/codemirror.md) | [clients/ui/packages/editor/references/](../clients/ui/packages/editor/references/) (референс модуля `mercurius-editor`) |
| [slackapi/python-slack-sdk](https://github.com/slackapi/python-slack-sdk) | Официальный SDK Slack: протокол Socket Mode, повторы, стрим — для адаптера на PHP | [docs/notes/python-slack-sdk.md](../docs/notes/python-slack-sdk.md) | [references/python-slack-sdk/](../references/python-slack-sdk/) |
| [slack-samples/bolt-python-support-agent](https://github.com/slack-samples/bolt-python-support-agent) | Официальный образец агента Slack: сессии, статус, стрим, обратная связь | [docs/notes/slack-support-agent.md](../docs/notes/slack-support-agent.md) | [references/bolt-python-support-agent/](../references/bolt-python-support-agent/) |
| [jpillora/chisel](https://github.com/jpillora/chisel) | Образец клиента на Go, звонящего наружу по WebSocket: туннели, закрепление отпечатка, повтор соединения — для машин | [docs/notes/chisel.md](../docs/notes/chisel.md) | [references/chisel/](../references/chisel/) |
| [hashicorp/yamux](https://github.com/hashicorp/yamux) | Образец мультиплексора: окна потоков и их продление — для двоичных потоков протокола машин | [docs/notes/yamux.md](../docs/notes/yamux.md) | [references/yamux/](../references/yamux/) |
| [rekryt/amphp-ssh](https://github.com/rekryt/amphp-ssh) | Асинхронный SSH-клиент — основа SSH-инструмента агента | [docs/notes/amphp-ssh.md](../docs/notes/amphp-ssh.md) | [references/amphp-ssh/](../references/amphp-ssh/) |
| [rekryt/amphp-vless](https://github.com/rekryt/amphp-vless) | Асинхронный VLESS-клиент — исходящие соединения через VLESS | [docs/notes/amphp-vless.md](../docs/notes/amphp-vless.md) | [references/amphp-vless/](../references/amphp-vless/) |
| [tufantunc/ssh-mcp](https://github.com/tufantunc/ssh-mcp) | Образец политики команд, подтверждений и аудита для SSH | [docs/notes/ssh-mcp.md](../docs/notes/ssh-mcp.md) | [references/ssh-mcp/](../references/ssh-mcp/) |
| [anthropics/claude-cookbooks](https://github.com/anthropics/claude-cookbooks) | Паттерны агентов, работа с контекстом, памятью, субагентами | [docs/notes/claude-cookbooks.md](../docs/notes/claude-cookbooks.md) | [references/claude-cookbooks/](../references/claude-cookbooks/) |
| [altunenes/parakeet-rs](https://github.com/altunenes/parakeet-rs) | Движок сервисов `parakeet` и `voiceprint`: Parakeet, Nemotron, Sortformer на ONNX | [docs/notes/parakeet.md](../docs/notes/parakeet.md) | [services/parakeet/references/parakeet-rs/](../services/parakeet/references/parakeet-rs/) |
| [collectiveai-team/coro](https://github.com/collectiveai-team/coro) | Склейка слов с говорящими, форма ответа с говорящими, лицензии моделей голосов | [docs/notes/speaker-recognition.md](../docs/notes/speaker-recognition.md) | [services/voiceprint/references/coro/](../services/voiceprint/references/coro/) |
| [dkaraush/tinyasr](https://github.com/dkaraush/tinyasr) | Движок и модели локальной диктовки | [docs/notes/tinyasr.md](../docs/notes/tinyasr.md) | [clients/tinyasr/references/tinyasr/](../clients/tinyasr/references/tinyasr/) |
| [browser-use/browser-harness](https://github.com/browser-use/browser-harness) | Образец вкладок с хозяином для сервиса `browser`: демон на одно соединение CDP и много агентов | [docs/notes/browser-harness.md](../docs/notes/browser-harness.md) | [services/browser/references/browser-harness/](../services/browser/references/browser-harness/) |
| [browser-use/browser-use](https://github.com/browser-use/browser-use) | Библиотека и CLI поверх browser-harness, браузерный инструмент hermes: описание инструмента для модели, снимок страницы | [docs/notes/browser-harness.md](../docs/notes/browser-harness.md) | [services/browser/references/browser-use/](../services/browser/references/browser-use/) |
| [Rebel028/tinyasr-server](https://github.com/Rebel028/tinyasr-server) | Обвязка сессии tinyasr: очередь звука, поток | [docs/notes/tinyasr.md](../docs/notes/tinyasr.md) | [clients/tinyasr/references/tinyasr-server/](../clients/tinyasr/references/tinyasr-server/) |

### Статьи (`docs/`)

| Материал | Конспект | Локальная копия | Оригинал |
|----------|----------|-----------------|----------|
| Документация git 2.52.0: `git status` (формат porcelain v2), форматы вывода `git log`, `git update-ref`, `git stash` | — (читаются напрямую; куда смотреть — [обозреватель файлов](client-app.md#git-в-обозревателе), [снимки](scheduler.md#снимки-в-настоящем-репозитории)) | [git-status](../docs/git-status.md), [git-log-pretty-formats](../docs/git-log-pretty-formats.md), [git-update-ref](../docs/git-update-ref.md), [git-stash](../docs/git-stash.md) | [git-scm.com](https://git-scm.com/docs) |
| Anthropic — Building effective AI agents | [notes](../docs/notes/anthropic-building-effective-agents.md) | [docs](../docs/anthropic-building-effective-agents.md) | [anthropic.com](https://www.anthropic.com/research/building-effective-agents) |
| Claude Cookbook — Orchestrator-Workers | [notes](../docs/notes/claude-cookbook-orchestrator-workers.md) | [docs](../docs/claude-cookbook-orchestrator-workers.md) | [platform.claude.com](https://platform.claude.com/cookbook/patterns-agents-orchestrator-workers) |
| Swarms — Orchestrator-Worker Pattern for LLM Agents | [notes](../docs/notes/swarms-orchestrator-worker-pattern.md) | [docs](../docs/swarms-orchestrator-worker-pattern.md) | [swarms.ai](https://www.swarms.ai/blog/orchestrator-worker-pattern-llm-agents) |
| BackendBytes — Multi-agent orchestrator backend | [notes](../docs/notes/backendbytes-multi-agent-orchestrator-backend.md) | [docs](../docs/backendbytes-multi-agent-orchestrator-backend.md) | [backendbytes.com](https://backendbytes.com/articles/multi-agent-orchestrator-backend/) |
| MetaCTO — AI agent orchestration patterns | [notes](../docs/notes/metacto-ai-agent-orchestration-patterns.md) | [docs](../docs/metacto-ai-agent-orchestration-patterns.md) | [metacto.com](https://www.metacto.com/blogs/ai-agent-orchestration-patterns) |
| Microsoft Azure — AI agent orchestration patterns | [notes](../docs/notes/microsoft-azure-ai-agent-design-patterns.md) | [docs](../docs/microsoft-azure-ai-agent-design-patterns.md) | [learn.microsoft.com](https://learn.microsoft.com/en-us/azure/architecture/ai-ml/guide/ai-agent-design-patterns) |
| Vantaige — Orchestrator-workers multi-agent pattern (2026) | [notes](../docs/notes/vantaige-orchestrator-workers-2026.md) | [docs](../docs/vantaige-orchestrator-workers-2026.md) | [vantaige.io](https://vantaige.io/blog/orchestrator-workers-multi-agent-pattern-2026) |
| Glukhov — Multi-agent orchestration patterns | [notes](../docs/notes/glukhov-multi-agent-orchestration-patterns.md) | [docs](../docs/glukhov-multi-agent-orchestration-patterns.md) | [glukhov.org](https://www.glukhov.org/ai-systems/architecture/multi-agent-orchestration-patterns/) |
| CompileNRun — Orchestrator-Workers | [notes](../docs/notes/compilenrun-agents-orchestrator-workers.md) | [docs](../docs/compilenrun-agents-orchestrator-workers.md) | [compilenrun.com](https://www.compilenrun.com/docs/ai/agents/agents-multi-agent-systems/agents-orchestrator-workers/) |
| Built with LangGraph #31 — не скачана (403) | — | [заглушка](../docs/plainenglish-langgraph-orchestrator-worker.md) | [ai.plainenglish.io](https://ai.plainenglish.io/built-with-langgraph-31-orchestrator-worker-design-pattern-aa4ed663fc17) |
| Slack — агенты, Events API и Socket Mode, методы `chat.*`, `agents.sessions.*`, `assistant.threads.*`, файлы, события, Block Kit, интерактив, лимиты, токены, манифест, песочницы (71 страница) | [notes](../docs/notes/slack-agents.md) | `docs/slack-*.md` | [docs.slack.dev](https://docs.slack.dev/ai/) |
| OpenClaw — рукопожатие шлюза, вход устройств, сопряжение узлов (5 страниц) | [notes](../docs/notes/remote-agents-enrolment.md) | `docs/openclaw-*.md` | [docs.openclaw.ai](https://docs.openclaw.ai/) |
| Teleport — устройство агентов, способы присоединения | [notes](../docs/notes/remote-agents-enrolment.md) | `docs/teleport-*.md` | [goteleport.com](https://goteleport.com/docs/) |
| MeshCentral — устройство, вкладки устройства, настройки согласия (выдержка схемы настроек); статья Intel о согласии — заглушка (403) | [notes](../docs/notes/remote-agents-enrolment.md) | `docs/meshcentral-*.md` | [docs.meshcentral.com](https://docs.meshcentral.com/) |
| GitHub — регистрация раннера, разовые раннеры | [notes](../docs/notes/remote-agents-enrolment.md) | [docs](../docs/github-runner-registration.md) | [docs.github.com](https://docs.github.com/en/rest/actions/self-hosted-runners) |
| Agent Skills — спецификация и обзор стандарта | [notes](../docs/notes/progressive-disclosure.md) | `docs/agentskills-*.md` | [agentskills.io](https://agentskills.io/specification) |
| Anthropic — Equipping agents for the real world with Agent Skills | [notes](../docs/notes/progressive-disclosure.md) | [docs](../docs/anthropic-agent-skills.md) | [anthropic.com](https://www.anthropic.com/engineering/equipping-agents-for-the-real-world-with-agent-skills) |
| Claude Code — скиллы; Claude Platform — обзор Agent Skills и правила написания | [notes](../docs/notes/progressive-disclosure.md) | [docs](../docs/claude-code-skills.md), `docs/claude-platform-agent-skills-*.md` | [code.claude.com](https://code.claude.com/docs/en/skills), [platform.claude.com](https://platform.claude.com/docs/en/agents-and-tools/agent-skills/overview) |
| Devin CLI — скиллы и чтение настроек других инструментов | [notes](../docs/notes/progressive-disclosure.md) | `docs/devin-*.md` | [docs.devin.ai](https://docs.devin.ai/cli/extensibility/skills/overview) |
| Статьи о постепенном раскрытии: mcsee, Habr (Codex Skills), MindStudio, miaoshuyo, база знаний Cole Medin (3 страницы) | [notes](../docs/notes/progressive-disclosure.md) | `docs/mcsee-*.md`, `docs/habr-codex-*.md`, `docs/mindstudio-*.md`, `docs/miaoshuyo-*.md`, `docs/colemedin-*.md` | [dev.to](https://dev.to/mcsee/ai-coding-tip-013-use-progressive-disclosure-102a), [habr.com](https://habr.com/ru/articles/984916/), [mindstudio.ai](https://www.mindstudio.ai/blog/progressive-disclosure-ai-agent-skill-design), [github.com](https://github.com/coleam00/cole-medin-knowledge-base) |
| Claude Code — Remote Control | [notes](../docs/notes/remote-agents-enrolment.md) | [docs](../docs/claude-code-remote-control.md) | [code.claude.com](https://code.claude.com/docs/en/remote-control) |
| Computer use — Anthropic, OpenAI (3 страницы), Gemini; изображения в результатах инструментов OpenRouter; интерфейс Cua Driver | [notes](../docs/notes/computer-use-api.md) | `docs/anthropic-computer-use-tool.md`, `docs/openai-computer-use*.md`, `docs/gemini-computer-use.md`, `docs/openrouter-tool-results-images.md`, `docs/cua-computer-interface.md` | сайты провайдеров (ссылки в статьях) |
| PowerShell и CMD — справка по синтаксису и командам | [notes](../docs/notes/windows-shells.md) | `docs/powershell-*.md`, `docs/cmd-*.md` | [learn.microsoft.com](https://learn.microsoft.com/powershell/) |
| NVIDIA и Cohere — карточки моделей речи и диаризации (Parakeet TDT v3, Unified ASR, Multitalker, Sortformer v2.1, Nemotron-3 Diarization, Canary, Cohere Transcribe Nano), матрица поддержки Speech NIM; лицензии NVIDIA Open Model License и OpenMDW-1.1 | [parakeet](../docs/notes/parakeet.md), [speaker-recognition](../docs/notes/speaker-recognition.md) | `docs/nvidia-hf-*.md`, `docs/cohere-hf-*.md`, `docs/nvidia-nim-speech-asr-support-matrix.md`, `docs/nvidia-open-model-license.md`, `docs/openmdw-license-1.1.md` | [huggingface.co](https://huggingface.co/nvidia) |
| sherpa-onnx — отпечатки голоса (Rust API, список моделей), модели NeMo | [speaker-recognition](../docs/notes/speaker-recognition.md) | `docs/sherpa-onnx-*.md` | [k2-fsa.github.io](https://k2-fsa.github.io/sherpa/onnx/) |

## Ключевые выводы

Выводы 1–16 сведены из конспектов статей об оркестрации; в скобках — где это сказано. Большинство статей пересказывает
«Building effective agents» Anthropic, поэтому совпадение нескольких источников часто означает один
первоисточник, а не независимое подтверждение.

1. **Мультиагентность — не выбор по умолчанию.** Большинство источников требуют начинать с одного вызова или одного
   агента и усложнять только при измеримой пользе. Плата одна и та же: задержка, стоимость, новые режимы отказа,
   сложность отладки. Траектория: один агент → фиксированный пайплайн → оркестратор (anthropic, backendbytes,
   microsoft-azure, glukhov, metacto).
2. **Orchestrator-workers нужен, когда подзадачи нельзя задать заранее** (MetaCTO,
   `docs/metacto-ai-agent-orchestration-patterns.md:L158`, ставит границу иначе: orchestrator-worker — когда весь план
   можно задать до запуска, supervisor — когда план меняется по ходу; расхождение в терминах, не в сути). Если состав и
   число подзадач известны до запуска, дешевле и предсказуемее обычная параллелизация в коде. Это единственный критерий,
   в котором сходятся почти все (anthropic, cookbook, swarms, vantaige, compilenrun). Исключение — glukhov, который
   рекомендует паттерн и для «известной декомпозиции».
3. **Главный вопрос архитектуры — кто держит план.** Модель ход за ходом (агент, субагенты, supervisor) или
   детерминированный код (workflow, план-данные). Orchestrator-worker планирует один раз до запуска, supervisor
   перепланирует после каждого шага — это разные паттерны с разной стоимостью (claude-cookbooks, metacto, swarms,
   compilenrun).
4. **Ценность паттерна — изоляция контекста, а не параллелизм.** Субагент читает много и возвращает сжатую выжимку
   (порядка 50K токенов на входе, 2K на выходе). Узкое место системы — контекст оркестратора, поэтому наверх идут сводки
   или структурированные результаты, а не транскрипты (backendbytes, vantaige, claude-cookbooks, glukhov).
5. **Задание субагенту — весь его мир.** Субагент не видит разговора с пользователем. Brief должен содержать цель, контекст,
   формат вывода, границы и инструменты; границы исключают дублирование работы (compilenrun, claude-cookbooks).
6. **Промпт просит, код гарантирует.** Лимиты на число субагентов, ходов, раундов, токенов и время задаются в коде или на
   платформе. Проверка бюджета в цикле диспетчеризации не работает — нужен атомарный резерв внутри субагента (compilenrun,
   backendbytes, swarms, claude-cookbooks).
7. **Отказ субагента — значение, а не исключение.** Один упавший субагент не должен ронять запуск; результат возвращается
   частичным, с явным перечнем пробелов. Ретраи — только для транзиентных ошибок и с ключом идемпотентности
   (backendbytes, swarms, compilenrun).
8. **План лучше делать данными и проверять до запуска.** JSON со схемой и валидацией надёжнее XML с разбором
   регулярками; качество плана — единая точка отказа всей системы (swarms, cookbook, glukhov, compilenrun).
9. **Верификация должна быть структурной.** Инструкция «перепроверь себя» под давлением контекста пропускается,
   отдельный проверяющий с чистым контекстом — нет. Проверяющий по умолчанию склонен одобрять, поэтому рубрика требует
   доказательств; проверяется только то, что в неё включено (claude-cookbooks, swarms, microsoft-azure, glukhov).
10. **Синтез — не конкатенация.** Оркестратор должен разрешать противоречия между субагентами. В учебном ноутбуке cookbook
    синтеза нет вовсе, и субагенты в его примере противоречат друг другу (vantaige, glukhov, compilenrun,
    claude-cookbook-orchestrator-workers).
11. **Сильная модель — на план, проверку и синтез, дешёвая — на массовую работу.** В замере из cookbook 84–98% входных
    токенов шли по ставке дешёвого субагента. У дробления есть оптимум: каждый поток несёт фиксированные накладные
    расходы, и слишком мелкая нарезка увеличивает счёт (claude-cookbooks, swarms, compilenrun, vantaige).
12. **Стоимость высока и плохо сопоставима между источниками.** Данные Anthropic: около 4× токенов чата у одного агента
    и около 15× у мультиагентной системы. Множители glukhov (2–3× для orchestrator-worker) даны без источников и от
    другой базы (backendbytes, compilenrun, glukhov).
13. **Параллельные субагенты безопасны на чтении.** Параллельные правки конфликтуют, общее изменяемое состояние —
    антипаттерн (compilenrun, microsoft-azure). Vantaige при этом приводит «по субагенту на файл» как норму — см.
    [расхождения](#расхождения-между-источниками).
14. **Инструменты важнее промпта.** Описания инструментов и их разграничение по ролям дают больше, чем длинный системный
    промпт; ограниченный набор инструментов — ещё и граница безопасности (anthropic, claude-cookbooks, microsoft-azure).
15. **Наблюдаемость закладывается с первого дня.** Первым в журнал пишется план; дальше — свой шаг трассы (span) на каждого субагента, токены по
    агентам, доля токенов оркестратора как ранний сигнал перегруза (vantaige, backendbytes, metacto, glukhov).
16. **Реальные системы комбинируют паттерны.** Топология, механизм исполнения (конечный автомат, durable execution) и
    транспорт (один процесс или A2A) — независимые решения (microsoft-azure, glukhov, metacto).

### Выводы из референсов для Меркуриуса

Получены из конспектов референсных репозиториев; продолжают нумерацию.

17. **Любое действие агента идёт через один конвейер:** очистка → проверка → политика → подтверждение → квота → запуск →
    журнал. Одна и та же строка описания действия видна политике, человеку и журналу (ssh-mcp).
18. **«Безопасно по умолчанию» не работает.** В `ssh-mcp` всё нераспознанное считается безопасным, и за пять версий
    подряд вышло пять исправлений одного вида: опасная команда в непривычном написании. Интерактивная сессия обходит
    классификацию вовсе (ssh-mcp).
19. **Запрет, записанный только в промпте, — не запрет.** В трёх примерах Anthropic ограничение держится на тексте, а
    обработчик действие выполнит. Проверка должна стоять в инструменте (claude-cookbooks).
20. **Подтверждение — приостановленный вызов инструмента.** Его идентификатор — токен возобновления: кладётся в кнопку,
    ожидание живёт в журнале и переживает перезапуск (claude-cookbooks).
21. **Каждому ограничителю нужна пара «стоп и сигнал».** Потолок расходов — пауза, а не ошибка: после поднятия лимита
    работа продолжается. Стоп без сигнала обрывает молча (claude-cookbooks).
22. **Память — хранилище атомарных фактов**, а не журнал разговоров: у факта доверие, происхождение (сказано,
    подтверждено, выведено агентом), источник и история версий (hermes-plugin-holographic).
23. **В промпт идёт не «топ похожих», а то, что прошло гейт релевантности.** Болтовня не вспоминает ничего; вспомненное
    помечается как данные, а не инструкции, и проверяется и при записи, и на выходе (hermes-plugin-holographic).
24. **Поиск по памяти в первую очередь лексический.** Качество держится на анализе слов (стемы, однокоренные, ключевые
    слова, которые агент дописывает при записи), а не на векторах: HRR — одно из трёх слагаемых оценки, эмбеддинги
    выключены по умолчанию (hermes-plugin-holographic).
25. **Память меняется пятью разными действиями, а не перезаписью:** изменить, завершить, исправить, слить, забыть.
    Забывание окончательное, с отпечатками, чтобы фоновые задачи не вернули забытое (hermes-plugin-holographic).
26. **В консолидации код считает, модель формулирует, человек решает спорное.** Отбор, оценки, пороги и паузы — чистая
    функция без модели; нет работы — модель не запускается (hermes-dreaming).
27. **Подтверждают только люди.** Долговременной памяти заслуживает то, что человек повторял в разные дни; машинный
    текст и выводы агента подтверждением не считаются (hermes-dreaming).
28. **Память — канал внедрения инструкций во все будущие сессии.** Консолидатору не дают сеть и оболочку, рабочие сессии
    читают память без права записи (claude-cookbooks, hermes-dreaming).
29. **Версия промпта неизменяема, меняется только указатель на неё.** Продвижение — смена номера после проверки, откат —
    возврат номера; оценку считать по категориям задач (claude-cookbooks).
30. **Кеш промпта — первый рычаг стоимости.** Изменчивое идёт в хвост; модель и набор инструментов посреди сессии не
    меняются; живые числа в системном блоке ломают кеш (claude-cookbooks, hermes-plugin-holographic).
31. **Сетевой слой строится вокруг одного интерфейса — `SocketConnector`.** Через него стыкуются VLESS, прокси и SSH,
    включая SSH поверх VLESS (amphp-vless, amphp-ssh).
32. **У библиотек есть пробелы, которые закрываем сами:** в `amphp-ssh` нет SFTP, таймаутов, keepalive, пула и надёжной
    остановки команды; `amphp-vless` не поддерживает REALITY и Vision и не содержит клиентов HTTP- и SOCKS5-прокси
    (amphp-ssh, amphp-vless).

### Выводы из эксплуатации

Что показала работа на сервере (2026-11-16), в дополнение к выводам из материалов:

- **Дешёвые модели многословнее:** на замере делегирования они потратили почти вдвое больше токенов, чем сильная модель;
  экономия идёт от цены токена, а не от их числа.
- **Записи каталога `:batch` и семейства только для `/v1/responses`** (codex, `-pro`) не годятся для интерактивного
  запуска — их нельзя выбирать.
- **Зависание провайдера:** OpenRouter держит соединение keep-alive-комментариями, а ответа нет минутами; таймаут
  тишины по байтам этого не видит — нужен таймаут по событиям потока.
- **Выдуманное действие** (2026-11-17): glm-5.3-flash ответил «задача добавлена со сроком», не вызвав
  `project_edit`, — в базе ничего не появилось. После правила в системном промпте (v4, по образцу hermes
  `TOOL_USE_ENFORCEMENT_GUIDANCE`) та же просьба выполнена вызовом инструмента. Проверять итог по базе или трассе, а
  не по ответу модели.
- **Доля делегирования** за первые дни — 21% запусков: простые задачи агент решает сам.
- **Сравнение «одна модель против нескольких»** честно только при равной строгости: несколько прогонов, общий
  судья (cookbook, идеи 10 и 44); замер делегирования — четыре простые задачи по одному прогону, предварительный.

## Расхождения между источниками

- **Классификация.** Anthropic — пять workflow-паттернов и агент. Microsoft — sequential, concurrent, group chat,
  handoff, magentic; паттерна с именем orchestrator-worker у них нет. Metacto и glukhov — топологии
  (orchestrator-worker, supervisor, hierarchical, swarm, mesh), причём metacto считает sequential/parallel отдельным
  слоем, а не паттерном. Единой терминологии нет.
- **Supervisor.** Vantaige считает его той же ролью, что orchestrator; metacto и compilenrun — отдельным паттерном с
  пошаговым планированием.
- **Синтез и обратная связь.** У Anthropic и Swarms оркестратор синтезирует результат; в cookbook синтеза нет.
  Compilenrun включает цикл «проверка → дополнительный раунд» в паттерн; vantaige настаивает на однонаправленном потоке.
- **Масштаб.** Cookbook — 2–3 субагента последовательно; compilenrun — потолок 5; glukhov — переполнение контекста уже при
  4+ и иерархия после 5; swarms — сотни параллельно (до 1000).
- **Одноранговые передачи.** Metacto называет swarm самым опасным в эксплуатации (не более 2–5 агентов); Microsoft
  описывает handoff как штатный паттерн для поддержки клиентов.
- **Фреймворки.** Anthropic советует начинать с прямых вызовов API; swarms и Microsoft продвигают готовые классы и платформы.
- **Параллельная запись.** Vantaige допускает субагента на файл; compilenrun (со ссылкой на Cognition) предостерегает от
  параллельных правок.
