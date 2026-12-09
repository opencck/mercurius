# Словарь сущностей

Одна сущность — одно русское имя в спецификации и одно английское в коде, комментариях и текстах для модели.
Здесь — все ключевые сущности Меркуриуса: как они называются, что это, где описаны. Слово с несколькими
смыслами либо закреплено за одной сущностью, либо пишется только с уточнением — список таких слов ниже.

## Как пользоваться словарём

- **От слова к сущности:** найдите слово в таблицах групп; «Где описано» ведёт в раздел-определение.
- **Новая сущность** — сначала строка здесь, потом код и текст.
- **Имя меняется** только волной: спецификация, тексты для модели, код, комментарии и ссылки `spec:` — вместе.
- **Проверка:** `php bin/glossary.php` сверяет спецификацию, тексты и код с правилами ниже; в `composer check` не
  входит (решение владельца 2026-12-08), запускается руками — в каждой волне, перед выкладкой и когда появляется
  новая сущность. Режимы: без параметров — проверка «не больше, чем было»; `--report` — счёт по правилам и
  репозиториям; `--where <правило>` — места нарушений; `--baseline` — записать нынешний счёт.

Имена согласованы владельцем 2026-12-08. Пока волна группы не пройдена, строка говорит, **как будет**: в коде и
текстах сущность ещё может называться по-старому (колонка «Сейчас в коде»). После волны строка — **как есть**, и
проверка требует, чтобы класс из колонки «Английское имя» существовал, а его докблок ссылался на раздел из «Где
описано».

## Волны

| Волна | Группа | Состояние |
|---|---|---|
| В1 | Люди и роли | пройдена 2026-12-08 |
| В2 | Места, мессенджеры, сообщения | пройдена 2026-12-08 |
| В3 | Проекты, контексты и прочее | пройдена 2026-12-09 |
| В4 | Работа: запуски, задания, делегирование | пройдена 2026-12-09 |
| В5 | Агенты и сеть агентов | пройдена 2026-12-09 |
| В6 | Что разрешено | пройдена 2026-12-09 |
| В7 | Секреты и ключи | пройдена 2026-12-09 |
| В8 | Где исполняются команды | пройдена 2026-12-09 |
| В9 | Расширения | пройдена 2026-12-09 |
| В10 | Модели и провайдеры | пройдена 2026-12-09 |
| В11 | Память | пройдена 2026-12-09 |
| В12 | Наблюдаемость, настройки, самоулучшение | пройдена 2026-12-09 |

## Слова, которые не пишутся без уточнения

| Слово | Как писать |
|---|---|
| владелец | «владелец агента» или «владелец проекта»; владелец другого агента — «владелец соседа», «владелец отдающего», «владелец получателя». Без уточнения — только в трёх формулах: «решение владельца <дата>», «ждёт владельца», «вопрос владельцу» — в них это владелец агента. Тот, кто пишет код самого Меркуриуса, — «разработчик» |
| роль | без уточнения — роль участника; иначе «роль модели», «роль сообщения» |
| право | без уточнения — право роли; иначе «политика участника», «права файла» |
| администратор | «роль администратора», «администратор чата», «администратор экземпляра» |
| место | адрес разговора: мессенджер, чат и ветка; иначе «место проекта», «место итога», «личное место» |
| канал | только паблик («канал Telegram», «канал Slack»); мессенджер — «мессенджер», транспорт — «транспорт» |
| поток | «поток ответа», «поток места», «поток модели», «байтовый поток» |
| задача | «задача A2A», «проверочная задача», «пункт списка дел»; работа агента — «запрос», «задание», «часть» |
| карточка | «карточка решения», «карточка агента», «карточка модели» |
| сервис | без уточнения — контейнер compose из `services/`; класс приложения — «класс сервиса»; чужое — «веб-сервис» |
| пакет | только чужое и «пакет Composer»; наш репозиторий в `packages/` — «компонент» |
| ключ, вход, запись, сервер, подписка, политика, область | так, как названо в строке сущности |

## Правила проверки

Каждое правило — регулярное выражение (PCRE, с флагом `u`) и область, где оно ищется. «Кроме» вырезается из строки
до поиска. Области: `spec` — `brief/`, `BRIEF.md`, `CLAUDE.md`, `README*.md` основного репозитория и сабмодулей;
`ru`, `en` — каталоги текстов `packages/i18n`; `code` — файлы кода всех наших репозиториев, кроме миграций. Сам
словарь не проверяется. Правило добавляется списком волны, когда она начинается.

| Правило | Что | Где | Шаблон | Кроме |
|---|---|---|---|---|
| G-01 | «владелец» без уточнения | spec | `[Вв]ладел[а-яё]*(?![а-яё])(?![\s-]+(?:агента\|агентов\|проекта\|проектов\|соседа\|соседей\|отдающего\|принимающего\|получателя\|ведомого\|ведущего\|этого агента\|того агента\|своего агента\|Меркурия)(?![а-яё]))` | `[Рр]ешени[а-яё]*[ -]владельца\|[Жж]дёт[ -]владельца\|[Вв]опрос[а-яё]*[ -]владельцу\|[Пп]ринят[а-яё]*[ -]владельцем\|^владельца(?= \d{4}-\d\d-\d\d\| ?»\|\))` |
| G-02 | «владелец» без уточнения | ru | `[Вв]ладел[а-яё]*(?![а-яё])(?![\s-]+(?:агента\|агентов\|проекта\|проектов\|соседа\|соседей\|отдающего\|принимающего\|получателя\|ведомого\|ведущего\|этого агента\|того агента\|своего агента\|Меркурия)(?![а-яё]))` | |
| G-03 | `principal` | code | `[Pp]rincipal` | |
| G-04 | `participant` | code, en | `[Pp]articipant(?!s\.md)` | |
| G-05 | `owner` без уточнения в идентификаторах | code | `\$owners?\b\|\bisOwner\b\|\bensureOwner\b\|\bOwner(?:Directory\|Accounts\|Overview\|RoleUpgrade\|CardRepository\|sChannel\|shipTransfer)\b` | |
| G-06 | собеседник под чужими именами | code | `\$who\b\|\b[Aa]sker\b\|\b[Ss]peaker\b` | |
| G-07 | `stranger` | code, en | `[Ss]tranger` | |
| G-08 | «незнакомец» | spec, ru | `[Нн]езнаком(?:ец\|ц[а-яё]+)` | |
| G-09 | «Меркурий» | spec, ru | `Меркури(?:й\|я\|ю\|ем\|и)(?![а-яё])` | `Меркуриус \(Меркурий\)` |
| G-10 | `MemberKind` | code | `\bMemberKind\b` | |
| G-11 | «воркер», `Worker*` | spec, ru, code | `[Вв]оркер\|\bWorker(?:Runner\|Task\|Reports?\|ReportTool)\b` | |
| G-12 | «визитка» | spec, ru | `[Вв]изитк` | |
| G-13 | старые имена мессенджера, места и паблика | code | `\b(?:ChatKinds?\|ConversationPlaces?\|ProjectChannels\|AgentPlaces?\|AgentPosts\|StreamingChannel\|HomeChannel\|OffChannel\|FakeChannel\|ChannelRegistry\|ChannelLimits\|ChannelRunObserver\|TelegramChannel\|SlackChannel)\b\|HOME_CHANNEL` | |
| G-14 | «карточка проекта» — описание проекта | spec, ru | `[Кк]арточк[а-яё]* (?:активного )?проекта?(?![а-яё])` | |
| G-15 | старые имена кода проектов и контекстов | code | `\bGlobalContext\b\|\bApi(?:Gateway\|Session\|Lists\|SocketHandler)\b\|\bCARD_MAX\b\|project->card\b` | |
| G-16 | старые имена кода работы и делегирования | code | `\b(?:WorkerRunner\|WorkerTask\|WorkerReports?\|DelegationTask\|JobScheduler\|RunScheduler\|JobRuns\|OutgoingTask\|TaskProfile\|ConversationPlan)\b\|\brun_inbox\b\|\bdelegation_tasks\b` | |
| G-17 | «агент сети», `neighbour` и старые имена кода сети агентов | spec, ru, en, code | `[Nn]eighbou?r\|[Аа]гент[а-яё]* сети(?![а-яё])\|\b(?:AgentRequests?\|AgentListeners\|ModelShares\|PostgresPeerModelShareRepository)\b` | `'neighbours'\|neighbours:\|from_neighbours` |
| G-18 | старые префиксы ключей и имена кода разрешений | code | `\b(?:Permission::Admit\|ProjectPolicies\|RunAreas\|JobAreas)\b\|CommandPolicy\\Classification\|['"](?:area\|owners-area\|ssh-never\|machine-never\|file-write-never):` | |
| G-19 | «правила команд», `/permissions` | spec, ru, en | `[Пп]равил[а-яё]* команд\|/permissions\b` | |
| G-20 | старые имена секретов, ключей и точек входа | spec, ru, en, code | `\b(?:MailEntries\|MailEntryTool\|ServerKey\|ApiKeys\|EnrollCodes\|MachineDoorKey\|WiderSecrets\|DeviceEntrance\|MiniAppEntrance\|SECRETS_KEY)\b` | |
| G-21 | старые имена кода мест исполнения | code | `\b(?:SshTarget\|ProxyDoor\|ROLE_MACHINE\|ROLE_CHAT)\b\|Device\\Policy\b` | |
| G-22 | старые имена кода модулей и расширений | code | `\b(?:ModuleReport\|SkillBundle\|McpBundle\|McpServer)\b` | |
| G-23 | старые имена кода моделей и провайдеров | code | `\b(?:CodexAccount\|CopilotAccount\|GrokAccount\|KiloAccount\|MiniMaxAccount\|AccountQuotas\|LlmCallRecord)\b\|Llm\\Role\b` | |
| G-24 | старые имена кода памяти | code | `\b(?:EpisodeMessage\|MemoryPlace\|SummaryPrompt\|MemoryAliasTool\|PostgresAliasStore\|InMemoryAliasStore)\b\|memory_aliases\b` | |
| G-25 | старые имена кода наблюдаемости | code | `\b(?:TraceSpan\|AgentEvents\|NullEvents\|TraceReports\|SELF_REVIEW_SCHEDULE\|trace_spans)\b\|\bSystemPrompt::` | |

Правило G-90 — связь словаря с кодом: для строки сущности, чья волна пройдена, класс из колонки «Английское имя»
(первое имя в обратных кавычках) существует в коде, а его докблок содержит `spec:`.

## Сущности по группам

Группа называет свою волну. «Где описано» пусто — раздел-определение назначается в волне группы.

### Люди и роли (В1)

| № | Русское имя | Английское имя | Что это | Где описано | Сейчас в коде |
|---|---|---|---|---|---|
| Л-1 | Меркуриус | Mercurius | Сам Меркурий как разработка и продукт |  | project |
| Л-2 | разработчик | maintainer | Человек, который ведёт разработку Меркурия и принимает решения по ней |  | owner |
| Л-3 | владелец агента | agent owner | Участник-человек, у роли которого есть право `owner`; их может быть несколько | [Свои роли](participants.md#свои-роли) | owner (тысячи), `agentOwner`, admin |
| Л-4 | владелец проекта | project owner (`ProjectOwner…`) | Участник, которому принадлежит проект агента | [Доступ к проектам и передача](participants.md#доступ-к-проектам-и-передача) | project owner, `projectOwner`, `ownerId` |
| Л-5 | хозяин ресурса | resource holder (`…Holder`) | Участник или проект, которому принадлежит ресурс: машина, ящик, секрет, ключ, папка |  | holder (428), author, owner |
| Л-6 | участник | member (`Member` — класс остаётся; `Participant*` и `principal*` переходят на него) | Тот, кто пишет агенту: человек или другой агент; у него роль, права, память | [Участники: люди и агенты](participants.md#участники-люди-и-агенты) | `Member`, `principal`, `participant`, `who`, user |
| Л-7 | тип участника | member type (`MemberType`; сейчас `MemberKind`) | Человек или агент |  | `MemberKind` human / agent |
| Л-8 | статус участника | `MemberStatus` | Допущен, ждёт решения, отклонён |  | `MemberStatus` active / pending / rejected |
| Л-9 | собеседник | sender | Участник, чьё сообщение запустило текущий запуск |  | `who`, speaker, asker, caller, sender |
| Л-10 | роль | role (`Role` — без изменений) | Именованный набор прав и шаблон политики участника | [Свои роли](participants.md#свои-роли) | `Role`, `participant_roles` |
| Л-11 | право | permission (`Permission` — без изменений) | Одно право роли: `owner`, `mcp`, `tools`, `skills`, … | [Свои роли](participants.md#свои-роли) | `Permission` |
| Л-12 | роль «администратор», роль «пользователь», роль «читатель» — слова только как имена ролей | `admin`, `user`, `reader` | Три встроенные роли участника | [Свои роли](participants.md#свои-роли) | `admin`, `user`, `reader` |
| Л-13 | посетитель | visitor (`Visitor…` — без изменений) | Тот, кто написал агенту впервые и ждёт решения владельца агента | [Участники: люди и агенты](participants.md#участники-люди-и-агенты) | visitor (402), stranger (≈110) |
| Л-14 | гость | guest | Человек в группе, известный мессенджеру, но не участник агента (?) |  | guest (76) |
| Л-15 | администратор экземпляра | instance admin | Тот, кто ставит и обслуживает экземпляр на сервере (compose, `.env`) |  | admin, administrator |
| Л-16 | администратор чата | chat admin | Права бота или человека в чате мессенджера |  | admin |
| Л-17 | аккаунт мессенджера участника | messenger account (строка `messenger_accounts`; `MemberRepository::findByMessengerAccount`) | Аккаунт участника в одном мессенджере | [Связь аккаунтов](participants.md#связь-аккаунтов) | `channel_identities`, identity, account |
| Л-18 | связь аккаунтов | account link (`AccountLinks`) | Соединение аккаунтов одного человека в одного участника | [Связь аккаунтов](participants.md#связь-аккаунтов) | `AccountLinks`, `account_links`, `link_*` |
| Л-19 | передача владения агентом | `AgentOwnershipTransfer` | Передача права `owner` другому участнику | [Передача владения](participants.md#передача-владения) | `OwnershipTransfer` |
| Л-20 | передача проекта | `ProjectTransfer` | Передача проекта другому участнику | [Доступ к проектам и передача](participants.md#доступ-к-проектам-и-передача) | `ProjectTransfer`, `ProjectTransfers` |
| Л-21 | участник проекта | project member | Участник, которому дан уровень доступа к проекту | [Доступ к проектам и передача](participants.md#доступ-к-проектам-и-передача) | `project_members`, `memberLevel` |
| Л-22 | третье лицо | third person | Человек, о котором есть сведения, но который агенту не пишет |  | `about_person` |
| Л-23 | аудитория | audience | Кто ещё слышит ответ в этом месте | [Контекст по месту и аудитории](participants.md#контекст-по-месту-и-аудитории) | `ConversationAudience`, `Audience` |

### Места, мессенджеры, сообщения (В2)

| № | Русское имя | Английское имя | Что это | Где описано | Сейчас в коде |
|---|---|---|---|---|---|
| М-1 | мессенджер | messenger (`Messenger`) | Способ связи с людьми: Telegram, Slack, WebSocket API | [Мессенджеры: общая модель](channels.md#мессенджеры-общая-модель) | `Channel`, `channel` (колонка), `messenger`, `channelName` |
| М-2 | чат | chat | Чат мессенджера | [Место и вид чата](channels.md#место-и-вид-чата) | `chatId`, `chat_id` (≈1 760) |
| М-3 | ветка; «тема форума» и «тред Slack» — только как её виды | thread | Ветка чата: тема форума Telegram или тред Slack | [Место и вид чата](channels.md#место-и-вид-чата) | `threadId` (≈680), `topic*` |
| М-4 | место | `Place` (ввести один объект-значение с полями как у `SessionSource` в Hermes: мессенджер, `chatId`, `threadId`) | Адрес разговора: мессенджер, чат и, если есть, ветка | [Место и вид чата](channels.md#место-и-вид-чата) | `place`, тройка `channel` + `chatId` + `threadId` |
| М-5 | тип чата | chat type (`ChatType`) | Личный чат, группа или паблик | [Место и вид чата](channels.md#место-и-вид-чата) | `ChatKind`, `PlaceKind`, `private_chat` |
| М-6 | беседа | conversation | Один открытый разговор в месте; `/new` начинает новый | [Место и вид чата](channels.md#место-и-вид-чата) | `conversations`, `conversation_id`, `contextId` (A2A) |
| М-7 | контекст беседы | `ConversationContext` | В каком контексте идёт личная беседа: личном, владельцев агента или проекта | [Контекст беседы в личном чате](participants.md#контекст-беседы-в-личном-чате) | `ConversationPlace`, `conversations.context`, `/context personal\|global\|<проект>`, ключи `place.*` |
| М-8 | группа | group | Групповой чат, куда добавлен бот; канал Slack — тоже группа | [Группа](channels.md#группа) | `Group`, `chat_groups` |
| М-9 | форум | forum | Группа Telegram с темами | [Форум: темы — проекты](channels.md#форум-темы--проекты) | `isForum`, `ForumChannel`, `ForumTopics` |
| М-10 | паблик | public channel (`PublicChannel…`) | Вещательный канал Telegram, где бот — администратор | [Канал (паблик)](channels.md#канал-паблик) | `PublicChannel`, `chat_channels`, `ChannelPost`, `ChannelRegistry`, `ChannelRepository`, `channel_post` |
| М-11 | наблюдение группы | group talk (`GroupTalkRepository`) | Сообщения группы, которые агент слышал, но на которые не отвечал | [Как сделано: группы](channels.md#как-сделано-группы) | `group_talk`, `GroupTalkRepository`, `PostgresProjectTalk` |
| М-12 | лента места | `PlaceFeed` | Все сообщения места для чтения соседями | [Чтение мест агентами](network.md#чтение-мест-агентами) | `PlaceFeed`, `place_feed`, `A2aFeed` |
| М-13 | поток места | `PlaceStream` | Право соседа слушать место и писать в него | brief/network.md, потоки мест | `PlaceStream`, `place_streams`, `/stream`, `/streams` |
| М-14 | место проекта | project place (`project_places`) | Привязка «место → проект» | [Поток проекта в нескольких местах](channels.md#поток-проекта-в-нескольких-местах) | `chat_projects`, `placesOf`, `topicsOf` |
| М-15 | зеркало проекта | `ProjectMirror` | Повтор сообщений проекта во всех его местах | [Поток проекта в нескольких местах](channels.md#поток-проекта-в-нескольких-местах) | `ProjectMirror` |
| М-16 | слежение за проектом | `ProjectWatch` | Сосед слушает события проекта | [Слежение за проектом](network.md#слежение-за-проектом) | `ProjectChannels`, `project_subscriptions`, `ProjectLinkRepository` |
| М-17 | событие проекта | project event (`ProjectEvents`) | Событие, которое уходит соседям | [События проекта для агентов](network.md#события-проекта-для-агентов) | `ProjectEvents`, `ProjectEvent`, `PlaceEvent` |
| М-18 | доступ соседа к месту | peer place access (`PeerPlaceAccess`) | Место вместе с тем, что соседу в нём можно | [Сообщения агента в места](network.md#сообщения-агента-в-места) | `AgentPlace`, `AgentPlaces`, `peer_places` |
| М-19 | сообщение соседа; вопрос соседа | peer post; peer ask (`PeerPosts`) | Сообщение или вопрос соседа в место | [Сообщения агента в места](network.md#сообщения-агента-в-места) | `AgentPosts`, `agent_posts`, `post`, `ask` |
| М-20 | домашний мессенджер | `HomeMessenger` | Мессенджер, в который агент пишет участнику первым | [Домашний мессенджер](channels.md#домашний-мессенджер) | `HomeChannel`, `HOME_CHANNEL` |
| М-21 | рассылка владельцам агента | `AgentOwnersBroadcast` | Отправка сообщения в личные чаты всех владельцев агента |  | `OwnersChannel` |
| М-22 | личный чат | private chat | Чат один на один с ботом |  | `isPrivateChat`, `private_chat`, `ChatKind::Private` |
| М-23 | личное место | `PersonalPlace` | Куда писать участнику: человеку — личный чат, агенту — сеть агентов | [Место итога задания](scheduler.md#место-итога-задания) | `ParticipantInbox`, `personChat` |
| М-24 | сообщение | message | Сообщение мессенджера |  | `IncomingMessage`, `OutgoingMessage`; таблица `messages` (это ходы беседы) |
| М-25 | доставка ответа | `AnswerDelivery` | Обязательство довести ответ запуска до места | brief/agent-loop.md, доставка итогового ответа | `Delivery`, `delivery_obligations`, `DeliveryRecovery` |
| М-26 | переданное сообщение | `MessageRelay` | Сообщение участнику по просьбе другого, ждущее ответа | [Личные сообщения участникам](channels.md#личные-сообщения-участникам) | `MessageRelay`, `message_relays`, `RelayService` |
| М-27 | получатель | recipient | Кому или куда агент пишет |  | `Recipients`, `to` |
| М-28 | вложение | attachment | Файл, пришедший с сообщением | [Входящие вложения](internet.md#входящие-вложения) | `Attachment`, `AttachmentIntake`, папка `inbox/` |
| М-29 | поток ответа | answer stream (`AnswerStreamMessenger`) | Показ ответа по мере его появления | [Поток ответа и рендер](channels.md#поток-ответа-и-рендер) | `StreamingChannel`, `streamStep` |
| М-30 | транспорт | transport (`…Transport`) | Соединение, по которому идут кадры протокола |  | `Channel` (`packages/device`), `A2aChannel`, `WebsocketDeviceChannel` |

### Работа: запуски, задания, делегирование (В4)

| № | Русское имя | Английское имя | Что это | Где описано | Сейчас в коде |
|---|---|---|---|---|---|
| Р-1 | запуск | run | Одно исполнение агента над запросом | [Запуск и цикл](agent-loop.md#запуск-и-цикл) | `Run`, `runs` |
| Р-2 | ход | turn | Один вызов модели в запуске и обработка её ответа | [Запуск и цикл](agent-loop.md#запуск-и-цикл) | `turns`, `max_turns`, iteration |
| Р-3 | раунд инструментов | `ToolRound` | Исполнение всех вызовов инструментов одного ответа |  | `ToolRound` |
| Р-4 | вердикт фазы | `PhaseVerdict` | Решение одной фазы хода: дальше или стоп |  | `Step` |
| Р-5 | причина остановки | `StopReason` | Почему запуск закончился | [Запуск и цикл](agent-loop.md#запуск-и-цикл) | `StopReason` |
| Р-6 | дописка | steering note | Сообщение, добавленное в идущий запуск |  | `run_inbox`, steering note, `steer` |
| Р-7 | запрос | request | То, о чём попросил собеседник |  | request, task |
| Р-8 | задание | job | Работа агента по расписанию или событию | [Планировщик и проекты](scheduler.md#планировщик-и-проекты) | `Job`, `jobs` |
| Р-9 | расписание | schedule | Когда запускать задание |  | `Schedule` |
| Р-10 | задание по событию | event job | Задание, которое запускает внешний вызов |  | `HookReceiver`, `hook_deliveries`, `/hooks/{id}` |
| Р-11 | инициатива | initiative | Встроенное задание: агент пишет первым | [Инициатива агента](scheduler.md#инициатива-агента) | `Initiative` |
| Р-12 | место итога | delivery target (как в Hermes) | Куда уходит итог задания | [Место итога задания](scheduler.md#место-итога-задания) | `jobs.deliver*` |
| Р-13 | планировщик; очередь запусков | scheduler (`Scheduler`); `RunQueue` | Очередь запусков; расписание заданий |  | `RunScheduler`, `JobScheduler` |
| Р-14 | запуск без чата | `ChatlessRuns` | Запуски, у которых нет чата |  | `JobRuns` |
| Р-15 | делегирование; фоновое делегирование | delegation; `BackgroundDelegation` | Оркестратор раздаёт части работы воркерам | [Оркестратор и воркеры](orchestration.md#оркестратор-и-субагенты) | `Delegation` (только фоновое), `delegate_task` |
| Р-16 | часть | part (`DelegationPart`) | Одна часть делегированной работы | [Часть 1 — синхронное делегирование](orchestration.md#часть-1--синхронное-делегирование) | `WorkerTask`, `DelegationTask`, part, task |
| Р-17 | субагент | subagent (`SubagentRunner`) | Вложенный запуск, исполняющий одну часть | [Часть 1 — синхронное делегирование](orchestration.md#часть-1--синхронное-делегирование) | worker, subagent |
| Р-18 | оркестратор | orchestrator | Запуск, который делегирует |  | orchestrator |
| Р-19 | проверяющий | reviewer | Воркер, проверяющий ответ другой части | [Часть 4 — проверяющий и данные трасс](orchestration.md#часть-4--проверяющий-и-данные-трасс) | `verify`, verifier, checker, reviewer |
| Р-20 | этап делегирования | stage | Порядок частей: что после чего | [Этапы и план](orchestration.md#этапы-и-план) | `after`, stage |
| Р-21 | отчёт субагента | subagent report (`SubagentReport`) | Что воркер вернул оркестратору | [Схема ответа воркера](orchestration.md#схема-отчёта-субагента) | `WorkerReport`, `worker_report` |
| Р-22 | итог | result | Конечный ответ запуска или задания |  | `last_result`, `pending_report`, `summary` |
| Р-23 | список дел | `ConversationTodoList` (список беседы); `Mercurius\Todo\TodoList` (компонент) | Пункты со статусами, которые агент ведёт в беседе | packages/todo/BRIEF.md | `todo_list`, `ConversationPlan`, `Mercurius\Todo\TodoList` |
| Р-24 | профиль части | `PartProfile` | Что нужно части от модели: скорость, сила, зрение | [Часть 2 — профиль задачи, выбор модели, каскад](orchestration.md#часть-2--профиль-части-выбор-модели-каскад) | `TaskProfile` |
| Р-25 | проверочная задача | eval task (`EvalTask` — без изменений) | Один пример набора оценки |  | `EvalTask` |
| Р-26 | прогон оценки | eval run | Один повтор набора оценки |  | `EVAL_RUNS` |

### Агенты и сеть агентов (В5)

| № | Русское имя | Английское имя | Что это | Где описано | Сейчас в коде |
|---|---|---|---|---|---|
| С-1 | агент | agent | Этот агент — тот, с кем говорит участник |  | agent, `Agent*` |
| С-2 | экземпляр | instance | Одна установка Меркурия на сервере |  | instance, installation |
| С-3 | сосед | peer (как в Hermes; `neighbour` и `network agent` уходят) | Любой другой агент, связанный с этим по A2A или MCP, в любую сторону | [Сеть агентов](network.md#сеть-агентов) | peer (3 321), neighbour (≈440), neighbor (30), agent of the network, `Agent*` в `App\Peer` |
| С-4 | исходящий сосед | outbound peer (`OutboundPeer`) | Сосед, к которому этот агент подключается сам (`/peer add`): адрес, секрет, визитка |  | `Peer`, `peers` |
| С-5 | сопряжённый сосед | paired peer | Сосед, допущенный как участник по отпечатку ключа (`/peer allow`) |  | `MemberKind::Agent`, таблица `agent_keys` |
| С-6 | незнакомый агент | `AgentKnock` | Агент, который постучался и ждёт решения владельца агента |  | `AgentRequest`, `agent_requests` |
| С-7 | сторонний агент | foreign agent | Агент другого производителя, говорящий по A2A |  | нет |
| С-8 | сеть агентов | `PeerNetwork` (без изменений) | Подсистема связи агентов |  | `PeerNetwork`, `packages/peer` |
| С-9 | справочник сети | `PeerDirectory` (без изменений) | Кого этот агент знает в сети и как до них дойти | [Справочник сети](network.md#справочник-сети) | `PeerDirectory`, `peer_directory`, `ListPeers` |
| С-10 | подключение | link | Живая связь двух агентов |  | `A2aLinks`, link, connection |
| С-11 | ключ агента | agent key (`AgentKeys` — без изменений) | Пара ключей, которой этот агент подтверждает себя |  | `AgentKeys` (свои), `IdentityKeys`, `AgentIdentity` |
| С-12 | ключ сопряжённого соседа | paired peer key (таблица `paired_peer_keys`) | Отпечаток ключа допущенного соседа |  | таблица `agent_keys`, `fingerprint` |
| С-13 | токен точки входа | endpoint token | Общий токен точки входа A2A |  | `A2A_TOKEN` |
| С-14 | карточка агента | agent card | Самоописание агента по стандарту A2A |  | `peers.card`, `agent_card` |
| С-15 | скилл карточки агента | agent card skill | Строка умений в визитке агента |  | `skills` в карточке A2A |
| С-16 | предоставление модели | shared models (`SharedModels`; одна запись — `SharedModel`) | Модель, которую агент даёт вызывать соседям | [Модели соседям](network.md#модели-соседям) | `ModelShares`, `SharedModel`, `PeerModel*`, `peer_model_grants` |
| С-17 | отдающий; принимающий | sharer; taker | Стороны предоставления модели |  | нет |
| С-18 | ведущий; ведомый | leader; follower | Кто поручил задачу A2A и кто её исполняет |  | `leaderRun`, `leader_run_id` |
| С-19 | задача A2A (входящая, исходящая) | `A2aTask`; `OutgoingA2aTask` | Поручение между агентами: входящее и исходящее |  | `A2aTask`, `OutgoingTask`, `a2a_tasks`, `a2a_outgoing` |
| С-20 | слушатели ключа | `KeyListeners` | Сеансы MCP, слушающие события под ключом агента |  | `AgentListeners` |
| С-21 | точка входа MCP | MCP endpoint (`McpHttpHandler`, путь `/mcp`) | Меркурий как MCP-сервер для сторонних клиентов | [MCP для сети агентов](network.md#mcp-для-сети-агентов) | маршруты `/mcp/*`, `mcp/a2a` |

### Что разрешено (В6)

| № | Русское имя | Английское имя | Что это | Где описано | Сейчас в коде |
|---|---|---|---|---|---|
| П-1 | политика участника | member policy (`MemberPolicy`) | Инструменты и лимиты участника: роль плюс личные поправки | [Права участника](agent-loop.md#политика-участника) | `ParticipantPolicy`, `principal_policies`, rights |
| П-2 | политика проекта | `ProjectPolicy` | Инструменты и лимиты запусков в проекте | [Права проекта](participants.md#политика-проекта) | `ProjectPolicies`, `project_policies` |
| П-3 | политика роли | role policy | Политика, которую роль даёт по умолчанию |  | нет |
| П-4 | подтверждение | approval | Вызов инструмента, остановленный до решения человека | [Подтверждения и запреты](agent-loop.md#подтверждения-и-запреты) | `Approval`, `approvals`, `waiting_approval` |
| П-5 | разрешение | grant | Запомненное «можно» для ключа действия: на раз, на беседу, навсегда, на область | [Разрешения навсегда](agent-loop.md#разрешения-навсегда) | `Grant`, `approval_grants`, `/permissions` |
| П-6 | ключ действия | action key | Вид действия и его цель, по которым ищется разрешение |  | `key`, `GrantKeys` |
| П-7 | запрос разрешений | `GrantRequest` | Одна карточка на все разрешения, которых не хватает заданию | [Разрешения задания](scheduler.md#разрешения-задания) | `GrantRequest`, `grant_requests` |
| П-8 | запрет | ban | Запомненное «нельзя»; сильнее разрешения | [Запреты](agent-loop.md#запреты) | `Ban`, `approval_bans`, `/deny` |
| П-9 | одобрение | approval: entry approval (MCP, `McpEntry::$approvedAt`), proposal decision (память) | Решение человека о состоянии объекта, а не о вызове |  | `approved_at`, approve, accept |
| П-10 | сопряжение | pairing (`pair…`; сейчас `admit…`) | Решение пустить незнакомца, машину или агента |  | `admit`, `Permission::Admit` |
| П-11 | карточка решения | decision card (классы `…Cards`: `McpEntryCards`, `MemoryCards`, `HostKeyCards`) | Сообщение с кнопками, по которому человек принимает решение |  | `*Cards`, `card_chat_id`, `owner_cards` |
| П-12 | описание проекта | project brief | Текст о проекте, который идёт в контекст |  | `projects.card`, `Project::$card` |
| П-13 | уровень доступа к проекту | `ProjectLevel` | Что участнику проекта можно: читать, писать, всё | [Доступ к проектам и передача](participants.md#доступ-к-проектам-и-передача) | `ProjectLevel`, `project_members.access` |
| П-14 | класс опасности | `DangerClass` | Чтение, запись или необратимое действие |  | `DangerClass`, `Guard\Classification` |
| П-15 | класс команды | `CommandClass` | Оценка команды оболочки классификатором |  | `CommandPolicy\Classification` (read / change / privileged / never) |
| П-16 | политика команд | command policy (пространство `OpenCCK\CommandPolicy`) | Правила оценки команд SSH, CMD, PowerShell | brief/servers.md | `CommandPolicy`, `*CommandClassifier` |
| П-17 | действие наружу | outward action | Действие, результат которого видят другие люди |  | `OutwardActionClassifier` |
| П-18 | лимит | limit | Заданная граница: ходы, токены, время, диск |  | `RunLimits`, `SandboxLimits`, `ContextLimits`, `ChannelLimits` |
| П-19 | потолок (политики); потолок расхода | ceiling; spend cap | Граница, выше которой политику не поднять; предел расхода денег |  | `ceiling`, `SpendGuard`, cap |
| П-20 | журнал команд | command audit (`CommandAuditRepository`, `AuditChain`) | Неизменяемая запись выполненных команд | brief/servers.md | `command_audit`, `CommandAuditRepository`, `AuditChain` |
| П-21 | внешние данные | outside data | Отметка запуска: в него попали данные извне |  | `runs.outside`, `ReadsOutside` |
| П-22 | недоверенные данные; рамка недоверенных данных | untrusted data; untrusted wrapper (`UntrustedWrapper` — без изменений) | Рамка, в которой модель получает чужой текст |  | `UntrustedWrapper` |
| П-23 | охват разрешения | grant scope (`GrantKeys::SCOPE`, `RunScopes`; в Hermes `scope` — охват правил чата, у нас это слово ещё у области памяти, поэтому только с уточнением) | На что распространяется разрешение или запрет: задание, проект |  | `area`, `JobAreas`, `RunAreas` |
| П-24 | недопустимая команда | hardline command (как в Hermes) | Команда, которую классификатор не пропускает совсем |  | `never`, `ssh-never:` |

### Секреты и ключи (В7)

| № | Русское имя | Английское имя | Что это | Где описано | Сейчас в коде |
|---|---|---|---|---|---|
| К-1 | секрет | secret | Именованное зашифрованное значение | brief/servers.md | `Secret`, `secrets` |
| К-2 | хранилище секретов | vault | Зашифрованное хранение секретов | brief/servers.md | `Vault` |
| К-3 | мастер-ключ | master key | Ключ, которым зашифровано хранилище секретов |  | `SECRETS_KEY` |
| К-4 | наследование секретов | `SecretInheritance` | Какие более широкие слои секретов видит контекст | [Подстановка секретов](skills-mcp.md#подстановка-секретов) | `SecretInheritanceRepository`, `WiderSecrets` |
| К-5 | почтовый ящик | mailbox (`Mailbox…`) | Почтовый ящик участника или проекта | [Ящики участников и проектов](skills-mcp.md#ящики-участников-и-проектов) | `MailEntries`, `MailEntryTool`, `mailbox` |
| К-6 | ключ SSH | `SshKey` | Ключ участника в `~/.ssh` песочницы | [Ключи SSH в песочнице](servers.md#ключи-ssh-в-песочнице) | `SshKey`, `ssh_keys` |
| К-7 | ключ хоста SSH | `SshHostKey` | Запомненный ключ сервера SSH |  | `SshHostKey`, `ssh_host_keys` |
| К-8 | ключ экземпляра | `InstanceKey` | Ключ, которым экземпляр подтверждает себя устройствам |  | `ServerKey` |
| К-9 | ключ устройства | `DeviceKey` | Ключ машины или клиента для рабочего стола | [Протокол](connections.md#протокол) | `DeviceKey` |
| К-10 | ключ WebSocket API | `WsApiKeys` | Ключ клиента WebSocket API |  | `ApiKeys`, `api_keys`, `/apikey` |
| К-11 | ключ провайдера | provider key | Ключ провайдера моделей |  | `*_API_KEY` |
| К-12 | код подключения | `EnrollCode` | Одноразовый код подключения устройства | [Регистрация машины](connections.md#регистрация-машины) | `EnrollCodes`, `machine_codes` |
| К-13 | учётные данные двери | `DoorCredentials` | Логин и пароль двери машины |  | `MachineDoorKey`, `machine_doors` |
| К-14 | токен доступа; токен модели | access token; model token | Секретная строка доступа; единица текста модели |  | `*_TOKEN`; `token_budget` |
| К-15 | точка входа | endpoint (`DeviceEndpoint`, `MiniAppEndpoint`; сейчас `…Entrance`) | Адрес, на который подключаются клиенты, устройства, агенты |  | `Entrance` |
| К-16 | вход | sign-in | Действие: войти в чужой сервис под учётной записью |  | `Login`, `LoginFailed`, `mcp_logins` |

### Где исполняются команды (В8)

| № | Русское имя | Английское имя | Что это | Где описано | Сейчас в коде |
|---|---|---|---|---|---|
| О-1 | песочница | sandbox | Отдельный контейнер, где агент исполняет команды | [Песочница](agent-loop.md#песочница) | `Sandbox` |
| О-2 | исполнитель песочницы | executor | Программа внутри песочницы, которая исполняет команды |  | `ExecutorServer`, `OpenCCK\Sandbox\*` |
| О-3 | папка участника; папка проекта; папка контекста | folder (папки проектов — `ProjectFolders`) | Папка участника или проекта в песочнице | [Раскладка каталогов](agent-loop.md#раскладка-каталогов) | home, working folder, `ProjectFolders`, `FolderTree` |
| О-4 | том песочницы | workspace | Том песочницы со всеми папками |  | `Workspace`, `/workspace` |
| О-5 | общая папка владельцев агента | owners' folder | Папка, общая для владельцев агента |  | `area: "owners"`, `owners-area:` |
| О-6 | снимок папки | checkpoint | Сохранённое состояние папки, к которому можно вернуться | [Снимки рабочего каталога](scheduler.md#снимки-рабочего-каталога) | `Checkpoints`, `checkpoint` |
| О-7 | скриншот | screenshot | Изображение экрана или страницы |  | screenshot |
| О-8 | машина | machine | Компьютер участника, на котором агент исполняет команды | [Подключённые машины](connections.md#подключённые-машины) | `Machine`, `machines` (роль `machine`) |
| О-9 | устройство | device | Всё, что входит по ключу устройства: машина или клиент для рабочего стола |  | `Device*`, `packages/device` |
| О-10 | тип устройства | device type (`Machine::TYPE_MACHINE`, `Machine::TYPE_CHAT`; колонка `type`) | Чем устройство служит: машиной или окном чата |  | `role` machine / chat |
| О-11 | клиент машины | connect client | Программа на машине участника |  | client |
| О-12 | клиент для рабочего стола | desktop client | Программа с окном чата | [Клиент для рабочего стола](connections.md#клиент-для-рабочего-стола) | desktop |
| О-13 | сервер SSH | `SshServer` | Сервер участника, куда агент ходит по SSH | [SSH как предустановленный MCP](servers.md#ssh-как-предустановленный-mcp) | `SshTarget`, `ServerConsole`, `ServersTool`, `App\Server` |
| О-14 | хост экземпляра | host | Компьютер, на котором работает экземпляр |  | `HostResources`, `Infrastructure\Host` |
| О-15 | дверь песочницы | `SandboxDoor` | Выход команд песочницы в сеть через прокси | [Прокси для команд песочницы](agent-loop.md#прокси-для-команд-песочницы) | `ProxyDoor`, `DoorSettings`, `SANDBOX_PROXY` |
| О-16 | дверь машины | `MachineDoor` | SOCKS-адрес, через который сеть идёт через машину | [Сеть через машину](connections.md#сеть-через-машину) | `MachineDoor`, `machine_doors` |
| О-17 | направление; маршрут машины; проброс | direction; machine route; forward | Куда через машину можно ходить и как | [Сеть через машину](connections.md#сеть-через-машину) | `machine_directions`, `route`, `forward` |
| О-18 | локальная политика клиента | client local policy (`policy.json` клиента) | Правила на машине, которые сервер не меняет | [Видимость и локальная политика](connections.md#видимость-и-локальная-политика) | `policy.json` |
| О-19 | параметры связи | `LinkParams` | Параметры связи: пинг, окно, размер кадра |  | `Mercurius\Device\Policy`, поле `policy` |

### Расширения (В9)

| № | Русское имя | Английское имя | Что это | Где описано | Сейчас в коде |
|---|---|---|---|---|---|
| Э-1 | модуль поставки | delivery module | Отдельный репозиторий `mercurius-<имя>`, подключённый сабмодулем | [Модули: сервисы, MCP и скиллы](skills-mcp.md#модули-сервисы-mcp-и-скиллы) | нет |
| Э-2 | сервис | service (`ServiceModules` — без изменений; `ModuleReport` → `ServiceReport`) | Необязательный контейнер compose со своим API | [Модули: сервисы, MCP и скиллы](skills-mcp.md#модули-сервисы-mcp-и-скиллы) | `ServiceModules`, `NeedsService`, `ModuleReport` |
| Э-3 | модуль приложения | app module | Фоновая часть приложения на opencck | [Infrastructure — модули и процессы](architecture.md#infrastructure--модули-и-процессы) | `AppModuleInterface`, `*Module` |
| Э-4 | класс сервиса | service class | Класс прикладной логики |  | `App\Service\*` |
| Э-5 | компонент | package | Библиотека Composer в `packages/` | [Пакеты и репозитории](architecture.md#компоненты-и-репозитории) | `packages/*` |
| Э-6 | скилл | skill | Папка с `SKILL.md` и файлами рядом | [Скиллы и MCP](skills-mcp.md#скиллы-и-mcp) | `Skill` |
| Э-7 | встроенный скилл | built-in skill | Скилл из `skills/`, доступный везде |  | `BuiltinSkills` |
| Э-8 | принятый скилл | `ImportedSkill` | Скилл, принятый из архива или с GitHub |  | `SkillBundle` |
| Э-9 | MCP-сервер | MCP server | Программа или адрес, говорящие по MCP |  | `McpEndpoint` |
| Э-10 | установленный MCP | `McpInstall` | Код MCP в `/workspace/mcp/<имя>` | [Три слоя: установленный MCP, запись, подключение](skills-mcp.md#три-слоя-установленный-mcp-запись-подключение) | `McpInstall`, `mcp_installs` |
| Э-11 | запись MCP | `McpEntry` | Как MCP запускается в контексте: команда или адрес | [Три слоя: установленный MCP, запись, подключение](skills-mcp.md#три-слоя-установленный-mcp-запись-подключение) | `McpEntry` |
| Э-12 | подключение MCP | `McpConnection` | Процесс или соединение, поднятые по записи | [Три слоя: установленный MCP, запись, подключение](skills-mcp.md#три-слоя-установленный-mcp-запись-подключение) | `McpServer` (класс), `mcp_connections` (таблица) |
| Э-13 | предустановленный MCP | `PreinstalledMcp` | MCP из `mcp/`, поставляемый вместе с агентом |  | `McpBundle`, `McpPreinstall` |
| Э-14 | инструмент | tool | Действие, которое модель может вызвать |  | `Tool` |
| Э-15 | набор инструментов | toolset (как в Hermes) | Инструменты, доступные запуску |  | tools |
| Э-16 | одобренные инструменты MCP | approved MCP tools | Список инструментов MCP, который одобрил человек |  | `tools_entry`, hash |
| Э-17 | сетевой коннектор | connector | Сетевой маршрут через прокси |  | `packages/connectors` |

### Модели и провайдеры (В10)

| № | Русское имя | Английское имя | Что это | Где описано | Сейчас в коде |
|---|---|---|---|---|---|
| Д-1 | модель | model (`ModelRef`) | Пара «провайдер + идентификатор» |  | `ModelRef` |
| Д-2 | провайдер | provider | Источник моделей |  | `ProviderProfile`, `ProviderRegistry` |
| Д-3 | свой провайдер | own provider (`OwnProviders`) | Провайдер по адресу, который задал владелец агента |  | `OwnProviders` |
| Д-4 | подписка | subscription (`…Subscription`) | Платный план провайдера с входом вместо ключа | [Провайдеры и подписки](models.md#провайдеры-и-подписки) | `ClaudeSubscription`, `AntigravitySubscription`; `CodexAccount`, `CopilotAccount`, `GrokAccount`, `KiloAccount`, `MiniMaxAccount` |
| Д-5 | план подписки | subscription plan | Что входит в подписку |  | `ProviderPauses::PLAN` |
| Д-6 | способ оплаты | billing | По ключу, по подписке, бесплатно | [Способ оплаты провайдера](models.md#способ-оплаты-провайдера) | `Billing`, `PaidAhead` |
| Д-7 | роль модели | `ModelRole` | Назначение модели: дешёвая, основная, сильная | [Списки моделей по категориям](models.md#списки-моделей-по-категориям) | `ModelRole`, `model_roles` |
| Д-8 | роль сообщения | `MessageRole` | Кто автор сообщения в запросе к модели |  | `Mercurius\Llm\Role`, `messages.role` |
| Д-9 | список моделей | model list (`ModelLists`) | Список моделей, из которого берётся модель роли или вида вывода | [Списки моделей по категориям](models.md#списки-моделей-по-категориям) | `ModelLists`, `OutputCategory`, `LLM_*_MODELS` |
| Д-10 | запасная модель | fallback model | Модель на замену отказавшей |  | `FallbackModels` |
| Д-11 | каскад | cascade | Повтор части на более сильной модели |  | cascade |
| Д-12 | усилие мышления | reasoning effort | Сколько модель думает | [Усилие мышления](models.md#усилие-мышления) | `ReasoningEfforts`, `EffortScope`, `Effort` |
| Д-13 | остаток провайдера | `ProviderQuota` | Сколько осталось у провайдера | [Остатки подписок и ключей](models.md#остатки-подписок-и-ключей) | `AccountQuotas`, `ProviderQuota`, `Quota\*` |
| Д-14 | пауза провайдера | provider pause (`ProviderPauses`) | Провайдер или модель временно сняты с выбора |  | `ProviderPauses` |
| Д-15 | каталог моделей | model catalog (`ModelCatalogView`) | Сведения о моделях: цены, окно, умения |  | `model_catalog`, `ModelCatalogView` |
| Д-16 | класс запроса | `RequestClass` | Короткий, обычный или сложный запрос |  | `RequestClass` |
| Д-17 | выбор модели | `RoutingDecision` | Какая модель выбрана и почему |  | `RoutingDecision` |
| Д-18 | вызов модели | `LlmCall` | Один запрос к модели с ценой и токенами |  | `LlmCallRecord`, `llm_calls` |

### Память (В11)

| № | Русское имя | Английское имя | Что это | Где описано | Сейчас в коде |
|---|---|---|---|---|---|
| Я-1 | память агента; для ОЗУ — «оперативная память» | memory; RAM | Что агент помнит между беседами | [Память: слои](memory.md#память-слои) | `Mercurius\Memory` |
| Я-2 | слой памяти | memory layer | Уровень памяти от 0 до 5 | [Память: слои](memory.md#память-слои) | layer |
| Я-3 | факт | fact | Одно утверждение с доверием и происхождением | [Память: слои](memory.md#память-слои) | `Fact`, `facts` |
| Я-4 | профиль участника | member profile (раздел ядра `member_profile`) | Постоянные сведения об участнике в слое 1 |  | `memory_core.section = profile` |
| Я-5 | текущие дела | current affairs (раздел ядра `core_summary`) | Чем участник занят сейчас, слой 1 |  | `memory_core.section = summary` |
| Я-6 | опыт | experience | Запись о том, как прошла часть работы |  | `Experience`, `experiences` |
| Я-7 | история бесед | history (`HistoryMessage`) | Сохранённые ходы прошлых бесед |  | `EpisodeMessage`, `HistoryScope`, `TranscriptEntry`, `messages` |
| Я-8 | файл памяти | `MemoryFile` | Файл `MEMORY.md` контекста |  | `MemoryFile`, `ContextMemory`, `memory_file` |
| Я-9 | хозяин файла памяти | `MemoryFileHolder` | Чей это файл памяти: участника, проекта или места |  | `MemoryPlace` |
| Я-10 | правило файла памяти | memory rule (`MemoryRuleRepository`) | Строка раздела «Правила» файла памяти |  | `MemoryRuleRepository`, `MemoryRulesNotice` |
| Я-11 | область памяти | memory scope (`scope`) | Чьи это факты и кому их можно выдать |  | `scope` (`owner`, `principal:<n>`, `chat:…`, `project:<n>`) |
| Я-12 | соответствие слов | word alias (`WordAliases`, таблица `word_aliases`) | Какое слово участника что значит при поиске |  | `MemoryAlias`, `memory_aliases`, `/aliases` |
| Я-13 | псевдоним модели | model alias | Короткое имя модели или провайдера |  | `peer_model_aliases` |
| Я-14 | предложение памяти | `MemoryProposal` | Изменение памяти, ждущее решения |  | `Proposal`, `memory_proposals`, `memory_propose` |
| Я-15 | консолидация | consolidation | Ночной проход по памяти | brief/memory.md | `Consolidation`, `memory_consolidations` |
| Я-16 | сон памяти | sleep | Часть консолидации, где решает модель | brief/memory.md | `Sleep*`, `LlmSleepJudge`, `project_sleep` |
| Я-17 | сжатие контекста | compaction (`Compaction` — без изменений) | Замена старых ходов беседы резюме | brief/agent-loop.md, сжатие контекста | `Compaction`, `ContextCompactor` |
| Я-18 | резюме сжатия | `CompactionSummary` | Текст, который остаётся после сжатия |  | `SummaryPrompt` |
| Я-19 | якорь сжатия | anchor | Идентификаторы, которые сжатие обязано сохранить |  | `AnchorIndex` |
| Я-20 | опорный замер | usage baseline | Последний точный замер размера контекста |  | нет |
| Я-21 | заметки к промпту | `PromptNotes` | Дополнения к системному промпту из самоулучшения | [Самоулучшение](self-improvement.md#самоулучшение) | `PromptNotes`, `prompt_notes` |
| Я-22 | напоминание о фактах | `FactNudge` | Напоминание модели записать факты |  | `FactNudge` |

### Наблюдаемость, настройки, самоулучшение (В12)

| № | Русское имя | Английское имя | Что это | Где описано | Сейчас в коде |
|---|---|---|---|---|---|
| Н-1 | трасса | trace | Запись того, что происходило в запуске | [Трассировка и метрики](operations.md#трассировка-и-метрики) | `Tracer`, `trace_spans` |
| Н-2 | шаг трассы | trace step (`TraceStep`, таблица `trace_steps`) | Один отрезок трассы: вызов модели, инструмент | [Трассировка и метрики](operations.md#трассировка-и-метрики) | `TraceSpan` |
| Н-3 | событие запуска | `RunEvents` | Событие запуска, на которое подписаны наблюдатели |  | `AgentEvents`, `NullEvents` |
| Н-4 | наблюдатель запуска | `RunObserver` | Тот, кто показывает ход запуска в чате |  | `RunObserver`, `ChannelRunObserver`, `SilentObserver` |
| Н-5 | расход | spend | Деньги и токены, потраченные на модели |  | `SpendQuery`, `SpendGuard`, `spending`, `/usage` |
| Н-6 | отчёт о запусках | `RunReports` | Сводка для владельца агента: `/usage`, `/runs`, `/trace` |  | `TraceReports`, `EvalReport`, `ModuleReport`, `HealthReport` |
| Н-7 | метрика | metric | Числа для Prometheus |  | `MetricsText`, `/metrics` |
| Н-8 | журнал приложения | log | Журнал приложения |  | logger |
| Н-9 | настройка агента | setting | Значение, которое меняется в диалоге (`/set`) | [Настройки агента](operations.md#настройки-агента) | `SettingsService`, `SettingsCatalog`, `settings` |
| Н-10 | конфигурация | config (`AgentSettings` и другие `…Settings`) | Значения из `.env`, прочитанные при старте |  | `AgentSettings` и другие `*Settings` |
| Н-11 | предпочтения участника; предпочтения проекта | member prefs; project prefs | Пояс и тихие часы участника или проекта |  | `participant_prefs`, `project_prefs`, `my_preferences` |
| Н-12 | системный промпт | system prompt | Весь системный текст запроса к модели |  | `PromptBuilder` |
| Н-13 | ядро промпта | `CorePrompt` | Неизменная часть системного промпта |  | `SystemPrompt` |
| Н-14 | раздел справки о себе | self-info section | Раздел справки, которую агент читает о себе по требованию | [Знания агента о себе](agent-loop.md#знания-агента-о-себе) | `self_info`, `topic`, `self.*` |
| Н-15 | набор оценки | eval set | Набор примеров для оценки агента | [Самоулучшение](self-improvement.md#самоулучшение) | `Eval*`, `eval_scores` |
| Н-16 | ворота промпта | `PromptGate` | Проверка изменения промпта набором оценки | [Самоулучшение](self-improvement.md#самоулучшение) | `PromptGate`, `IMPROVE_GATE` |
| Н-17 | разбор трасс | trace review | Агент читает свои трассы и ищет ошибки | [Самоулучшение](self-improvement.md#самоулучшение) | `trace_review`, `TraceReviewRepository` |
| Н-18 | предложение улучшения | improvement | Предложенное агентом изменение себя | [Самоулучшение](self-improvement.md#самоулучшение) | `Improvements`, `improvements`, `/proposals` |
| Н-19 | экспорт агента; архив проекта | `AgentExport`; `ProjectArchive` | Перенос данных экземпляра или проекта | [Экспорт и импорт агента](operations.md#экспорт-и-импорт-агента) | `AgentExport`, `AgentImport` |

### Проекты, контексты и прочее (В3)

| № | Русское имя | Английское имя | Что это | Где описано | Сейчас в коде |
|---|---|---|---|---|---|
| Т-1 | проект | project | Именованная работа участника со своим описанием, папкой, скиллами, заданиями, секретами и местами | [Планировщик и проекты](scheduler.md#планировщик-и-проекты) | `Project`, `projects` |
| Т-2 | активный проект | active project | Проект, к которому привязано место текущей беседы |  | `active`, `activate`, `chat_projects` |
| Т-3 | контекст работы | work context (`WorkContext`; `RunContext` уже занят журналом) | От чьего имени и в чьих границах идёт запуск: участник, проект или владельцы агента; определяет папку, секреты, MCP и файл памяти | [Папка контекста](agent-loop.md#папка-контекста) | `context` (`mcp_connections.context`, `secret_inheritance.context`), `ToolContext` |
| Т-4 | контекст модели | model context | Текст, который уходит модели в одном запросе | [Контекст модели](agent-loop.md#контекст-модели) | context window, `ContextBudget`, `ContextLimits`, `CONTEXT_MAX_TOKENS` |
| Т-5 | ресурсы проекта | project resources | Что принадлежит проекту: папка, скиллы, задания, секреты, почтовые ящики, MCP | [Ресурсы проекта](participants.md#ресурсы-проекта) | `ResourcesTopic` |
| Т-6 | профиль браузера | browser profile | Сохранённое состояние браузера со входами — участника или проекта | [Входы в браузере и профиль проекта](internet.md#входы-в-браузере-и-профиль-проекта) | browser profile, `storage/browser` |
| Т-7 | вызов инструмента | tool call | Одно обращение модели к инструменту и его исход |  | `tool_calls`, `StoredToolCall`, `ToolCallStatus`, `Mercurius\Llm\ToolCall` |
| Т-8 | отзыв о запуске | run feedback | Оценка ответа запуска участником (?) |  | `RunFeedback`, `run_feedback`, `fb:` |
| Т-9 | WebSocket API | WebSocket API (`WsApiGateway`, `WsApiSession`, `WsApiLists`) | Программный вход для клиентов без мессенджера | brief/operations.md | `ApiGateway`, `ApiSession`, `/api/ws`, `WebsocketChannel` |
| Т-10 | проверка экземпляра | health check | Проверка, что экземпляр и его части работают | [Поставка и обслуживание](operations.md#поставка-и-обслуживание) | `Doctor`, `HealthService`, `HealthReport`, `/doctor`, `/health` |

## Имена хранения

Имя, которое по решению владельца 2026-12-08 не меняется, хотя расходится со словарём: оно уходит по протоколу
между версиями, и чужая сторона его знает. Всё остальное — таблицы, колонки, хранимые значения, инструменты,
команды, переменные `.env`, метрики — называется по словарю и переименовывается в волне своей группы.

- методы и поля A2A, поля карточки агента;
- имена инструментов моста MCP (`places`, `peers`, `post`, `ask`, `message_send`, `project_subscribe` и другие);
- протокол устройства `mercurius-device.1`: типы кадров и поля;
- данные кнопок в уже отправленных сообщениях;
- формат `.mcp.json`;
- пути в песочнице (`/workspace/mcp`, `/workspace/p`) и адреса точек входа (`/connect/ws`, `/mcp`);
- флаги клиентов (`--server-key`).
