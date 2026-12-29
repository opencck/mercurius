# Меркуриус

[English](README.md) | **Русский** | [中文](README.cn.md)

Меркуриус (Меркурий) — автономный персональный агент. Его ставят на свой сервер через Docker Compose и общаются с ним через Telegram-бота. Он помогает с любой работой: поиск в интернете, работа с серверами по SSH, написание кода и ведение программных проектов, планирование, исследования и тестирование.

**Статус:** работает на сервере владельца агента и на четырёх тестовых экземплярах. Разработка и доработки после сверки и аудита безопасности закрыты; итоги, решения и то, что ждёт владельца, — в [`brief/history.md`](brief/history.md).

## Что уже работает

- **Telegram:** webhook или long polling, ответ потоком, Markdown, разбиение длинных сообщений, файлы и кнопки. Агент видит номера сообщений, на что отвечает сообщение и какой запуск написал его собственные сообщения.
- **Агентский цикл:** инструменты, лимиты ходов, токенов и времени в коде, запуски переживают перезапуск, сжатие контекста, роли моделей по запросу (OpenRouter и OpenAI API).
- **Подтверждения:** необратимые действия (`git push`, `ssh`, выгрузка, HTTP кроме GET, пост в канал, запрос с секретом) ждут карточки владельца агента; «разрешать всегда» сохраняет разрешение на это действие и цель.
- **Участники:** посетители ждут решения владельца агента (в том числе замеченные в группе); у каждого участника свои инструменты, лимиты, проекты и память.
- **Память:** слои фактов с источниками, поиск по смыслу, `/memory`, `/forget`, ночная проверка.
- **Серверы:** хранилище секретов, реестр серверов, SSH с политикой команд и журналом, маршруты через VLESS.
- **Интернет:** поиск через SearXNG, Brave, Tavily или модель с веб-поиском; чтение страниц и документов; браузер в своём контейнере.
- **Скиллы и MCP:** каталог скиллов с версиями и одобрением владельца агента; обычные скиллы `SKILL.md` других агентов из GitHub или архива вместе с файлами; MCP-серверы по HTTP и по stdio в песочнице, которые агент ставит сам из репозитория или архива; каждый работает по одобренной владельцем агента записи `.mcp.json`, секреты — по имени; SSH и почта (IMAP/SMTP) — MCP из поставки.
- **Планировщик и проекты:** задания по расписанию или по подписанному webhook, тихие часы; проекты с описанием, папкой, скиллами и заданиями; журнал запусков заданий, вопрос задания человеку, ключи SSH проекта.
- **Службы песочницы:** долгие процессы контекста, перезапуск после сбоя, порты на loopback только для своего пользователя и точка входа, через которую служба пишет в чат, спрашивает человека, действует в браузере и вызывает модель под теми же разрешениями, что агент.
- **Группы:** работа в одобренных владельцем агента группах (по упоминанию или свободно); форум, где тема — проект; посты в канал через карточку владельца агента.
- **Делегирование:** субагенты с чистым контекстом и своими правами (чтение или запись), модель под часть, проверяющий для дорогих частей, фоновая работа.
- **Усилие мышления и остатки:** усилие по ролям моделей (`LLM_<РОЛЬ>_REASONING_EFFORT`), его переопределение в контексте командой `/effort`; части поручения агент задаёт усилие сам. Остатки подписок и ключей (OpenRouter, Kimi, Claude, Antigravity, ChatGPT) — агенту и в `/usage`; модель вне плана подписки на время обходится.
- **Сеть агентов:** экземпляры Меркуриуса дают друг другу задачи по A2A и узнают друг друга по ключам: вызов с ожиданием ответа, части нескольким соседям со сборкой, отмена, сроки, расход по цепочке.
- **Модели соседям:** владелец агента предоставляет соседу или роли модели провайдера (`/peer share` или сам агент с подтверждением владельца агента); принимающий видит их провайдером `peer-<сосед>` и ничего не платит, платит отдающий и держит это пределом на день, неделю или месяц. Псевдонимы скрывают настоящие имена; картинки, речь и видео тоже идут; расход у соседа виден в `/usage` и трассе.
- **WebSocket API:** ещё один мессенджер: `GET /api/ws` с `Authorization: Bearer <ключ>`; ключи участникам выдаёт владелец агента командой `/apikey new <участник>`; JSON-кадры сообщений, кнопок и файлов.
- **Клиентское приложение:** веб-приложение на адресе агента (браузер, PWA, работающее без сети, Telegram Mini App) и клиент для рабочего стола для Windows, Linux и macOS ([выпуски](https://github.com/opencck/mercurius-desktop/releases)): вход через Telegram, личные и общие чаты проектов, консоль из панелей, файлы и git вашей папки, проекта и вашей машины (дерево, правка, изменения, коммиты, ветки, авторы строк), управление агентом, голосовые сообщения, выбор модели диктовки (и диктовка на самом компьютере в клиенте для рабочего стола), фото и видео с камеры, живой разговор с агентом голосом; клиент для рабочего стола может дать агенту доступ к компьютеру через встроенный клиент машины — что можно, выбирает человек.
- **Самоулучшение:** агент разбирает свои трассы, предлагает заметки к промпту и смену ролей моделей; изменение проходит набор оценки и карточку владельца агента и откатывается (`/prompt`, `/models`, `/proposals`).
- **Экспорт и импорт:** `/export <пароль>` собирает агента целиком (база, данные, папки участников, настройки) в архив, запечатанный паролем; `/import` заменяет агента архивом или берёт из него только память или только скиллы.
- **Обслуживание:** настройки в диалоге (`/settings`, `/set`, `/restart`), язык агента (`AGENT_LANGUAGE`, по умолчанию русский), трассы и расход, метрики Prometheus, резервная копия и восстановление (`bin/backup.sh`, `bin/restore.sh`), обновление одной командой (`bin/update.sh`), проверка экземпляра (`/doctor`), набор оценки.

## Планы

Глобальные скиллы агента в общей папке владельцев агента; MCP из приватных репозиториев по SSH; вход во внешние MCP-серверы через OAuth. Открытые вопросы — в [`brief/decisions.md`](brief/decisions.md).

## Запуск

Нужен сервер с Docker и Docker Compose v2, около 4 ГБ оперативной памяти и 10 ГБ диска для ядра (модули поставки — сверх этого), бот
Telegram от [@BotFather](https://t.me/BotFather) и ключ OpenRouter или OpenAI API.

1. Клонировать код и сабмодули компонентов (референсы для запуска не нужны):
   ```sh
   git clone https://github.com/opencck/mercurius.git && cd mercurius
   git submodule update --init --depth 1 packages/llm packages/connectors packages/messenger packages/messenger-slack packages/messenger-telegram packages/search packages/i18n packages/mcp-client packages/memory packages/peer packages/device packages/todo skills/skill-creator skills/memory-file skills/context-compact
   ```
2. Скопировать `.env.example` в `.env` (права `600`) и заполнить: как минимум `TELEGRAM_BOT_TOKEN`, `TELEGRAM_AGENT_OWNER_ID`
   (ваш id в Telegram), один ключ провайдера моделей (`OPENROUTER_API_KEY`, `OPENAI_API_KEY`, `ANTHROPIC_API_KEY`, `GEMINI_API_KEY`, `MOONSHOT_API_KEY`, `KIMI_CODE_API_KEY` для подписки Kimi Code или ключ провайдера из списка Hermes, например `DEEPSEEK_API_KEY`, `XAI_API_KEY`, `ZAI_API_KEY`, `DASHSCOPE_API_KEY`, `GROQ_API_KEY`, `NVIDIA_API_KEY` — полный список в `.env.example`), `POSTGRES_PASSWORD`, `SANDBOX_TOKEN`
   (`openssl rand -hex 24`). Каждая переменная описана в файле; большинство настроек потом меняются в диалоге. Без
   `APP_URL` бот работает через long polling и публичный адрес не нужен; с ним — через webhook за вашим прокси.
3. `chmod 1777 storage/app storage/browser storage/whisper storage/nemotron` — контейнеры пишут туда от своих пользователей. Затем
   `docker compose up -d --build`. Миграции базы применяются при старте; `docker compose ps` показывает `app`,
   `postgres` и `sandbox` в состоянии `healthy`.
4. Написать боту. `/start` показывает команды; `/doctor` проверяет установку (ключи, миграции, песочницу, сервисы,
   webhook, диск) и говорит, что исправить.
5. По желанию — кнопка «Войти через Telegram» в веб-приложении (при `APP_URL` на https): в @BotFather откройте бота →
   Bot Settings → Login Widget, разрешите адрес возврата `APP_URL/web/telegram/callback` и впишите выданный там секрет
   в `TELEGRAM_LOGIN_CLIENT_SECRET`. Без него клиентское приложение входит по ссылке на бота.

### Модули поставки

Тяжёлое и необязательное — модули поставки: у каждого свой репозиторий, здесь он сабмодуль, сервис — в своём профиле compose,
по умолчанию выключен. Включается сабмодулем, профилем в `COMPOSE_PROFILES` и токеном в `.env`; инструмент у агента
появляется, только пока сервис отвечает.

| Модуль поставки | Сабмодуль | Профиль | `.env` | Что получает агент |
|---|---|---|---|---|
| [`mercurius-browser`](https://github.com/opencck/mercurius-browser) | `services/browser` | `browser` | `BROWSER_TOKEN` | Chromium: страницы, нажатия, скрипты, скриншоты |
| [`mercurius-media-video`](https://github.com/opencck/mercurius-media-video) | `services/media-video` | `media-video` | `MEDIA_VIDEO_TOKEN` | кадры и звук видео для моделей, которые видео не смотрят |
| [`mercurius-media-docs`](https://github.com/opencck/mercurius-media-docs) | `services/media-docs` | `media-docs` | `MEDIA_DOCS_TOKEN` | текст офисных документов и PDF; новые docx, xlsx, pptx |
| [`mercurius-claude-code`](https://github.com/opencck/mercurius-claude-code) | `services/claude-code` | `claude-code` | `CLAUDE_CODE_TOKEN`, `CLAUDE_CODE_UID`, `CLAUDE_CODE_GID` | Claude по подписке владельца агента через официальный Claude Code: модели `claude:<модель>`. Вход — `/claude login` в личном чате владельца агента (или токен `claude setup-token` в `CLAUDE_CODE_OAUTH_TOKEN`), затем модели добавляются в списки категорий. Оплата сверх плана — отказ, пока её не разрешит `CLAUDE_CODE_EXTRA_USAGE` |
| [`mercurius-whisper`](https://github.com/opencck/mercurius-whisper) | `services/whisper` | `whisper` | `WHISPER_TOKEN` | распознавание речи на своей машине (faster-whisper); хватает профиля и токена: пока сервис отвечает, а модель речи не названа, речь распознаётся им |
| [`mercurius-parakeet`](https://github.com/opencck/mercurius-parakeet) | `services/parakeet` | `parakeet` | `PARAKEET_TOKEN` | распознавание речи на своей машине, запись и поток (NVIDIA Parakeet Unified 0.6B на процессоре, русский и английский); первая модель речи, пока другая не названа: голосовые, диктовка, живой разговор |
| [`mercurius-voiceprint`](https://github.com/opencck/mercurius-voiceprint) | `services/voiceprint` | `voiceprint` | `VOICEPRINT_TOKEN` | кто когда говорит в записи и в живом разговоре (разметка Sortformer и отпечатки CAM++ на процессоре); агент подписывает говорящих и называет голоса, которые участник попросил запомнить |
| [`mercurius-nemotron`](https://github.com/opencck/mercurius-nemotron) | `services/nemotron` | `nemotron` | `NEMOTRON_TOKEN` | распознавание речи на своей машине по ходу речи (NVIDIA Nemotron 3.5 ASR Streaming на процессоре); хватает профиля и токена: диктовка в приложении появляется, пока человек говорит, а пока модель речи не названа, им распознаются и голосовые |
| [`mercurius-skill-memory-file`](https://github.com/opencck/mercurius-skill-memory-file) | `skills/memory-file` | — | — | встроенный скилл: как агент держит `MEMORY.md` участника в пределе |
| [`mercurius-skill-context-compact`](https://github.com/opencck/mercurius-skill-context-compact) | `skills/context-compact` | — | — | встроенный скилл: шаблон резюме при сжатии беседы |
| [`mercurius-skill-creator`](https://github.com/opencck/mercurius-skill-creator) | `skills/skill-creator` | — | — | встроенный скилл: как агент создаёт и дорабатывает свои скиллы (грузится при старте, без сервиса) |
| [`mercurius-mcp-ssh`](https://github.com/opencck/mercurius-mcp-ssh) | `mcp/ssh` | — | — | MCP из поставки, ставится в песочницу при старте: сервер SSH — запись `.mcp.json` |
| [`mercurius-mail-mcp`](https://github.com/opencck/mercurius-mail-mcp) | `mcp/mail` | — | — | MCP из поставки, ставится в песочницу при старте: почтовый ящик (IMAP и SMTP) — запись `.mcp.json` |
| [`mercurius-telegram-bot-api`](https://github.com/opencck/mercurius-telegram-bot-api) | `services/telegram-bot-api` | `telegram-api` | `TELEGRAM_API_ID`, `TELEGRAM_API_HASH`, `TELEGRAM_API_URL` | файлы до 2000 МБ в Telegram |

Например, браузер и документы:

```sh
git submodule update --init --depth 1 services/browser services/media-docs
# .env: COMPOSE_PROFILES=browser,media-docs, BROWSER_TOKEN и MEDIA_DOCS_TOKEN (openssl rand -hex 24)
docker compose up -d --build
```

### Обновление

```sh
bin/update.sh    # сначала копия (неудачная останавливает обновление), git pull, сабмодули модулей поставки, сборка и запуск
```

То же вручную:

```sh
bin/backup.sh                       # база, данные и .env; последние 7 копий — в backups/
git pull --ff-only && git submodule update --init --depth 1 <ваши сабмодули>
docker compose up -d --build        # новые миграции применяются при старте; они только добавляют схему
```

Новые переменные появляются в `.env.example`; `/doctor` называет те, которых нет в вашем `.env`, и сохранённые в
диалоге настройки, которых нет в этой версии. `bin/restore.sh backups/<время>` возвращает копию.

### Несколько экземпляров на одном хосте

Каждый экземпляр — свой клон в своём каталоге со своим `.env`: `COMPOSE_PROJECT_NAME`, токен бота и ключи,
`WEB_ALIAS` (его имя в сети прокси `web`) и `SANDBOX_SUBNET` (свободная `/24` для сети песочницы, например
`172.31.252.0/24`). Образы общие: сборка в любом каталоге обновляет все.

Когда у Docker на хосте кончаются пулы адресов для новых сетей, подсеть сети `browser` задаётся в локальном файле
рядом с `docker-compose.yml`, а он — в `COMPOSE_FILE`:

```yaml
# compose.local.yml — не в git
networks:
  browser:
    ipam:
      config:
        - subnet: 172.31.248.0/24
```

```sh
# .env
COMPOSE_FILE=docker-compose.yml:compose.local.yml
```

Каталог данных `storage/app` — точка монтирования, приложение пишет в него от своего пользователя (uid 10001): права
`1777`, как у `storage/browser`; `/doctor` это проверяет.

## Стек

PHP 8.2+, AMPHP v3 / Revolt, [`opencck/server`](https://github.com/opencck), PostgreSQL с pgvector; модели через OpenRouter и OpenAI API. В каждом репозитории — PHPUnit, PHPStan и Psalm (`composer check`).

## Репозитории

Компоненты, полезные вне Меркуриуса, живут в своих репозиториях и подключены сабмодулями в `packages/`:

| Репозиторий | Назначение |
|-------------|------------|
| [`mercurius-llm`](https://github.com/opencck/mercurius-llm) | Единый интерфейс вызова больших языковых моделей: сообщения, инструменты, стриминг, учёт токенов и стоимости, ошибки и повторы. |
| [`mercurius-connectors`](https://github.com/opencck/mercurius-connectors) | Маршруты исходящих соединений как фабрика Amp `SocketConnector`: напрямую, HTTP CONNECT, SOCKS5, VLESS (через `amphp/vless`) и их цепочки. |
| [`mercurius-messenger`](https://github.com/opencck/mercurius-messenger) | Единый интерфейс мессенджера с нормализованной моделью сообщения и адаптер Telegram Bot API (webhook и long polling, группы, темы форума, посты канала). |
| [`mercurius-search`](https://github.com/opencck/mercurius-search) | Поиск в интернете за одним интерфейсом: SearXNG, Brave, Tavily и модель с веб-поиском, с порядком и кешем. |
| [`mercurius-i18n`](https://github.com/opencck/mercurius-i18n) | Тексты агента на русском и английском: переводчик, каталоги, формы числа и проверка совпадения. |
| [`mercurius-mcp-client`](https://github.com/opencck/mercurius-mcp-client) | Клиент MCP: JSON-RPC по Streamable HTTP, инструменты и ресурсы постранично, файлы в результате вызова. |
| [`mercurius-memory`](https://github.com/opencck/mercurius-memory) | Память агента: факты с версиями и происхождением, вспоминание по ключам и векторам HRR, предложения на решение владельца, ядро, ночная проверка; хранилища PostgreSQL и в памяти со своими миграциями. |
| [`mercurius-todo`](https://github.com/opencck/mercurius-todo) | Список дел беседы: пункты со статусами и подзадачами, замена или слияние по номеру, несделанное для контекста, хранилища в памяти и на PostgreSQL. |
| [`mercurius-peer`](https://github.com/opencck/mercurius-peer) | Связь агентов по A2A: ключи P-256 и подписи, клиент (карточка с доказательством ключа, задачи, отмена, файлы, модели соседа), WebSocket с рукопожатием ключей. |
| [`mercurius-device`](https://github.com/opencck/mercurius-device) | Протокол устройства на стороне сервера: ключи, рукопожатие, кадры, сессии и потоки — общий для машин и клиентского приложения. |

Программы, которые ставятся на машину пользователя, — в `clients/`: [`mercurius-connect`](https://github.com/opencck/mercurius-connect) — клиент машины (Go, один бинарник, [выпуски](https://github.com/opencck/mercurius-connect/releases)); [`mercurius-desktop`](https://github.com/opencck/mercurius-desktop) — клиент для рабочего стола (Electron); [`mercurius-ui`](https://github.com/opencck/mercurius-ui) — общая основа клиентского приложения. Веб-приложение — модуль поставки [`mercurius-web`](https://github.com/opencck/mercurius-web). Закреплённые выпуски — в `clients/connect.json` и `clients/desktop.json`.

Модули поставки — браузер, медиа, почта и свой сервер Bot API — перечислены в разделе [Модули поставки](#модули-поставки). Репозиторий [`mercurius-command-policy`](https://github.com/opencck/mercurius-command-policy) заведён, но код пока в основном репозитории (`src/CommandPolicy/`).

## Как устроен репозиторий

| Путь | Содержимое |
|------|------------|
| [`BRIEF.md`](BRIEF.md) | Спецификация: требования, устройство, решения |
| [`CLAUDE.md`](CLAUDE.md) | Правила работы над проектом с Claude Code |
| `bootstrap/index.php`, `src/`, `migrations/`, `test/` | Агент: точка входа, код по слоям opencck, миграции базы, тесты |
| `bootstrap/sandbox.php`, `src/Sandbox/` | Исполнитель песочницы |
| `services/`, `mcp/` | Необязательные модули поставки, каждый в своём репозитории и профиле compose: browser, media-video, media-docs, whisper, nemotron, claude-code, telegram-bot-api; MCP из поставки: ssh, mail |
| `clients/` | Программы для машины пользователя: клиент машины, клиент для рабочего стола, общая основа клиентского приложения; закреплённые выпуски |
| `bin/` | Резервная копия, восстановление, обновление и проверка экземпляра |
| `docs/`, `docs/notes/` | База знаний о построении автономных агентов: статьи и конспекты |
| `references/` | Референсные репозитории — git-сабмодули |

## Лицензия

[MIT](LICENSE)
