<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Closure;
use DateTimeInterface;
use InvalidArgumentException;
use Mercurius\Device\LinkParams;
use Mercurius\Device\MethodNotFound;
use Mercurius\Device\RpcError;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\Websocket\DuplicateMessage;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\Permission;
use OpenCCK\Domain\Messenger\AppChat;
use OpenCCK\Domain\Messenger\AppMessage;
use Psr\Log\LoggerInterface;

use function Mercurius\I18n\t;

/**
 * The methods of the client app over the device entrance (a device of the type chat): who the member is and what the
 * server can, the chats and what members do with them, the history, sending a message with a receipt, the replay of
 * missed events and stopping a run. Every call is checked against the rights of the member now — AppChats is the only
 * authority on them; a chat the member may not read looks missing. Creating and deleting chats, pages of the history
 * and the replay are bounded per device. A method this server does not know is `-32601`, so an older client keeps
 * working with a newer server.
 *
 * spec: brief/client-app.md#устройство-протокола
 * spec: brief/client-app.md#файлы-клиентского-приложения — `files.upload` and `files.get` give a one-time address over HTTP
 * spec: brief/client-app.md#места-мессенджеров-в-клиентском-приложении — a place of Telegram or Slack is a chat here too (AppPlaces)
 * spec: brief/client-app.md#отметки-чатов — `chats.read`, `chats.pin`, unread counts in `chats.list` (AppChatMarks)
 * spec: brief/client-app.md#страница-проекта — `projects.get`, `projects.files` (AppProjects); `chat.info` (AppChatInfo)
 * spec: brief/client-app.md#голос-в-клиентском-приложении — a recorded voice in `files.upload`, the feature `voice`
 * spec: brief/client-app.md#доступ-агента-к-устройству-из-клиента — `machines.code`, the feature `machines.connect`
 * ref: references/hermes-agent/tui_gateway/contracts/events.py@e96221f:L49-L61 (gateway.ready) — the first answer
 *      names the capabilities and the replay epoch; here the client asks for it with `app.hello`, a device key lets it
 *      in, and the member and the rights are checked on every call (docs/notes/hermes-agent-ui.md, section 2)
 */
final class AppProtocol {
    public const VERSION = 1;
    public const INVALID_PARAMS = -32602;
    public const FORBIDDEN = -32003;
    public const NOT_FOUND = -32004;
    public const LIMIT = RpcError::BUSY;
    /** the agent has no service for the method: spec: brief/client-app.md#группы-возможностей */
    public const NO_SERVICE = -32020;
    /** calls per device a minute: creating and deleting chats; pages of the history and the replay */
    public const CHATS_PER_MINUTE = 30;
    /** chats in one `chats.delete {chats}` */
    public const DELETE_MAX = 50;
    /** reads of one device a minute: a window of many panes reads each of them; the bound stops only a loop */
    public const READS_PER_MINUTE = 3000;
    /** messages and stops a device sends a minute */
    public const WRITES_PER_MINUTE = 60;
    /** layouts a device keeps a minute: about one a second while panes are moved, in each of its windows */
    public const LAYOUTS_PER_MINUTE = 300;
    /** changes of files and deeds of git a device asks for a minute */
    public const EDITS_PER_MINUTE = 600;
    /** the longest text of an answer said aloud in a conversation */
    public const SPEAK_MAX = 1500;
    /** answers said aloud a minute */
    public const SPEAKS_PER_MINUTE = 20;
    /** files a device asks to upload or download a minute */
    public const FILES_PER_MINUTE = 600;
    /** where a ticket of a file goes: PUT to upload, GET to download */
    public const FILES_PATH = "/api/app/files/";
    /** the devices whose calls are counted at once; the oldest is forgotten past it */
    private const DEVICES_COUNTED = 10_000;
    /** a file event larger than this goes without its content: files come over HTTP */
    private const FILE_INLINE = 262_144;
    /** an answer of the replay must fit one text of the device protocol */
    private const REPLY_MAX = LinkParams::MAX_TEXT - 4096;
    private const CHAT_PATTERN = '/^ws:[A-Za-z0-9_-]{1,64}$/D';

    /** @var array<string, list<float>> times of the bounded calls by device and kind, the oldest first */
    private array $calls = [];
    /** @var array<int, array{int, Closure(string, mixed): bool}> who is told of changed chats: member and notifier */
    private array $listeners = [];
    private int $next = 1;
    /** @var Closure(): float */
    private readonly Closure $clock;

    /**
     * @param Closure(IncomingMessage): mixed $messages where an accepted message goes: the queue of the chat
     * @param list<string> $messengers the messengers of this server, for the hello
     * @param (Closure(Member, string): bool)|null $stop stops the run of a chat as /stop does; true when something ran
     * @param (Closure(string): ?int)|null $askedBy the member who asked for the running request of a chat; null — not known
     * @param (Closure(): float)|null $clock seconds, for the bounds per minute
     */
    public function __construct(
        private readonly AppChats $chats,
        private readonly AppHistory $history,
        private readonly WebsocketMessenger $messenger,
        private readonly Closure $messages,
        private readonly LoggerInterface $logger,
        private readonly array $messengers = [WebsocketMessenger::NAME],
        private readonly ?Closure $stop = null,
        private readonly ?Closure $askedBy = null,
        ?Closure $clock = null,
        /** the layouts of panes; null — `layout.*` is not served */
        private readonly ?AppLayouts $layouts = null,
        /** the files of the chats and their tickets; null — `files.*` is not served */
        private readonly ?AppFiles $files = null,
        private readonly ?AppFileTickets $tickets = null,
        /** the places of other messengers; null — they are not served */
        private readonly ?AppPlaces $places = null,
    ) {
        $this->clock = $clock ?? static fn(): float => microtime(true);
    }

    /** chats.read and chats.pin a device sends a minute: a client marks a chat read as it is opened and scrolled */
    public const MARKS_PER_MINUTE = 60;
    /** details of steps a device asks for: a feed scrolled over asks for each it shows */
    public const STEPS_PER_MINUTE = 120;
    /** the longest a folder of a project is read in the sandbox */
    private const FOLDER_SECONDS = 45;
    /** a deed that talks to a remote repository, seconds */
    private const REMOTE_SECONDS = 170;
    /** a deed ends by itself: cut short from here it would leave the lock of git behind */
    private const DEED_SECONDS = 100;
    /** files named in one deed of git */
    private const PATHS_MAX = 1000;

    private ?AppChatMarks $marks = null;
    private ?AppProjects $projectPages = null;
    private ?AppChatInfo $info = null;

    /** @var (Closure(\OpenCCK\Domain\Messenger\Place, bool): bool)|null */
    private ?Closure $groupMode = null;

    /**
     * How a group of a messenger is switched: the place it is switched from, true — free; false — there is no approved group.
     *
     * spec: brief/channels.md#режим-агента-в-месте
     *
     * @param Closure(\OpenCCK\Domain\Messenger\Place, bool): bool $groupMode
     */
    public function useGroupMode(Closure $groupMode): void {
        $this->groupMode = $groupMode;
    }

    /** spec: brief/client-app.md#отметки-чатов — read and pinned chats, unread counts in the list */
    public function useMarks(AppChatMarks $marks): void {
        $this->marks = $marks;
    }

    /** spec: brief/client-app.md#страница-проекта — the card and the folder of a project */
    public function useProjects(AppProjects $projects): void {
        $this->projectPages = $projects;
    }

    /** spec: brief/client-app.md#сведения-для-шапки-чата — the project, model, effort and spend of a chat */
    public function useInfo(AppChatInfo $info): void {
        $this->info = $info;
    }

    /** @var (Closure(Member, ?\OpenCCK\Domain\Project\Project): array<string, mixed>)|null */
    private ?Closure $levelSettings = null;

    /**
     * spec: brief/client-app.md#файл-настроек — how the app looks in a chat by the settings files of its context
     *
     * @param Closure(Member, ?\OpenCCK\Domain\Project\Project): array<string, mixed> $settings
     * @param Closure(int): ?\OpenCCK\Domain\Project\Project $project
     */
    public function useLevelSettings(Closure $settings, Closure $project): void {
        $this->levelSettings = $settings;
        $this->settingsProject = $project;
    }

    /** @var (Closure(int): ?\OpenCCK\Domain\Project\Project)|null */
    private ?Closure $settingsProject = null;

    /** @var (Closure(\Mercurius\Messenger\IncomingCallback): mixed)|null */
    private ?Closure $presses = null;

    /**
     * spec: brief/agent-loop.md#место-карточки — a card in a private chat of the app is pressed in that chat
     *
     * @param Closure(\Mercurius\Messenger\IncomingCallback): mixed $presses where a press goes
     */
    public function usePresses(Closure $presses): void {
        $this->presses = $presses;
    }

    /** @var (Closure(Member, string, ?int, ?string): ?string)|null */
    private ?Closure $nextMessage = null;
    /** @var (Closure(Member): list<string>)|null */
    private ?Closure $nextModels = null;

    /**
     * spec: brief/client-app.md#подсказка-следующего-сообщения — what the member would likely write next in a chat
     *
     * @param Closure(Member, string, ?int, ?string): ?string $next the member, the chat, its project, the model chosen
     * @param Closure(Member): list<string> $models the models the member can choose for it
     */
    public function useNextMessage(Closure $next, Closure $models): void {
        $this->nextMessage = $next;
        $this->nextModels = $models;
    }

    /** @var (Closure(): list<string>)|null */
    private ?Closure $waitingChats = null;

    /**
     * The chats whose turn waits for a confirmation card.
     *
     * spec: brief/client-app.md#ход-ждёт-решения
     *
     * @param Closure(): list<string> $chats
     */
    public function useWaitingChats(Closure $chats): void {
        $this->waitingChats = $chats;
    }

    /** the most messages taken back at once */
    private const WITHDRAW_MAX = 50;
    /** @var (Closure(string, string): bool)|null */
    private ?Closure $withdraw = null;
    /** @var (Closure(string): list<string>)|null */
    private ?Closure $waitingNotes = null;

    /**
     * spec: brief/client-app.md#отзыв-сообщения — a message sent during a run is taken back until the model gets it
     *
     * @param Closure(string, string): bool $withdraw the chat and the message; false — the model has it
     * @param Closure(string): list<string> $waiting the messages of a chat that wait
     */
    public function useWithdrawal(Closure $withdraw, Closure $waiting): void {
        $this->withdraw = $withdraw;
        $this->waitingNotes = $waiting;
    }

    private ?AppSteps $steps = null;

    /** spec: brief/client-app.md#подробности-шага */
    public function useSteps(AppSteps $steps): void {
        $this->steps = $steps;
    }

    /** @var list<string> */
    private array $runLinks = [];

    /**
     * How the addresses of runs begin in the messages of this agent: a client opens such a link in its own panel.
     *
     * spec: brief/client-app.md#панель-просмотра
     * @param list<string> $beginnings
     */
    public function useRunLinks(array $beginnings): void {
        $this->runLinks = $beginnings;
    }

    private ?AppChatContext $chatContext = null;

    /** spec: brief/client-app.md#контекст-беседы-в-клиентском-приложении — the context of a private chat as a choice */
    public function useChatContext(AppChatContext $chatContext): void {
        $this->chatContext = $chatContext;
    }

    private ?AppChatModel $chatModel = null;

    /** spec: brief/models.md#модель-чата — an owner of the agent picks the model of a chat in the client app */
    public function useChatModel(AppChatModel $chatModel): void {
        $this->chatModel = $chatModel;
    }

    /**
     * The choice of a chat changed — in the app, by a command in a messenger, by the agent: the devices of who reads
     * the chat are told `chat.choice {chat}` and read its header again.
     *
     * spec: brief/client-app.md#сведения-для-шапки-чата — the model of a chat is shown as it is now
     */
    public function choiceChanged(string $messenger, string $chatId, string $threadId): void {
        $chat = $messenger === WebsocketMessenger::NAME ? $chatId : (string) new \OpenCCK\Domain\Messenger\Place($messenger, $chatId, $threadId);
        $members = [];
        foreach ($this->chats->listedTo($chat) as $personal) {
            if (preg_match('/^ws:p([1-9][0-9]{0,17})$/D', $personal, $match) === 1) {
                $members[(int) $match[1]] = true;
            }
        }
        foreach ($this->listeners as $key => [$memberId, $notify]) {
            if (isset($members[$memberId]) && !$notify('chat.choice', ['chat' => $chat])) {
                unset($this->listeners[$key]);
            }
        }
    }

    /** @var (Closure(): bool)|null whether speech of a voice message is recognised now */
    private ?Closure $speech = null;
    private ?AppSidebarNodes $sidebarNodes = null;
    private ?AppDictation $dictation = null;
    private ?AppSpeechStreams $speechStreams = null;

    /** spec: brief/client-app.md#диктовка-удержанием-пробела — the dictation of the client app, while speech is recognised */
    public function useDictation(AppDictation $dictation): void {
        $this->dictation = $dictation;
    }

    /** spec: brief/client-app.md#потоковая-диктовка — a dictation recognised while spoken, while a model takes a stream */
    public function useSpeechStreams(AppSpeechStreams $streams): void {
        $this->speechStreams = $streams;
    }

    private ?AppSpeechModels $speechModels = null;

    private ?AppConversations $conversations = null;
    /** @var ?Closure(Member, string, ?string): ?array{bytes: string, type: string} the speech of a text, for the voice of a conversation */
    private ?Closure $speak = null;
    /** @var ?Closure(): bool whether a model of speech synthesis is set now */
    private ?Closure $speaks = null;
    /** @var (Closure(): list<string>)|null the models of speech synthesis */
    private ?Closure $voices = null;

    /**
     * spec: brief/client-app.md#живой-разговор — a conversation with the agent by voice in a chat, while a model takes a
     * stream; `$speak` — the answers said aloud, while a model of speech synthesis is set
     *
     * @param ?Closure(Member, string, ?string): ?array{bytes: string, type: string} $speak the member, the text and the
     *        model the device chose (one of `$voices`; null — the first that speaks)
     * @param ?Closure(): bool $speaks whether a model of speech synthesis is set now
     * @param ?Closure(): list<string> $voices the models of speech synthesis, for the device to choose among
     */
    public function useConversations(AppConversations $conversations, ?Closure $speak = null, ?Closure $speaks = null, ?Closure $voices = null): void {
        $this->voices = $voices;
        $this->conversations = $conversations;
        $this->speak = $speak;
        $this->speaks = $speaks;
    }

    /** spec: brief/client-app.md#выбор-модели-диктовки — the models a member may dictate with */
    public function useSpeechModels(AppSpeechModels $models): void {
        $this->speechModels = $models;
    }

    /** spec: brief/client-app.md#вид-чат — without the store there are no open nodes and no `sidebar` feature */
    public function useSidebarNodes(AppSidebarNodes $nodes): void {
        $this->sidebarNodes = $nodes;
    }

    /**
     * spec: brief/client-app.md#голос-в-клиентском-приложении — the whisper service answers or a speech model is set
     *
     * @param Closure(): bool $speech
     */
    public function useSpeech(Closure $speech): void {
        $this->speech = $speech;
    }

    private ?AppDevices $appDevices = null;

    /** spec: brief/client-app.md#вход-в-клиентское-приложение — the devices of the member and a code for the next one */
    public function useDevices(AppDevices $devices): void {
        $this->appDevices = $devices;
    }

    private function devices(): AppDevices {
        return $this->appDevices ?? throw new MethodNotFound();
    }

    private ?AppManage $manageReads = null;

    /** spec: brief/client-app.md#чтения-разделов-управления — the sections of management and their actions */
    public function useManage(AppManage $manage): void {
        $this->manageReads = $manage;
    }

    private function manageReads(int $deviceId): AppManage {
        $manage = $this->manageReads ?? throw new MethodNotFound();
        $this->bound($deviceId, 'reads', self::READS_PER_MINUTE);
        return $manage;
    }

    /**
     * The project of a read of management: a number, or null — the agent's.
     *
     * @param array<array-key, mixed> $p
     */
    private static function projectOrNull(array $p): ?int {
        return array_key_exists('project', $p) && $p['project'] !== null ? self::int($p, 'project', 1) : null;
    }

    /**
     * @param array<array-key, mixed> $p
     * @return array{ok: bool, text: string}
     */
    private function editProject(Member $m, int $deviceId, array $p): array {
        $this->bound($deviceId, 'chats', self::CHATS_PER_MINUTE);
        $project = $p['project'] ?? null;
        if (!is_int($project) || $project < 1) {
            throw new RpcError('project', self::INVALID_PARAMS);
        }
        return $this->manageReads($deviceId)->editProject($m, $project, $p);
    }

    /**
     * @param array<array-key, mixed> $p
     * @return array<string, mixed>
     */
    private function manageAgent(Member $m, int $deviceId, array $p): array {
        return $this->manageReads($deviceId)->agent($m, self::string($p, 'section', 32), ($p['devices'] ?? false) === true);
    }

    private ?\OpenCCK\App\Agent\Model\ModelCatalogView $modelCatalog = null;

    public function useModelCatalog(\OpenCCK\App\Agent\Model\ModelCatalogView $catalog): void {
        $this->modelCatalog = $catalog;
    }

    /**
     * The models of the catalog that fit a category, for «add» of the section of models: only the owner of the agent,
     * who changes the lists.
     *
     * spec: brief/models.md#списки-категорий-в-клиентском-приложении
     *
     * @param array<array-key, mixed> $p
     * @return array{items: list<array{id: string, detail: string}>}
     */
    private function manageCatalog(Member $m, int $deviceId, array $p): array {
        $catalog = $this->modelCatalog ?? throw new MethodNotFound();
        if (!$m->isAgentOwner()) {
            throw new RpcError(\Mercurius\I18n\t('manage.forbidden'), self::FORBIDDEN);
        }
        $this->bound($deviceId, 'reads', self::READS_PER_MINUTE);
        $category = self::string($p, 'category', 20);
        if (\OpenCCK\App\Agent\Model\ModelListEditor::setting($category) === null) {
            throw new RpcError('category: one of ' . implode(', ', \OpenCCK\App\Agent\Model\ModelListEditor::categories()), self::INVALID_PARAMS);
        }
        $query = array_key_exists('query', $p) && $p['query'] !== null ? self::string($p, 'query', 100, true) : '';
        return ['items' => $catalog->fitting($category, $query)];
    }

    /**
     * @param Closure(): void $action
     * @return array{ok: true}
     */
    private function deviceAction(int $deviceId, Closure $action): array {
        $this->bound($deviceId, 'chats', self::CHATS_PER_MINUTE);
        $action();
        return ['ok' => true];
    }

    /** @return array{line: string, code: string, server: string, serverKey: string} */
    private function deviceInvite(Member $m, int $deviceId): array {
        $this->bound($deviceId, 'chats', self::CHATS_PER_MINUTE);
        return $this->devices()->invite($m);
    }

    /** the systems and processors a machine code is asked for, as the tool machine_connect takes them */
    private const MACHINE_OS = ['windows', 'linux', 'macos'];
    private const MACHINE_ARCH = ['amd64', 'arm64'];

    /**
     * A code for the connect client of this computer, by the rules of the tool machine_connect: the right machines, at
     * most EnrollCode::MAX_LIVE live codes, and the calls of a device bounded as the other device actions.
     *
     * spec: brief/client-app.md#доступ-агента-к-устройству-из-клиента
     *
     * @param array<array-key, mixed> $p
     * @return array{code: string, server: string, serverKey: string, expires: int}
     */
    private function machineCode(Member $m, int $deviceId, array $p): array {
        $devices = $this->devices();
        $this->bound($deviceId, 'chats', self::CHATS_PER_MINUTE);
        if (!in_array(self::string($p, 'os', 16), self::MACHINE_OS, true)) {
            throw new RpcError('os: windows, linux or macos', self::INVALID_PARAMS);
        }
        if (!in_array(self::string($p, 'arch', 16), self::MACHINE_ARCH, true)) {
            throw new RpcError('arch: amd64 or arm64', self::INVALID_PARAMS);
        }
        if (!$m->role->may(Permission::Machines)) {
            $this->logger->notice('Machine code refused: no right', ['member' => $m->id]);
            throw new RpcError('no right to connect machines: the agent owner gives it with a role', self::FORBIDDEN);
        }
        try {
            return $devices->machineCode($m);
        } catch (AppChatError) {
            throw new RpcError(sprintf('too many live machine codes: at most %d at once', \OpenCCK\App\Machine\EnrollCode::MAX_LIVE), self::LIMIT);
        }
    }

    /** @var (Closure(): list<array{key: string, group: string, about: string, value: string, source: string}>)|null */
    private ?Closure $settingsList = null;

    /**
     * The settings of the agent for the form of the client app: the same list `/settings` shows, secrets only as "set".
     * Changing one is `/set` sent into the chat — the same code, rights and journal.
     *
     * spec: brief/client-app.md#изменение-командой
     *
     * @param Closure(): list<array{key: string, group: string, about: string, value: string, source: string}> $list
     */
    public function useSettings(Closure $list): void {
        $this->settingsList = $list;
    }

    /** @return array{items: list<array{key: string, group: string, kind: string, about: string, value: string, source: string}>} */
    private function settings(Member $m, int $deviceId): array {
        $this->bound($deviceId, 'reads', self::READS_PER_MINUTE);
        $list = $this->settingsList ?? throw new MethodNotFound();
        if (!$m->isAgentOwner()) {
            $this->logger->notice('App settings refused', ['member' => $m->id]);
            throw new RpcError(AppChatError::FORBIDDEN, self::FORBIDDEN);
        }
        $items = [];
        foreach ($list() as $s) {
            $kind = \OpenCCK\App\Settings\SettingsCatalog::ALL[$s['key']][1] ?? \OpenCCK\App\Settings\SettingsCatalog::TEXT;
            $items[] = ['key' => $s['key'], 'group' => $s['group'], 'kind' => $kind, 'about' => $s['about'], 'value' => $s['value'], 'source' => $s['source']];
        }
        return ['items' => $items];
    }

    /**
     * Tells a device of a member when one of the member's chats changes (`chats.changed {}`); the key forgets it.
     *
     * @param Closure(string, mixed): bool $notify
     */
    public function attach(int $memberId, Closure $notify): int {
        $key = $this->next++;
        $this->listeners[$key] = [$memberId, $notify];
        return $key;
    }

    public function detach(int $key): void {
        unset($this->listeners[$key]);
    }

    /**
     * One call of a device of the member.
     *
     * @throws MethodNotFound a method this server does not know
     * @throws RpcError a refusal: bad params, not found, forbidden, a bound
     */
    public function call(Member $m, int $deviceId, string $method, mixed $params): mixed {
        $p = is_array($params) ? $params : [];
        if ($params !== null && !is_array($params)) {
            throw new RpcError('params: an object', self::INVALID_PARAMS);
        }
        $group = CapabilityGroups::ofMethod($method);
        if ($group !== null && !$this->has($group)) {
            throw new RpcError(sprintf(t('app.no_service'), t('app.group.' . $group)), self::NO_SERVICE);
        }
        // spec: brief/client-app.md#чтения-разделов-управления — reads only, in the language the client names
        if ($this->languages !== null && in_array($method, self::WORDED, true)) {
            return $this->languages->within($this->languages->allowed($p['lang'] ?? null), fn(): mixed => $this->answer($m, $deviceId, $method, $p));
        }
        return $this->answer($m, $deviceId, $method, $p);
    }

    /** Reads whose words are for the eyes of the person at the client. */
    private const WORDED = ['commands.list', 'manage.settings', 'manage.project', 'manage.skills', 'manage.skill', 'manage.mcp', 'manage.agent', 'manage.catalog', 'manage.models'];

    private ?\OpenCCK\Infrastructure\I18n\ScopedTranslator $languages = null;

    public function useLanguages(\OpenCCK\Infrastructure\I18n\ScopedTranslator $languages): void {
        $this->languages = $languages;
    }

    /**
     * @param array<array-key, mixed> $p
     * @throws MethodNotFound
     * @throws RpcError
     */
    private function answer(Member $m, int $deviceId, string $method, array $p): mixed {
        try {
            return match ($method) {
                'app.hello' => $this->hello($m),
                // spec: brief/client-app.md#устройство-протокола — a browser cannot ping the socket, so it checks the link by a call
                'app.ping' => [],
                'chats.list' => $this->list($m, $deviceId, $p),
                'chats.create' => $this->create($m, $deviceId, $p),
                'chats.rename' => $this->manage($m, $deviceId, $p, fn(int $id) => $this->chats->rename($m, $id, self::string($p, 'title', AppChat::MAX_TITLE * 4, true))),
                'chats.archive' => $this->manage($m, $deviceId, $p, fn(int $id) => $this->chats->archive($m, $id, self::bool($p, 'archived', true))),
                'chats.delete' => $this->delete($m, $deviceId, $p),
                'chats.invite' => $this->manage($m, $deviceId, $p, fn(int $id) => $this->chats->invite($m, $id, self::int($p, 'member', 1))),
                'chats.share' => $this->manage($m, $deviceId, $p, fn(int $id) => $this->chats->share($m, $id)),
                'chats.join' => $this->manage($m, $deviceId, $p, fn(int $id) => $this->chats->join($m, $id)),
                'chats.leave' => $this->manage($m, $deviceId, $p, function (int $id) use ($m): void {
                    $this->chats->leave($m, $id);
                    $this->marks?->left($m, AppChat::PREFIX . $id);
                }),
                'chats.mentionOnly' => $this->mentionOnly($m, $deviceId, $p),
                // spec: brief/channels.md#зеркало-места
                'chats.mirror' => $this->manage($m, $deviceId, $p, fn(int $id) => $this->chats->setMirror($m, $id, self::bool($p, 'on', true))),
                'chats.read' => $this->markRead($m, $deviceId, $p),
                'chats.pin' => $this->pin($m, $deviceId, $p),
                'chats.members' => $this->people($m, $deviceId, $p),
                'projects.list' => $this->projectList($m, $deviceId),
                'projects.get' => $this->projectGet($m, $deviceId, $p),
                'projects.create' => $this->projectCreate($m, $deviceId, $p),
                'projects.delete' => $this->projectDelete($m, $deviceId, $p),
                'projects.files' => $this->projectFiles($m, $deviceId, $p),
                // spec: brief/client-app.md#протокол-обозревателя
                'explorer.sources', 'explorer.list', 'explorer.read', 'explorer.find', 'explorer.watch' => $this->explorerCall($m, $deviceId, $method, $p),
                'git.repos', 'git.status', 'git.diff', 'git.file', 'git.log', 'git.commit', 'git.branches', 'git.compare', 'git.blame', 'git.create', 'git.drop' => $this->gitCall($m, $deviceId, $method, $p),
                'explorer.part' => $this->explorerPart($deviceId, $p),
                'explorer.write', 'explorer.make', 'explorer.move', 'explorer.drop' => $this->explorerEdit($m, $deviceId, $method, $p),
                'git.act' => $this->gitAct($m, $deviceId, $p),
                'git.author' => $this->gitAuthor($m, $deviceId, $p),
                'chat.info' => $this->chatInfo($m, $deviceId, $p),
                'chat.settings' => $this->chatSettings($m, $deviceId, $p),
                'chat.suggest' => $this->chatSuggest($m, $deviceId, $p),
                'suggest.models' => $this->suggestModels($m, $deviceId),
                'chat.press' => $this->chatPress($m, $deviceId, $p),
                'chat.step' => $this->stepDetail($m, $deviceId, $p),
                'run.steps' => $this->runSteps($m, $deviceId, $p),
                'run.step' => $this->runStep($m, $deviceId, $p),
                'chat.models' => $this->chatModels($m, $deviceId, $p),
                'chat.model' => $this->chatModelSet($m, $deviceId, $p),
                'chat.effort' => $this->chatEffortSet($m, $deviceId, $p),
                'chat.compaction' => $this->chatCompactionSet($m, $deviceId, $p),
                'chat.contexts' => $this->chatContexts($m, $deviceId, $p),
                'chat.context' => $this->chatContextSet($m, $deviceId, $p),
                'chat.history' => $this->page($m, $deviceId, $p),
                'chat.submit' => $this->submit($m, $deviceId, $p),
                'chat.since' => $this->since($m, $deviceId, $p),
                'chat.stop' => $this->stopRun($m, $deviceId, $p),
                'chat.withdraw' => $this->withdrawn($m, $deviceId, $p),
                'layout.get' => $this->layoutGet($m, $deviceId, $p),
                'layout.put' => $this->layoutPut($m, $deviceId, $p),
                'windows.list', 'windows.put', 'windows.remove' => $this->windowsCall($m, $deviceId, $method, $p),
                // spec: brief/client-app.md#задания-и-службы-в-приложении
                'jobs.contexts', 'jobs.list', 'jobs.runs', 'job.act' => $this->jobsCall($m, $deviceId, $method, $p),
                'daemons.list', 'daemon.act', 'daemon.log' => $this->daemonsCall($m, $deviceId, $method, $p),
                'background.list', 'background.act', 'background.log' => $this->backgroundCall($m, $deviceId, $method, $p),
                'subagents.list', 'subagent.act' => $this->subagentsCall($m, $deviceId, $method, $p),
                'machines.list', 'machine.act' => $this->machinesCall($m, $deviceId, $method, $p),
                // spec: brief/connections.md#живой-экран-и-звук
                'machine.displays', 'machine.watch.open', 'machine.watch.next', 'machine.watch.close', 'machine.watcher.forget' => $this->machineWatchCall($m, $deviceId, $method, $p),
                'browser.tabs', 'browser.tab', 'browser.shot' => $this->browserTabsCall($m, $deviceId, $method, $p),
                // spec: brief/internet.md#управление-вкладкой
                'browser.frame', 'browser.input', 'browser.go', 'browser.copy', 'browser.answer', 'browser.window', 'browser.upload', 'browser.saved' => $this->browserControlCall($m, $deviceId, $method, $p),
                'sidebar.get' => $this->sidebarGet($m, $deviceId),
                'sidebar.put' => $this->sidebarPut($m, $deviceId, $p),
                'commands.list' => ['items' => CommandCatalog::for($m->isAgentOwner())],
                'devices.list' => ['items' => $this->devices()->list($m, $deviceId)],
                'devices.rename' => $this->deviceAction($deviceId, fn() => $this->devices()->rename($m, self::int($p, 'device', 1), self::string($p, 'name', 40))),
                'devices.revoke' => $this->deviceAction($deviceId, fn() => $this->devices()->revoke($m, self::int($p, 'device', 1))),
                'devices.invite' => $this->deviceInvite($m, $deviceId),
                'machines.code' => $this->machineCode($m, $deviceId, $p),
                'manage.settings' => $this->settings($m, $deviceId),
                'manage.project' => $this->manageReads($deviceId)->project($m, self::int($p, 'project', 1)),
                'manage.skills' => $this->manageReads($deviceId)->skills($m, self::projectOrNull($p)),
                // spec: brief/client-app.md#просмотр-скилла
                'manage.skill' => $this->manageReads($deviceId)->skill($m, self::projectOrNull($p), self::string($p, 'name', 80), isset($p['file']) ? self::string($p, 'file', 300) : null),
                // spec: brief/skills-mcp.md#включение-и-выключение-скилла
                'manage.skill.turn' => $this->manageReads($deviceId)->turnSkill($m, self::projectOrNull($p), self::string($p, 'name', 80), ($p['on'] ?? false) === true),
                'manage.mcp' => $this->manageReads($deviceId)->mcp($m, self::projectOrNull($p), ($p['own'] ?? false) === true),
                'manage.agent' => $this->manageAgent($m, $deviceId, $p),
                'manage.catalog' => $this->manageCatalog($m, $deviceId, $p),
                'manage.models' => $this->manageReads($deviceId)->board($m),
                // spec: brief/client-app.md#параметры-проекта-в-управлении
                'project.edit' => $this->editProject($m, $deviceId, $p),
                'files.upload' => $this->upload($m, $deviceId, $p),
                'speech.models' => $this->dictationModels($m),
                'speech.text' => $this->dictate($m, $deviceId, $p),
                'speech.stream.open' => $this->streamOpen($m, $deviceId, $p),
                'speech.stream.audio' => $this->streamAudio($m, $deviceId, $p),
                'speech.stream.close' => $this->streamClose($m, $deviceId, $p),
                'speech.stream.cancel' => $this->streamCancel($m, $deviceId, $p),
                'conversation.open' => $this->conversationOpen($m, $deviceId, $p),
                'conversation.audio' => $this->conversationAudio($m, $deviceId, $p),
                'conversation.close' => $this->conversationClose($m, $deviceId, $p),
                'conversation.speak' => $this->conversationSpeak($m, $deviceId, $p),
                'speech.voices' => $this->speechVoices($m, $deviceId),
                'conversation.model' => $this->conversationModel($deviceId),
                'files.get' => $this->download($m, $deviceId, $p),
                default => throw new MethodNotFound(),
            };
        } catch (AppChatError $e) {
            throw new RpcError($e->reason, match ($e->reason) {
                AppChatError::FORBIDDEN => self::FORBIDDEN,
                AppChatError::LIMIT, AppChatError::BUSY => self::LIMIT,
                AppChatError::TITLE, AppChatError::LAYOUT, AppChatError::PATH, AppChatError::NODES => self::INVALID_PARAMS,
                default => self::NOT_FOUND,
            });
        }
    }

    /**
     * A frame of the adapter as the event a device of the client app gets: `{chat, seq, type, payload}`; a receipt, an
     * answer to a press and typing have no number. A file too big for one text of the protocol goes without its content.
     *
     * @param array<array-key, mixed> $frame
     * @return array<string, mixed>
     */
    public static function event(array $frame): array {
        /** @var mixed $chat */
        $chat = $frame['chat'] ?? null;
        /** @var mixed $seq */
        $seq = $frame['seq'] ?? null;
        /** @var mixed $type */
        $type = $frame['type'] ?? null;
        $payload = $frame;
        unset($payload['chat'], $payload['seq'], $payload['type']);
        /** @var mixed $content */
        $content = $payload['content_base64'] ?? null;
        if ($type === 'file' && is_string($content) && strlen($content) > self::FILE_INLINE) {
            unset($payload['content_base64']);
            $payload['too_big'] = true;
            // spec: brief/client-app.md#файлы-клиентского-приложения — the client asks files.get for it
            /** @var mixed $id */
            $id = $payload['id'] ?? null;
            $payload['file'] = is_string($id) ? $id : null;
        }
        $event = ['chat' => is_string($chat) ? $chat : ''];
        if (is_int($seq)) {
            $event['seq'] = $seq;
        }
        $event['type'] = is_string($type) ? $type : '';
        $event['payload'] = $payload === [] ? new \stdClass() : $payload;
        return $event;
    }

    private ?CapabilityGroups $groups = null;

    public function useGroups(CapabilityGroups $groups): void {
        $this->groups = $groups;
    }

    private function has(string $group): bool {
        return $this->groups === null || $this->groups->up($group);
    }

    /**
     * A service of the agent came up or fell: every device is told `agent.changed {}` and asks `app.hello` again.
     *
     * spec: brief/client-app.md#группы-возможностей
     */
    public function groupsChanged(): void {
        foreach ($this->listeners as $key => [, $notify]) {
            if (!$notify('agent.changed', new \stdClass())) {
                unset($this->listeners[$key]);
            }
        }
    }

    /** @return array<string, mixed> */
    private function hello(Member $m): array {
        // spec: brief/client-app.md#группы-возможностей — what needs a service is offered while the service works
        $files = $this->explorer !== null && $this->has(CapabilityGroups::FILES);
        return [
            'protocol' => self::VERSION,
            'epoch' => $this->messenger->epoch(),
            'member' => ['id' => $m->id, 'name' => $m->displayName],
            'messengers' => $this->messengers,
            'limits' => ($this->files === null ? [] : ['upload' => $this->files->uploadMax()]) + ['text' => AppMessage::TEXT_MAX, 'files' => AppMessage::FILES_MAX, 'page' => AppHistory::PAGE_MAX, 'chats' => AppChat::MAX_OF_MEMBER],
            'rights' => ['agentOwner' => $m->isAgentOwner()],
            // spec: brief/client-app.md#чтения-разделов-управления — the sections of the agent this member opens
            'manage' => $this->manageReads?->sections($m, $this->settingsList !== null) ?? [],
            'groups' => $this->groups?->of($m) ?? [],
            // spec: brief/client-app.md#устройство-протокола — what this server serves beyond version 1, so a client does
            //       not call what is not there
            'features' => array_values(array_filter([
                $this->marks !== null ? 'marks' : null,
                'members',
                // spec: brief/client-app.md#чаты-клиентского-приложения — a selection deleted in one call
                'bulk',
                // spec: brief/client-app.md#окно-ленты — pages newer than a row, and the row of every item
                'newer',
                // spec: brief/client-app.md#личный-чат-становится-общим — a private chat of a project made shared
                'share',
                $this->projectPages !== null ? 'project' : null,
                // spec: brief/client-app.md#создание-и-удаление-проекта-в-приложении
                $this->projectPages?->deletes() === true ? 'projects.edit' : null,
                // spec: brief/client-app.md#протокол-обозревателя — the files of a context
                $files ? 'explorer' : null,
                $files && $this->git !== null ? 'explorer.git' : null,
                $files && $this->explorer->hasMachines() ? 'explorer.machines' : null,
                $files && $this->git !== null ? 'explorer.history' : null,
                // spec: brief/client-app.md#ветки-и-сравнение
                $files && $this->git !== null ? 'explorer.branches' : null,
                // spec: brief/client-app.md#действия-git-и-удалённые-репозитории
                $files && $this->git !== null && $this->deeds !== null ? 'explorer.act' : null,
                // spec: brief/client-app.md#правка-файлов
                $files && $this->edits !== null ? 'explorer.edit' : null,
                // a text past one message comes by parts
                $files && $this->edits !== null ? 'explorer.parts' : null,
                $this->info !== null ? 'info' : null,
                // spec: brief/client-app.md#файл-настроек — `chat.settings`: the view of a chat by the settings files
                $this->levelSettings !== null ? 'settings' : null,
                // spec: brief/client-app.md#подсказка-следующего-сообщения
                $this->nextMessage !== null ? 'suggest' : null,
                $this->nextModels !== null ? 'suggest.models' : null,
                // spec: brief/client-app.md#отзыв-сообщения
                $this->withdraw !== null ? 'withdraw' : null,
                // spec: brief/agent-loop.md#место-карточки
                $this->presses !== null ? 'press' : null,
                // spec: brief/client-app.md#подробности-шага — steps in the history and what is behind them
                $this->steps !== null ? 'steps' : null,
                // a run read by its number, wherever it went: a link of another messenger leads to it
                $this->steps?->readsRuns() === true ? 'runs' : null,
                // spec: brief/client-app.md#видео-в-чате — `files.get {stream}`: an address a player reads by parts
                $this->files !== null ? 'stream' : null,
                // spec: brief/models.md#команды-model-и-effort — the model and the effort of a chat, for who has the permission
                $this->chatModel !== null && \OpenCCK\App\Service\ChatChoices::may($m) ? 'model' : null,
                // spec: brief/agent-loop.md#точка-сжатия-чата
                $this->chatModel?->setsCompaction() === true && \OpenCCK\App\Service\ChatChoices::may($m) ? 'compaction' : null,
                // spec: brief/client-app.md#контекст-беседы-в-клиентском-приложении — the context of a private chat
                $this->chatContext !== null ? 'context' : null,
                $this->manageReads !== null ? 'manage' : null,
                // spec: brief/client-app.md#окна-приложения — the windows of the app and the layout of each
                $this->windows !== null ? 'windows' : null,
                // spec: brief/client-app.md#задания-и-службы-в-приложении — jobs in a panel of the console and on the page of a project
                $this->jobs !== null ? 'jobs' : null,
                // spec: brief/client-app.md#задания-и-службы-в-приложении — daemons the same way
                $this->daemons !== null && $this->has(CapabilityGroups::DAEMONS) ? 'daemons' : null,
                // spec: brief/client-app.md#задания-и-службы-в-приложении — what runs now, above the jobs
                $this->background !== null ? 'background' : null,
                $this->subagents !== null ? 'subagents' : null,
                // spec: brief/client-app.md#задания-и-службы-в-приложении — the machines of a context
                $this->machinesPanel !== null && $this->has(CapabilityGroups::MACHINES) ? 'machines' : null,
                $this->browserTabs !== null && $this->has(CapabilityGroups::BROWSER) ? 'browser.tabs' : null,
                // spec: brief/internet.md#управление-вкладкой — a member acts in a tab: frames, input, answers, files
                $this->browserControl !== null && $this->has(CapabilityGroups::BROWSER) ? 'browser.control' : null,
                // spec: brief/scheduler.md#журнал-запусков-заданий — the runs of a job under it in the list
                $this->jobs?->keepsRuns() === true ? 'jobs.runs' : null,
                // spec: brief/channels.md#зеркало-места — a shared chat in the mirror of its project or apart
                'mirror',
                // spec: brief/client-app.md#раздел-модели — the models of the agent for its owner, in tabs
                $this->manageReads !== null && $m->isAgentOwner() ? 'manage.models' : null,
                // spec: brief/client-app.md#просмотр-скилла — a skill opens beside the section, not as an answer of the agent
                $this->manageReads?->opensSkills() === true && $m->isAgentOwner() ? 'manage.skill' : null,
                $this->manageReads?->turnsSkills() === true && $m->isAgentOwner() ? 'manage.skill.turn' : null,
                // spec: brief/client-app.md#вид-чат — the open projects of the list kept on the server
                $this->sidebarNodes !== null ? 'sidebar' : null,
                // spec: brief/client-app.md#голос-в-клиентском-приложении — without recognition there is no record button
                $this->speech !== null && ($this->speech)() ? 'voice' : null,
                $this->dictation !== null && $this->speech !== null && ($this->speech)() ? 'dictation' : null,
                // spec: brief/client-app.md#потоковая-диктовка — the stream only beside the dictation by file, its fallback
                $this->dictation !== null && $this->speech !== null && ($this->speech)() && ($this->speechStreams?->available() ?? false) ? 'dictation.stream' : null,
                // spec: brief/client-app.md#выбор-модели-диктовки — the member picks the model of their dictation
                $this->dictation !== null && $this->speech !== null && ($this->speech)() && $this->speechModels !== null ? 'dictation.models' : null,
                // spec: brief/client-app.md#живой-разговор — while a model takes a stream; voices and the voice of the answers beside it
                $this->talking() ? 'conversation' : null,
                $this->talking() && ($this->conversations?->speakers() ?? false) ? 'conversation.speakers' : null,
                $this->talking() && $this->speak !== null && ($this->speaks === null || ($this->speaks)()) ? 'conversation.voice' : null,
                // spec: brief/client-app.md#доступ-агента-к-устройству-из-клиента — «Connect this computer» for who may
                $this->appDevices !== null && $this->has(CapabilityGroups::MACHINES) && $m->role->may(Permission::Machines) ? 'machines.connect' : null,
            ])),
        ] + ($this->runLinks === [] || $this->steps?->readsRuns() !== true ? [] : ['runLinks' => $this->runLinks])
            + ($this->tabLinks === [] || !$this->has(CapabilityGroups::BROWSER) ? [] : ['tabLinks' => $this->tabLinks]);
    }

    /**
     * The member read the chat up to now; their devices are told the list changed.
     *
     * spec: brief/client-app.md#отметки-чатов
     *
     * @param array<array-key, mixed> $p
     * @return array{ok: true}
     */
    private function markRead(Member $m, int $deviceId, array $p): array {
        $marks = $this->marks ?? throw new MethodNotFound();
        $this->bound($deviceId, 'marks', self::MARKS_PER_MINUTE);
        $chat = $this->readable($m, $p, 'read');
        $marks->read($m, $chat);
        $this->changed([WebsocketMessenger::PREFIX . 'p' . $m->id]);
        return ['ok' => true];
    }

    /**
     * Pins or unpins a chat the member reads; past AppChatMarkRepository::PINNED_MAX pinned — `-32005`.
     *
     * @param array<array-key, mixed> $p
     * @return array{ok: true}
     */
    private function pin(Member $m, int $deviceId, array $p): array {
        $marks = $this->marks ?? throw new MethodNotFound();
        $this->bound($deviceId, 'marks', self::MARKS_PER_MINUTE);
        $chat = $this->readable($m, $p, 'pin');
        if (!array_key_exists('pinned', $p)) {
            throw new RpcError('pinned: true or false', self::INVALID_PARAMS);
        }
        if (!$marks->pin($m, $chat, self::bool($p, 'pinned', true))) {
            throw new RpcError('too many pinned', self::LIMIT);
        }
        $this->changed([WebsocketMessenger::PREFIX . 'p' . $m->id]);
        return ['ok' => true];
    }

    /** A message of the member marks the chat read: who writes has seen what came before. */
    private function readByWriting(Member $m, string $chat): void {
        try {
            $this->marks?->read($m, $chat);
        } catch (\Throwable $e) {
            $this->logger->warning('App chat read mark not kept', ['member' => $m->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Who is in a chat the member reads.
     *
     * spec: brief/client-app.md#участники-общего-чата
     *
     * @param array<array-key, mixed> $p
     * @return array{items: list<array{id: int, name: string, creator: bool}>}
     */
    private function people(Member $m, int $deviceId, array $p): array {
        $this->bound($deviceId, 'reads', self::READS_PER_MINUTE);
        $chat = $this->readable($m, $p, 'members');
        return ['items' => $this->chats->people($m, $chat) ?? throw new RpcError(AppChatError::NOT_FOUND, self::NOT_FOUND)];
    }

    /**
     * spec: brief/client-app.md#страница-проекта — the projects of the member, by a method of the protocol
     *
     * @return array{items: list<array<string, mixed>>}
     */
    private function projectList(Member $m, int $deviceId): array {
        $pages = $this->projectPages ?? throw new MethodNotFound();
        $this->bound($deviceId, 'reads', self::READS_PER_MINUTE);
        return ['items' => $pages->list($m)];
    }

    /**
     * @param array<array-key, mixed> $p
     * @return array<string, mixed>
     */
    private function projectCreate(Member $m, int $deviceId, array $p): array {
        $pages = $this->projectPages ?? throw new MethodNotFound();
        $this->bound($deviceId, 'chats', self::CHATS_PER_MINUTE);
        return $pages->create($m, self::string($p, 'name', \OpenCCK\Domain\Project\Project::NAME_MAX * 4));
    }

    /**
     * @param array<array-key, mixed> $p
     * @return array{ok: bool, text: string}
     */
    private function projectDelete(Member $m, int $deviceId, array $p): array {
        $pages = $this->projectPages ?? throw new MethodNotFound();
        $this->bound($deviceId, 'chats', self::CHATS_PER_MINUTE);
        return $pages->delete($m, self::int($p, 'project', 1), self::string($p, 'name', \OpenCCK\Domain\Project\Project::NAME_MAX * 4));
    }

    private bool $projectsChanged = false;

    /**
     * The list of projects changed — created, deleted, renamed, given, handed over — here, by a command or by the
     * agent: every device is told `projects.changed {}` once a second at most and reads its own list again. The event
     * names no project, so it goes to all.
     *
     * spec: brief/client-app.md#создание-и-удаление-проекта-в-приложении
     */
    public function projectsChanged(): void {
        if ($this->projectsChanged) {
            return;
        }
        $this->projectsChanged = true;
        \Revolt\EventLoop::delay(1.0, function (): void {
            $this->projectsChanged = false;
            foreach ($this->listeners as $key => [, $notify]) {
                if (!$notify('projects.changed', new \stdClass())) {
                    unset($this->listeners[$key]);
                }
            }
        });
    }

    /**
     * @param array<array-key, mixed> $p
     * @return array<string, mixed>
     */
    private function projectGet(Member $m, int $deviceId, array $p): array {
        $pages = $this->projectPages ?? throw new MethodNotFound();
        $this->bound($deviceId, 'reads', self::READS_PER_MINUTE);
        return $pages->get($m, self::int($p, 'project', 1));
    }

    /**
     * One level of the folder of a project: names and sizes, never the content. Counted with the files of a device:
     * each call reads the sandbox.
     *
     * @param array<array-key, mixed> $p
     * @return array<string, mixed>
     */
    private function projectFiles(Member $m, int $deviceId, array $p): array {
        $pages = $this->projectPages ?? throw new MethodNotFound();
        $this->bound($deviceId, 'files', self::FILES_PER_MINUTE);
        $project = self::int($p, 'project', 1);
        $path = array_key_exists('path', $p) && $p['path'] !== null ? self::string($p, 'path', AppProjects::PATH_MAX, true) : '';
        return $pages->files($m, $project, $path, new \Amp\TimeoutCancellation(self::FOLDER_SECONDS));
    }

    /** calls of the explorer a device makes a minute: a tree opened anew asks for its folders by sixteen */
    public const EXPLORER_PER_MINUTE = 3000;
    /** parts of a long text a device sends a minute */
    public const PARTS_PER_MINUTE = 1200;
    private ?FileExplorer $explorer = null;

    /** spec: brief/client-app.md#обозреватель-файлов */
    public function useExplorer(FileExplorer $explorer): void {
        $this->explorer = $explorer;
    }

    /**
     * spec: brief/client-app.md#протокол-обозревателя
     *
     * @param array<array-key, mixed> $p
     * @return array<string, mixed>
     */
    private function explorerCall(Member $m, int $deviceId, string $method, array $p): array {
        $explorer = $this->explorer ?? throw new MethodNotFound();
        $this->bound($deviceId, 'explorer', self::EXPLORER_PER_MINUTE);
        if ($method === 'explorer.sources') {
            $context = self::string($p, 'context', 40);
            return ['items' => array_map(fn(array $s): array => $s + ['edit' => $this->edits?->may($m, $s['id'], $context) === true], $explorer->sources($m, $context))];
        }
        $source = self::string($p, 'source', 80);
        $time = new \Amp\TimeoutCancellation(self::FOLDER_SECONDS);
        if ($method === 'explorer.find') {
            return $explorer->find($m, $source, self::string($p, 'query', FileExplorer::QUERY_MAX), $time);
        }
        if ($method === 'explorer.watch') {
            return ['for' => $explorer->watch($m, $source, $deviceId, ($p['paths'] ?? null) === [] ? [] : self::paths($p), $time)];
        }
        if ($method === 'explorer.list') {
            /** @var mixed $given */
            $given = $p['paths'] ?? null;
            $paths = [];
            /** @var mixed $path */
            foreach (is_array($given) ? $given : [null] as $path) {
                $paths[] = is_string($path) ? $path : throw new RpcError('paths: a list of strings', self::INVALID_PARAMS);
            }
            return ['folders' => $explorer->list($m, $source, $paths, $time)];
        }
        $tickets = $this->tickets ?? throw new MethodNotFound();
        $about = $explorer->about($m, $source, self::string($p, 'path', AppProjects::PATH_MAX), self::bool($p, 'consent', false), $time);
        $file = $about['file'];
        unset($about['file']);
        return $about + ['url' => $file === null ? null : self::FILES_PATH . $tickets->issue($deviceId, $m->id, $source, AppFileTickets::SOURCE, $file)];
    }

    private ?SourceEdits $edits = null;
    private ?TextParts $parts = null;

    /** spec: brief/client-app.md#правка-файлов */
    public function useEdits(SourceEdits $edits): void {
        $this->edits = $edits;
    }

    /**
     * A part of a text that is too long for one message: `explorer.write` with its `parts` takes the whole.
     *
     * @param array<array-key, mixed> $p
     * @return array{ok: true}
     */
    private function explorerPart(int $deviceId, array $p): array {
        if ($this->edits === null) {
            throw new MethodNotFound();
        }
        $this->bound($deviceId, 'parts', self::PARTS_PER_MINUTE);
        ($this->parts ??= new TextParts($this->clock))->add($deviceId, self::string($p, 'id', 64), self::int($p, 'n', 0), self::string($p, 'text', TextParts::PART_MAX));
        return ['ok' => true];
    }

    /**
     * A person edits the files of a source.
     *
     * @param array<array-key, mixed> $p
     * @return array<string, mixed>
     */
    private function explorerEdit(Member $m, int $deviceId, string $method, array $p): array {
        $edits = $this->edits ?? throw new MethodNotFound();
        $this->bound($deviceId, 'edits', self::EDITS_PER_MINUTE);
        $source = self::string($p, 'source', 80);
        $path = self::string($p, 'path', AppProjects::PATH_MAX);
        $consent = self::bool($p, 'consent', false);
        $time = new \Amp\TimeoutCancellation(self::DEED_SECONDS);
        return match ($method) {
            'explorer.write' => $edits->write($m, $source, $path, isset($p['parts'])
                ? ($this->parts?->take($deviceId, self::string($p, 'parts', 64)) ?? throw new AppChatError(AppChatError::LIMIT))
                : self::string($p, 'text', SourceEdits::TEXT_MAX, true), self::string($p, 'sha256', 64, true), $consent, $time),
            'explorer.make' => match (self::string($p, 'kind', 10)) {
                'folder' => $edits->folder($m, $source, $path, $time),
                'file' => $edits->write($m, $source, $path, '', '', $consent, $time),
                default => throw new RpcError('kind: file or folder', self::INVALID_PARAMS),
            },
            'explorer.move' => $edits->move($m, $source, $path, self::string($p, 'to', AppProjects::PATH_MAX), $consent, $time),
            default => $edits->drop($m, $source, $path, self::bool($p, 'agreed', false), self::bool($p, 'forever', false), $time),
        };
    }

    private ?SourceDeeds $deeds = null;

    /** spec: brief/client-app.md#действия-git-и-удалённые-репозитории */
    public function useDeeds(SourceDeeds $deeds): void {
        $this->deeds = $deeds;
    }

    /**
     * What a person does to a repository, by the name of the deed.
     *
     * @param array<array-key, mixed> $p
     * @return array<string, mixed>
     */
    private function gitAct(Member $m, int $deviceId, array $p): array {
        $deeds = $this->deeds ?? throw new MethodNotFound();
        $op = self::string($p, 'op', 20);
        // the names of what there is change nothing
        $this->bound($deviceId, $op === 'remotes' || $op === 'accesses' ? 'explorer' : 'edits', $op === 'remotes' || $op === 'accesses' ? self::EXPLORER_PER_MINUTE : self::EDITS_PER_MINUTE);
        $source = self::string($p, 'source', 80);
        $time = new \Amp\TimeoutCancellation(in_array($op, ['fetch', 'pull', 'push'], true) ? self::REMOTE_SECONDS : self::DEED_SECONDS);
        if ($op === 'accesses') {
            return $deeds->accesses($m, $source);
        }
        $url = static fn(): string => self::string($p, 'url', 1000);
        if ($op === 'access') {
            return $deeds->setAccess($m, $source, $url(), self::string($p, 'kind', 10, true), self::string($p, 'name', 256, true), self::string($p, 'user', 400, true));
        }
        $repo = self::string($p, 'repo', AppProjects::PATH_MAX, true);
        $agreed = self::bool($p, 'agreed', false);
        $name = static fn(): string => self::string($p, 'name', 64);
        return match ($op) {
            'stage' => $deeds->index($m, $source, $repo, true, ($p['paths'] ?? null) === null ? null : self::paths($p), $agreed, $time),
            'unstage' => $deeds->index($m, $source, $repo, false, ($p['paths'] ?? null) === null ? null : self::paths($p), $agreed, $time),
            'restore' => $deeds->restore($m, $source, $repo, self::paths($p), self::bool($p, 'head', false), $agreed, $time),
            'commit' => $deeds->commit($m, $source, $repo, self::string($p, 'message', \OpenCCK\App\Agent\Sandbox\GitDeed::MESSAGE_MAX), self::string($p, 'head', 64, true), self::string($p, 'branch', 200, true), self::string($p, 'staged', 64), $agreed, $time),
            'remotes' => $deeds->remotes($m, $source, $repo, $time),
            'remote.set' => $deeds->setRemote($m, $source, $repo, $name(), $url(), $time),
            'remote.drop' => $deeds->dropRemote($m, $source, $repo, $name(), $agreed, $time),
            'fetch', 'pull' => $deeds->net($m, $source, $repo, $op, $name(), $url(), '', '', false, $time),
            'push' => $deeds->net($m, $source, $repo, 'push', $name(), $url(), self::string($p, 'branch', 200), self::string($p, 'head', 64), $agreed, $time),
            default => throw new RpcError('op: a deed of git', self::INVALID_PARAMS),
        };
    }

    /**
     * @param array<array-key, mixed> $p
     * @return list<string>
     * @throws RpcError
     */
    private static function paths(array $p): array {
        $given = $p['paths'] ?? null;
        $paths = is_array($given) ? array_values(array_filter($given, static fn(mixed $path): bool => is_string($path) && strlen($path) <= AppProjects::PATH_MAX)) : [];
        if (!is_array($given) || $paths === [] || count($paths) !== count($given) || count($paths) > self::PATHS_MAX) {
            throw new RpcError('paths: files of the repository', self::INVALID_PARAMS);
        }
        return $paths;
    }

    /**
     * Whose name stands in the commits of the member; with `name` and `mail` — sets it.
     *
     * spec: brief/client-app.md#автор-коммитов-участника
     *
     * @param array<array-key, mixed> $p
     * @return array<string, mixed>
     */
    private function gitAuthor(Member $m, int $deviceId, array $p): array {
        $deeds = $this->deeds ?? throw new MethodNotFound();
        if (!isset($p['name']) && !isset($p['mail'])) {
            $this->bound($deviceId, 'explorer', self::EXPLORER_PER_MINUTE);
            return $deeds->author($m);
        }
        $this->bound($deviceId, 'writes', self::WRITES_PER_MINUTE);
        return $deeds->setAuthor($m, self::string($p, 'name', 400, true), self::string($p, 'mail', 200, true));
    }

    private ?SourceGit $git = null;

    /** spec: brief/client-app.md#чтение-git-в-песочнице */
    public function useGit(SourceGit $git): void {
        $this->git = $git;
    }

    /**
     * spec: brief/client-app.md#протокол-обозревателя
     *
     * @param array<array-key, mixed> $p
     * @return array<string, mixed>
     */
    private function gitCall(Member $m, int $deviceId, string $method, array $p): array {
        $git = $this->git ?? throw new MethodNotFound();
        $this->bound($deviceId, 'explorer', self::EXPLORER_PER_MINUTE);
        $source = self::string($p, 'source', 80);
        $time = new \Amp\TimeoutCancellation(self::FOLDER_SECONDS);
        if ($method === 'git.repos') {
            return $git->repos($m, $source, $time);
        }
        if ($method === 'git.create' || $method === 'git.drop') {
            $this->bound($deviceId, 'writes', self::WRITES_PER_MINUTE);
            return $method === 'git.create' ? $git->create($m, $source, $time) : $git->drop($m, $source, self::bool($p, 'agreed', false), $time);
        }
        $repo = self::string($p, 'repo', AppProjects::PATH_MAX, true);
        if ($method === 'git.status') {
            return $git->status($m, $source, $repo, $time);
        }
        if ($method === 'git.branches') {
            return $git->branches($m, $source, $repo, $time);
        }
        if ($method === 'git.compare') {
            return $git->compare($m, $source, $repo, self::string($p, 'from', 64), self::string($p, 'to', 64), $time);
        }
        if ($method === 'git.commit') {
            return $git->commit($m, $source, $repo, self::string($p, 'revision', 64), $time);
        }
        if ($method === 'git.log') {
            if (isset($p['skip']) && !is_int($p['skip'])) {
                throw new RpcError('skip: a number', self::INVALID_PARAMS);
            }
            return $git->log($m, $source, $repo, [
                'path' => isset($p['path']) ? self::string($p, 'path', AppProjects::PATH_MAX, true) : '', 'from' => isset($p['from']) ? self::string($p, 'from', 64) : '',
                'skip' => isset($p['skip']) ? $p['skip'] : 0,
                'query' => isset($p['query']) ? self::string($p, 'query', 800, true) : '', 'by' => isset($p['by']) ? self::string($p, 'by', 10) : '',
                'all' => self::bool($p, 'all', false), 'without' => isset($p['without']) ? self::string($p, 'without', 64) : '',
            ], $time);
        }
        $path = self::string($p, 'path', AppProjects::PATH_MAX);
        $consent = self::bool($p, 'consent', false);
        if ($method === 'git.blame') {
            return $git->blame($m, $source, $repo, $path, $consent, $time);
        }
        return $method === 'git.diff'
            ? $git->diff($m, $source, $repo, $path, self::string($p, 'base', 64), $consent, $time, isset($p['revision']) ? self::string($p, 'revision', 64) : '', isset($p['from']) ? self::string($p, 'from', AppProjects::PATH_MAX) : '')
            : $git->file($m, $source, $repo, $path, self::string($p, 'revision', 64), $consent, $time);
    }

    /**
     * @param array<array-key, mixed> $p
     * @return array<string, mixed>
     */
    private function chatModels(Member $m, int $deviceId, array $p): array {
        $models = $this->chatModel ?? throw new MethodNotFound();
        $this->bound($deviceId, 'reads', self::READS_PER_MINUTE);
        return $models->list($this->ownersChat($m, $p, 'models'));
    }

    /**
     * The model of a chat is set, or with `model: null` left to the roles.
     *
     * spec: brief/models.md#модель-чата
     *
     * @param array<array-key, mixed> $p
     * @return array{model: ?string}
     */
    private function chatModelSet(Member $m, int $deviceId, array $p): array {
        $models = $this->chatModel ?? throw new MethodNotFound();
        $this->bound($deviceId, 'writes', self::WRITES_PER_MINUTE);
        $chat = $this->ownersChat($m, $p, 'model');
        // null — back to the roles; a call without the field is no choice at all
        $model = ($p['model'] ?? null) === null ? null : self::string($p, 'model', 200);
        if (!array_key_exists('model', $p)) {
            throw new RpcError('model: a name or null', self::INVALID_PARAMS);
        }
        $category = array_key_exists('category', $p) && $p['category'] !== null ? self::string($p, 'category', 20) : AppChatModel::TEXT;
        try {
            return $models->set($m, $chat, $model, $category);
        } catch (\DomainException $e) {
            throw new RpcError($e->getMessage(), self::INVALID_PARAMS);
        }
    }

    /**
     * The thinking effort of a chat is set, or with `effort: null` left to the roles.
     *
     * spec: brief/models.md#усилие-чата
     *
     * @param array<array-key, mixed> $p
     * @return array{effort: ?string}
     */
    private function chatEffortSet(Member $m, int $deviceId, array $p): array {
        $models = $this->chatModel ?? throw new MethodNotFound();
        $this->bound($deviceId, 'writes', self::WRITES_PER_MINUTE);
        $chat = $this->ownersChat($m, $p, 'effort');
        $effort = ($p['effort'] ?? null) === null ? null : self::string($p, 'effort', 20);
        if (!array_key_exists('effort', $p)) {
            throw new RpcError('effort: a level or null', self::INVALID_PARAMS);
        }
        try {
            return $models->setEffort($m, $chat, $effort);
        } catch (\DomainException $e) {
            throw new RpcError($e->getMessage(), self::INVALID_PARAMS);
        }
    }

    /**
     * The compaction point of a chat is set, or with `value: null` left to the levels above; with `mine` in a private chat
     * it becomes the value of all private chats of the member. The header is read again.
     *
     * spec: brief/agent-loop.md#точка-сжатия-чата
     *
     * @param array<array-key, mixed> $p
     * @return array{context: mixed}
     */
    private function chatCompactionSet(Member $m, int $deviceId, array $p): array {
        $models = $this->chatModel ?? throw new MethodNotFound();
        if (!$models->setsCompaction()) {
            throw new MethodNotFound();
        }
        $this->bound($deviceId, 'writes', self::WRITES_PER_MINUTE);
        $chat = $this->ownersChat($m, $p, 'compaction');
        if (!array_key_exists('value', $p)) {
            throw new RpcError('value: a share, tokens, "auto" or null', self::INVALID_PARAMS);
        }
        $value = $p['value'] === null ? null : self::string($p, 'value', 16);
        try {
            if (($p['mine'] ?? false) === true) {
                if ($this->place($chat) !== null || $this->chats->kind($chat) !== \Mercurius\Messenger\ChatType::Private) {
                    throw new RpcError('mine: a private chat', self::INVALID_PARAMS);
                }
                $models->setOwnCompaction($m, $chat, $value);
            } else {
                $models->setCompaction($m, $chat, $value);
            }
        } catch (\DomainException $e) {
            throw new RpcError($e->getMessage(), self::INVALID_PARAMS);
        }
        return ['context' => $this->info?->of($m, $chat)['context'] ?? null];
    }

    /**
     * The contexts the member may take in a private chat, and the one it works in now.
     *
     * spec: brief/client-app.md#контекст-беседы-в-клиентском-приложении
     *
     * @param array<array-key, mixed> $p
     * @return array<string, mixed>
     */
    private function chatContexts(Member $m, int $deviceId, array $p): array {
        $contexts = $this->chatContext ?? throw new MethodNotFound();
        $this->bound($deviceId, 'reads', self::READS_PER_MINUTE);
        try {
            return $contexts->list($m, $this->readable($m, $p, 'contexts'));
        } catch (\DomainException $e) {
            throw new RpcError($e->getMessage(), self::INVALID_PARAMS);
        }
    }

    /**
     * The conversation of a private chat goes to another context, as /context does.
     *
     * spec: brief/client-app.md#контекст-беседы-в-клиентском-приложении
     *
     * @param array<array-key, mixed> $p
     * @return array{context: string}
     */
    private function chatContextSet(Member $m, int $deviceId, array $p): array {
        $contexts = $this->chatContext ?? throw new MethodNotFound();
        $this->bound($deviceId, 'writes', self::WRITES_PER_MINUTE);
        $chat = $this->readable($m, $p, 'context');
        try {
            return $contexts->set($m, $chat, self::string($p, 'context', 40));
        } catch (\DomainException $e) {
            throw new RpcError($e->getMessage(), self::INVALID_PARAMS);
        }
    }

    /**
     * A chat the member reads, for what only who chooses the model of a chat does there: the permission models and
     * writing in the chat.
     *
     * spec: brief/models.md#команды-model-и-effort
     *
     * @param array<array-key, mixed> $p
     */
    private function ownersChat(Member $m, array $p, string $action): string {
        $chat = $this->readable($m, $p, $action);
        if (!$this->chooses($m, $chat)) {
            $this->logger->notice('App chat refused', ['member' => $m->id, 'chat' => self::loggable($chat), 'action' => $action, 'reason' => 'forbidden']);
            throw new RpcError(AppChatError::FORBIDDEN, self::FORBIDDEN);
        }
        return $chat;
    }

    /**
     * @param array<array-key, mixed> $p
     * @return array<string, mixed>
     */
    private function stepDetail(Member $m, int $deviceId, array $p): array {
        $steps = $this->steps ?? throw new MethodNotFound();
        $this->bound($deviceId, 'steps', self::STEPS_PER_MINUTE);
        $chat = $this->readable($m, $p, 'step');
        return $steps->detail($m, $chat, self::int($p, 'step', 1), self::bool($p, 'full', false)) ?? throw new RpcError(AppChatError::NOT_FOUND, self::NOT_FOUND);
    }

    /**
     * The steps of a run by its number; counted with the details of steps, refused alike when there is no such run and
     * when it is not this member's to see.
     *
     * spec: brief/client-app.md#подробности-шага
     *
     * @param array<array-key, mixed> $p
     * @return array<string, mixed>
     */
    private function runSteps(Member $m, int $deviceId, array $p): array {
        $steps = $this->steps?->readsRuns() === true ? $this->steps : throw new MethodNotFound();
        $this->bound($deviceId, 'steps', self::STEPS_PER_MINUTE);
        return $steps->ofRun($m, self::int($p, 'run', 1)) ?? throw new RpcError(AppChatError::NOT_FOUND, self::NOT_FOUND);
    }

    /**
     * @param array<array-key, mixed> $p
     * @return array<string, mixed>
     */
    private function runStep(Member $m, int $deviceId, array $p): array {
        $steps = $this->steps?->readsRuns() === true ? $this->steps : throw new MethodNotFound();
        $this->bound($deviceId, 'steps', self::STEPS_PER_MINUTE);
        return $steps->detailOfRun($m, self::int($p, 'run', 1), self::int($p, 'step', 1), self::bool($p, 'full', false))
            ?? throw new RpcError(AppChatError::NOT_FOUND, self::NOT_FOUND);
    }

    /**
     * spec: brief/client-app.md#сведения-для-шапки-чата
     *
     * @param array<array-key, mixed> $p
     * @return array<string, mixed>
     */
    private function chatInfo(Member $m, int $deviceId, array $p): array {
        $info = $this->info ?? throw new MethodNotFound();
        $this->bound($deviceId, 'reads', self::READS_PER_MINUTE);
        $chat = $this->readable($m, $p, 'info');
        $told = $info->of($m, $chat);
        // spec: brief/models.md#модель-чата — the choice is shown as a menu only where the member may make it
        if (!$this->chooses($m, $chat)) {
            $told['choice'] = null;
            // spec: brief/agent-loop.md#точка-сжатия-чата — the same for its compaction point; an owner of the agent still sees it
            $told['context'] = $told['context'] === null || !$m->isAgentOwner() ? null : array_replace($told['context'], ['can' => false]);
        }
        return $told;
    }

    /**
     * The settings files of the context of a chat, merged for this member: words and switches of the view.
     *
     * spec: brief/client-app.md#файл-настроек
     *
     * @param array<array-key, mixed> $p
     * @return array{settings: object}
     */
    private function chatSettings(Member $m, int $deviceId, array $p): array {
        $settings = $this->levelSettings;
        $project = $this->settingsProject;
        $info = $this->info;
        if ($settings === null || $project === null || $info === null) {
            throw new MethodNotFound();
        }
        $this->bound($deviceId, 'reads', self::READS_PER_MINUTE);
        $id = $info->projectOf($m, $this->readable($m, $p, 'settings'));
        return ['settings' => (object) $settings($m, $id === null ? null : $project($id))];
    }

    /**
     * A press of a button in a chat its member reads alone; who may decide a card is checked where it is decided.
     *
     * spec: brief/agent-loop.md#место-карточки
     *
     * @param array<array-key, mixed> $p
     * @return array{pressed: true}
     */
    private function chatPress(Member $m, int $deviceId, array $p): array {
        $presses = $this->presses ?? throw new MethodNotFound();
        $this->bound($deviceId, 'writes', self::WRITES_PER_MINUTE);
        $chat = self::string($p, 'chat', 80);
        $this->writable($m, $chat, 'press');
        if ($this->place($chat) !== null || $this->chats->kind($chat) !== \Mercurius\Messenger\ChatType::Private) {
            throw new RpcError(AppChatError::FORBIDDEN, self::FORBIDDEN);
        }
        $frame = ['type' => 'callback', 'chat' => $chat, 'message_id' => self::string($p, 'message', 64), 'data' => self::string($p, 'data', 256)];
        try {
            $press = $this->messenger->receive(WebsocketMessenger::PREFIX . 'p' . $m->id, 'p' . $m->id, $m->displayName, json_encode($frame, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        } catch (InvalidArgumentException | \JsonException $e) {
            throw new RpcError($e->getMessage(), self::INVALID_PARAMS);
        }
        if (!$press instanceof \Mercurius\Messenger\IncomingCallback) {
            throw new RpcError('a press is expected', self::INVALID_PARAMS);
        }
        $presses($press);
        return ['pressed' => true];
    }

    /**
     * The next message of the member, as the model of the conversation sees it: where they may write, and only to the
     * one whose message the last turn answered (NextMessage).
     *
     * spec: brief/client-app.md#подсказка-следующего-сообщения
     *
     * @param array<array-key, mixed> $p
     * @return array{text: ?string}
     */
    private function chatSuggest(Member $m, int $deviceId, array $p): array {
        $next = $this->nextMessage ?? throw new MethodNotFound();
        $this->bound($deviceId, 'reads', self::READS_PER_MINUTE);
        $chat = $this->readable($m, $p, 'suggest');
        if (!$this->chats->canWrite($m, $chat)) {
            return ['text' => null];
        }
        return ['text' => $next($m, $chat, $this->info?->projectOf($m, $chat), isset($p['model']) ? self::string($p, 'model', 200) : null)];
    }

    /**
     * What the member can choose for the suggestion of the next message.
     *
     * spec: brief/models.md#модели-подсказки
     *
     * @return array{models: list<string>}
     */
    private function suggestModels(Member $m, int $deviceId): array {
        $models = $this->nextModels ?? throw new MethodNotFound();
        $this->bound($deviceId, 'reads', self::READS_PER_MINUTE);
        return ['models' => $models($m)];
    }

    /** Whether the member chooses the model of the chat: the permission models and writing in the chat. */
    private function chooses(Member $m, string $chat): bool {
        return \OpenCCK\App\Service\ChatChoices::may($m) && $this->chats->canWrite($m, $chat);
    }

    /**
     * The chats the member sees; counted with the pages of the history, since it reads the counts of the whole list.
     *
     * @param array<array-key, mixed> $p
     * @return array{items: list<array<string, mixed>>}
     */
    private function list(Member $m, int $deviceId, array $p): array {
        $this->bound($deviceId, 'reads', self::READS_PER_MINUTE);
        $archived = array_key_exists('archived', $p) ? self::bool($p, 'archived', false) : null;
        $items = [];
        // spec: brief/client-app.md#ход-ждёт-решения — the list marks the chats whose turn waits for a card
        $waiting = $this->waitingChats === null ? null : ($this->waitingChats)();
        foreach ($this->chats->visible($m) as $chat) {
            if ($archived === null || $chat['archived'] === $archived) {
                $items[] = $waiting === null ? $chat : $chat + ['card' => in_array($chat['id'], $waiting, true)];
            }
        }
        // spec: brief/client-app.md#отметки-чатов — pinned and unread on each, counted for the whole list at once
        $items = $this->marks === null ? $items : $this->marks->decorate($m, $items);
        // spec: brief/client-app.md#отметки-проектов — a turn that began before the client came. Read last, after the
        // database: the answer goes at once, so it cannot pass off as ended a turn whose event was sent before it
        $places = $this->places;
        return ['items' => $places === null ? $items : array_map(
            static fn(array $chat): array => [...$chat, 'working' => $places->workingSince(\OpenCCK\App\Agent\Tool\Args::string($chat, 'id') ?? '')],
            $items,
        )];
    }

    /**
     * @param array<array-key, mixed> $p
     * @return array<string, mixed>
     */
    private function create(Member $m, int $deviceId, array $p): array {
        $kind = self::string($p, 'kind', 16);
        $project = array_key_exists('project', $p) && $p['project'] !== null ? self::int($p, 'project', 1) : null;
        $title = self::string($p, 'title', AppChat::MAX_TITLE * 4, true);
        $this->bound($deviceId, 'chats', self::CHATS_PER_MINUTE);
        $chat = $this->chats->create($m, $kind, $project, $title);
        $this->changed($this->chats->listedTo($chat->place()));
        return [
            'id' => $chat->place(),
            'kind' => $chat->kind,
            'project' => $chat->projectId,
            'title' => $chat->title,
            'mentionOnly' => $chat->mentionOnly,
            'mirror' => $this->chats->mirrors($chat),
            'archived' => $chat->archivedAt !== null,
            'lastMessageAt' => $chat->lastMessageAt?->format(DateTimeInterface::ATOM),
            'canWrite' => $this->chats->canWrite($m, $chat->place()),
            ...$this->chats->abilitiesOf($m, $chat),
        ];
    }

    /**
     * @param array<array-key, mixed> $p
     * @return array{ok: true}|array{deleted: list<string>, refused: list<array{chat: string, reason: string}>}
     */
    private function delete(Member $m, int $deviceId, array $p): array {
        if (array_key_exists('chats', $p)) {
            return $this->deleteMany($m, $deviceId, $p['chats']);
        }
        $result = $this->manage($m, $deviceId, $p, fn(int $id) => $this->chats->delete($m, $id));
        $this->history->forget(self::string($p, 'chat', 80));
        $this->marks?->deleted(self::string($p, 'chat', 80));
        $this->files?->forgetChat(self::string($p, 'chat', 80));
        return $result;
    }

    /**
     * Several chats in one call, as a person deletes a selection in the list: one unit of the bound for the call, each
     * chat by its own rights, a refusal of one leaving the others. A chat the member does not see is refused as
     * missing — the same answer as for one chat, so a list probes nothing more.
     *
     * spec: brief/client-app.md#чаты-клиентского-приложения
     *
     * @return array{deleted: list<string>, refused: list<array{chat: string, reason: string}>}
     */
    private function deleteMany(Member $m, int $deviceId, mixed $given): array {
        $this->bound($deviceId, 'chats', self::CHATS_PER_MINUTE);
        if (!is_array($given) || !array_is_list($given) || $given === [] || count($given) > self::DELETE_MAX) {
            throw new RpcError(sprintf('chats: a list of 1 to %d', self::DELETE_MAX), self::INVALID_PARAMS);
        }
        $chats = [];
        foreach ($given as $chat) {
            if (!is_string($chat) || $chat === '' || strlen($chat) > 80) {
                throw new RpcError('chats: strings', self::INVALID_PARAMS);
            }
            $chats[] = $chat;
        }
        $deleted = [];
        $refused = [];
        $audience = [];
        foreach (array_values(array_unique($chats)) as $chat) {
            $id = AppChat::idOf($chat);
            if ($id === null) {
                $refused[] = ['chat' => $chat, 'reason' => AppChatError::NOT_FOUND];
                continue;
            }
            $before = $this->chats->listedTo($chat);
            try {
                $this->chats->delete($m, $id);
            } catch (AppChatError $e) {
                $refused[] = ['chat' => $chat, 'reason' => $e->reason];
                continue;
            }
            $audience = [...$audience, ...$before];
            $this->history->forget($chat);
            $this->marks?->deleted($chat);
            $this->files?->forgetChat($chat);
            $deleted[] = $chat;
        }
        $this->changed($audience);
        return ['deleted' => $deleted, 'refused' => $refused];
    }

    /**
     * Whether the agent answers in a chat only when mentioned: a shared chat of the app — by who manages it; a place of
     * a messenger — by the agent owner, for the whole group.
     *
     * spec: brief/channels.md#режим-агента-в-месте
     *
     * @param array<array-key, mixed> $p
     * @return array{ok: true}
     */
    private function mentionOnly(Member $m, int $deviceId, array $p): array {
        $place = $this->place(self::string($p, 'chat', 80));
        if ($place === null) {
            return $this->manage($m, $deviceId, $p, fn(int $id) => $this->chats->setMentionOnly($m, $id, self::bool($p, 'on', true)));
        }
        $this->bound($deviceId, 'chats', self::CHATS_PER_MINUTE);
        $chat = $this->readable($m, $p, 'mention');
        if (!$m->isAgentOwner()) {
            $this->logger->notice('App chat refused', ['member' => $m->id, 'chat' => $chat, 'action' => 'mention', 'reason' => AppChatError::FORBIDDEN]);
            throw new RpcError(AppChatError::FORBIDDEN, self::FORBIDDEN);
        }
        if ($this->groupMode === null || !($this->groupMode)($place, !self::bool($p, 'on', true))) {
            throw new RpcError(AppChatError::NOT_FOUND, self::NOT_FOUND);
        }
        $this->changed($this->chats->listedTo($chat));
        return ['ok' => true];
    }

    /**
     * An action on an app chat; those who saw and those who see it in their list are told it changed. The audience is read
     * anew on every event, so whoever left gets nothing more.
     *
     * @param array<array-key, mixed> $p
     * @param Closure(int): void $action
     * @return array{ok: true}
     */
    private function manage(Member $m, int $deviceId, array $p, Closure $action): array {
        // the bound first: probing chats one may not manage costs the same as managing them
        $this->bound($deviceId, 'chats', self::CHATS_PER_MINUTE);
        $chat = self::string($p, 'chat', 80);
        $id = AppChat::idOf($chat) ?? throw new RpcError(AppChatError::NOT_FOUND, self::NOT_FOUND);
        $before = $this->chats->listedTo($chat);
        $action($id);
        $this->changed([...$before, ...$this->chats->listedTo($chat)]);
        return ['ok' => true];
    }

    /**
     * @param array<array-key, mixed> $p
     * @return array<string, mixed>
     */
    private function page(Member $m, int $deviceId, array $p): array {
        $this->bound($deviceId, 'reads', self::READS_PER_MINUTE);
        $chat = $this->readable($m, $p, 'history');
        $place = $this->place($chat);
        $before = array_key_exists('before', $p) && $p['before'] !== null ? self::int($p, 'before', 1) : null;
        // spec: brief/client-app.md#окно-ленты — a page goes one way: older than a row or newer than a row
        $after = array_key_exists('after', $p) && $p['after'] !== null ? self::int($p, 'after', 1) : null;
        // the page that ends with a message the client does not show: a reply to it was opened
        $at = array_key_exists('at', $p) && $p['at'] !== null ? self::string($p, 'at', 255) : null;
        if (($before !== null ? 1 : 0) + ($after !== null ? 1 : 0) + ($at !== null ? 1 : 0) > 1) {
            throw new RpcError('one of before, after, at', self::INVALID_PARAMS);
        }
        $limit = array_key_exists('limit', $p) ? self::int($p, 'limit', 1) : AppHistory::PAGE_MAX;
        if ($limit > AppHistory::PAGE_MAX) {
            throw new RpcError(sprintf('limit: 1 to %d', AppHistory::PAGE_MAX), self::INVALID_PARAMS);
        }
        if ($at !== null) {
            return $place !== null && $this->places !== null ? $this->places->pageAt($place, $at, $limit) : $this->history->pageAt($chat, $at, $limit);
        }
        $page = $place !== null && $this->places !== null ? $this->places->page($place, $before, $limit, $after) : $this->history->page($chat, $before, $limit, $after);
        // spec: brief/client-app.md#состояние-хода-в-месте — who missed the event of the state learns it with the newest page
        if ($before !== null || $after !== null) {
            return $page;
        }
        // spec: brief/client-app.md#отзыв-сообщения — so does who missed the event of a waiting message
        $page += $place === null && $this->waitingNotes !== null ? ['waiting' => ($this->waitingNotes)($chat)] : [];
        // spec: brief/client-app.md#ход-ждёт-решения
        $page += $this->waitingChats !== null ? ['card' => in_array($chat, ($this->waitingChats)(), true)] : [];
        return $this->places === null ? $page : $page + ['working' => $this->places->workingSince($chat)];
    }

    /**
     * A message of the member: the right to write first, then the adapter, which gives the receipt — so a receipt is
     * never issued for a message that is then refused. A repeat with the same clientId gets the same receipt and runs
     * nothing.
     *
     * @param array<array-key, mixed> $p
     * @return array{ack: string, duplicate: bool}
     */
    private function submit(Member $m, int $deviceId, array $p, ?string $forAgent = null, bool $answer = true): array {
        $this->bound($deviceId, 'writes', self::WRITES_PER_MINUTE);
        $chat = self::string($p, 'chat', 80);
        $clientId = self::string($p, 'clientId', 64);
        $text = array_key_exists('text', $p) ? self::string($p, 'text', AppMessage::TEXT_MAX * 4, true) : '';
        $this->writable($m, $chat, 'submit');
        $place = $this->place($chat);
        if ($place !== null && $this->places !== null) {
            return $this->submitToPlace($m, $place, $clientId, $text, $p, $forAgent, $answer);
        }
        $frame = ['type' => 'message', 'chat' => $chat, 'client_id' => $clientId, 'text' => $text];
        $uploads = [];
        if (array_key_exists('files', $p)) {
            if (!is_array($p['files']) || !array_is_list($p['files']) || count($p['files']) > AppMessage::FILES_MAX) {
                throw new RpcError(sprintf('files: a list of at most %d', AppMessage::FILES_MAX), self::INVALID_PARAMS);
            }
            [$frame['files'], $uploads] = $this->attached($m, $chat, $p['files']);
        }
        if (array_key_exists('replyTo', $p) && $p['replyTo'] !== null) {
            $frame['reply_to'] = self::string($p, 'replyTo', 64);
            // spec: brief/client-app.md#вид-чат — the piece the member selected; kept only when it is in that message
            if (array_key_exists('quote', $p) && $p['quote'] !== null) {
                $quote = self::string($p, 'quote', AppMessage::QUOTE_MAX * 4);
                if (mb_strlen($quote) > AppMessage::QUOTE_MAX) {
                    throw new RpcError(sprintf('quote: at most %d characters', AppMessage::QUOTE_MAX), self::INVALID_PARAMS);
                }
                if ($this->history->quotes($chat, $frame['reply_to'], $quote)) {
                    $frame['quote'] = $quote;
                } else {
                    $this->logger->notice('App quote dropped', ['member' => $m->id, 'chat' => $chat, 'reason' => 'not in the message']);
                }
            }
        } elseif (array_key_exists('quote', $p) && $p['quote'] !== null) {
            throw new RpcError('quote: of a reply only', self::INVALID_PARAMS);
        }
        $personal = WebsocketMessenger::PREFIX . 'p' . $m->id;
        try {
            $incoming = $this->messenger->receive($personal, 'p' . $m->id, $m->displayName, json_encode($frame, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        } catch (InvalidArgumentException | \JsonException $e) {
            throw new RpcError($e->getMessage(), self::INVALID_PARAMS);
        }
        if ($incoming instanceof DuplicateMessage) {
            return ['ack' => $incoming->ackId, 'duplicate' => true];
        }
        if (!$incoming instanceof IncomingMessage) {
            throw new RpcError('a message is expected', self::INVALID_PARAMS);
        }
        foreach ($uploads as $upload) {
            $this->files?->used($upload);
        }
        // spec: brief/client-app.md#файлы-клиентского-приложения — the members of the chat may download what it carried
        $files = $this->files;
        foreach ($files === null ? [] : $incoming->attachments as $attachment) {
            $bytes = $this->messenger->download($attachment->fileId, AppFiles::FILE_MAX);
            if ($bytes !== null && $files !== null) {
                $files->keep($chat, $attachment->fileId, $attachment->fileName, $attachment->mimeType, $bytes);
            } elseif ($files !== null && ($attachment->size ?? 0) > WebsocketMessenger::UPLOAD_MAX) {
                $files->settle($attachment->fileId, $chat);
            }
        }
        // spec: brief/client-app.md#секрет-набранный-в-приложении — the value a command carries (/secret, /set of
        //      a secret, a code, a password) and a pasted secret reach the chat service only: the other devices, the
        //      replay and the history get the text masked, as the chat service deletes the message itself
        $shown = \OpenCCK\App\Service\CommandSecrets::carries($incoming->text)
            ? \OpenCCK\App\Service\MessageCopy::withText($incoming, \OpenCCK\App\Service\CommandSecrets::mask($incoming->text))
            : $incoming;
        // the chat sees the question before the run it starts can answer; then the queue; the history last — a store
        // that fails must not lose a message whose receipt is already given
        try {
            $this->messenger->published($shown, $m->id);
        } catch (\Throwable $e) {
            $this->logger->error('App chat message not published', ['member' => $m->id, 'chat' => $chat, 'error' => $e->getMessage()]);
        }
        if ($answer) {
            ($this->messages)(self::forAgent($incoming, $forAgent));
        }
        $this->history->heard($shown);
        $this->readByWriting($m, $chat);
        return ['ack' => $incoming->messageId, 'duplicate' => false];
    }

    /**
     * A message of a member into a place of another messenger: the bot sends it there under the author line, and the
     * agent gets it as the member's message of that place. Its files are uploads of the member into the place.
     *
     * spec: brief/client-app.md#места-мессенджеров-в-клиентском-приложении
     *
     * @param array<array-key, mixed> $p
     * @return array{ack: string, duplicate: bool}
     */
    private function submitToPlace(Member $m, \OpenCCK\Domain\Messenger\Place $place, string $clientId, string $text, array $p, ?string $forAgent = null, bool $answer = true): array {
        $places = $this->places ?? throw new RpcError(AppChatError::NOT_FOUND, self::NOT_FOUND);
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $clientId) !== 1) {
            throw new RpcError('clientId: up to 64 of A-Z a-z 0-9 _ -', self::INVALID_PARAMS);
        }
        if (mb_strlen($text) > AppMessage::TEXT_MAX) {
            throw new RpcError('text: too long', self::INVALID_PARAMS);
        }
        $known = $places->receipt($place, $m->id, $clientId);
        if ($known === '') {
            throw new RpcError('the message is being sent', self::LIMIT);
        }
        if ($known !== null) {
            return ['ack' => $known, 'duplicate' => true];
        }
        $given = $p['files'] ?? [];
        if (!is_array($given) || !array_is_list($given) || count($given) > AppMessage::FILES_MAX) {
            throw new RpcError(sprintf('files: a list of at most %d', AppMessage::FILES_MAX), self::INVALID_PARAMS);
        }
        if (trim($text) === '' && $given === []) {
            throw new RpcError('text or files', self::INVALID_PARAMS);
        }
        // spec: brief/client-app.md#секрет-набранный-в-приложении — the bot would post it to the people of the
        //      place before the chat service refuses it there: a secret goes to the personal chat only
        if (\OpenCCK\App\Service\CommandSecrets::carries($text)) {
            throw new RpcError(\Mercurius\I18n\t('manage.secret_personal_only'), self::INVALID_PARAMS);
        }
        // every upload is checked before any is taken: a refused message leaves them usable
        $uploads = $this->files;
        $claimed = [];
        /** @var mixed $file */
        foreach ($given as $file) {
            /** @var mixed $upload */
            $upload = is_array($file) ? ($file['file'] ?? null) : null;
            $id = is_string($upload) && $uploads !== null ? $uploads->claim($upload, $m->id, (string) $place) : null;
            if (!is_string($upload) || $id === null || in_array($upload, array_column($claimed, 0), true)) {
                throw new RpcError('files: uploads of this member and chat only', self::INVALID_PARAMS);
            }
            $claimed[] = [$upload, $id];
        }
        // the uploads are taken once the text went into the place: a refused message leaves them usable
        $files = function () use ($claimed, $m): array {
            $taken = [];
            foreach ($claimed as [$upload, $id]) {
                $sound = $this->files?->sound($upload);
                $file = $this->messenger->giveUpload('p' . $m->id, $id, $sound['voice'] ?? false, $sound['duration'] ?? null);
                if ($file !== null) {
                    $this->spent($upload);
                    $taken[] = $file + ['id' => $id];
                }
            }
            return $taken;
        };
        $incoming = $places->submit($m, $place, $clientId, $text, $files);
        if ($answer) {
            ($this->messages)(self::forAgent($incoming, $forAgent));
        }
        // the feed keeps the member's message as one of the bot: it would count as unread to its own author
        $this->readByWriting($m, (string) $place);
        return ['ack' => $incoming->messageId, 'duplicate' => false];
    }

    /**
     * The message as the agent gets it: the member's words of a live conversation with what other voices said before
     * them, framed as data, while the chat, the devices and the history keep each line plain.
     *
     * spec: brief/client-app.md#живой-разговор
     */
    private static function forAgent(IncomingMessage $incoming, ?string $text): IncomingMessage {
        return $text === null ? $incoming : \OpenCCK\App\Service\MessageCopy::withText($incoming, $text);
    }

    /**
     * The files of a message as the adapter takes them: an upload of this member into this chat by its id, or a small
     * file inline; anything else a client puts there is not passed on.
     *
     * @param list<mixed> $given
     * @return array{list<array<string, bool|int|string>>, list<string>} the files of the frame and the uploads they name
     */
    private function attached(Member $m, string $chat, array $given): array {
        $files = [];
        $uploads = [];
        foreach ($given as $file) {
            if (!is_array($file)) {
                throw new RpcError('files: objects', self::INVALID_PARAMS);
            }
            if (array_key_exists('file', $file) || array_key_exists('file_id', $file)) {
                /** @var mixed $upload */
                $upload = $file['file'] ?? null;
                if (!is_string($upload) || $this->files === null || ($id = $this->files->claim($upload, $m->id, $chat)) === null) {
                    throw new RpcError('files: not an upload of this member and chat', self::INVALID_PARAMS);
                }
                // spec: brief/client-app.md#голос-в-клиентском-приложении — a recorded voice reaches the agent as a voice message
                $files[] = ['file_id' => $id] + array_filter($this->files->sound($upload), static fn(bool|int|null $v): bool => $v !== null && $v !== false);
                $uploads[] = $upload;
                continue;
            }
            $inline = [];
            foreach (['name', 'mime', 'content_base64'] as $key) {
                if (isset($file[$key]) && is_string($file[$key])) {
                    $inline[$key] = $file[$key];
                }
            }
            $files[] = $inline;
        }
        return [$files, $uploads];
    }

    /**
     * A file the member will send with a message: its id for `chat.submit` and the address to PUT its bytes to.
     *
     * spec: brief/client-app.md#файлы-клиентского-приложения
     *
     * @param array<array-key, mixed> $p
     * @return array{file: string, url: string}
     */
    private function upload(Member $m, int $deviceId, array $p): array {
        [$files, $tickets] = $this->fileStores();
        // the bound first: probing chats one may not write in costs the same as writing in them
        $this->bound($deviceId, 'files', self::FILES_PER_MINUTE);
        $chat = self::string($p, 'chat', 80);
        $this->writable($m, $chat, 'upload');
        $name = AppFiles::cleanName(self::string($p, 'name', 4096)) ?? throw new RpcError('name: a file name', self::INVALID_PARAMS);
        $size = self::int($p, 'size', 1);
        // spec: brief/client-app.md#большие-файлы-чатов — up to what the disk of the agent and the messenger of a place take
        $place = $this->place($chat);
        $max = min($files->uploadMax(), $place === null ? PHP_INT_MAX : $this->places?->uploadLimit($place) ?? PHP_INT_MAX);
        if ($size > $max) {
            throw new RpcError(sprintf('size: 1 to %d', $max), self::INVALID_PARAMS);
        }
        $mime = null;
        if (array_key_exists('mime', $p) && $p['mime'] !== null) {
            $mime = strtolower(self::string($p, 'mime', 127));
            if (preg_match('~^[a-z0-9][a-z0-9!#$&^_.+-]*/[a-z0-9][a-z0-9!#$&^_.+-]*$~D', $mime) !== 1) {
                throw new RpcError('mime: type/subtype', self::INVALID_PARAMS);
            }
        }
        [$voice, $duration] = self::sound($p, $mime);
        // a sound is kept whole to be heard; a video of the camera goes the way of any big file
        if (($voice || ($duration !== null && $mime !== null && str_starts_with($mime, 'audio/'))) && $size > WebsocketMessenger::UPLOAD_MAX) {
            throw new RpcError(sprintf('voice: at most %d bytes', WebsocketMessenger::UPLOAD_MAX), self::INVALID_PARAMS);
        }
        // spec: brief/client-app.md#диктовка-удержанием-пробела — a dictation: a sound for the input, small, never a file of a message
        $dictation = self::bool($p, 'dictation', false);
        if ($dictation && ($mime === null || !str_starts_with($mime, 'audio/') || $size > AppDictation::BYTES_MAX || $voice)) {
            throw new RpcError(sprintf('dictation: a sound audio/* of at most %d bytes', AppDictation::BYTES_MAX), self::INVALID_PARAMS);
        }
        // one member cannot spend the memory of all: past their budget of uploads it is a bound, like too many calls
        $id = $files->expect($m->id, $chat, $name, $mime, $size, $voice, $duration, $dictation) ?? throw new RpcError('too many uploads', self::LIMIT);
        return ['file' => $id, 'url' => self::FILES_PATH . $tickets->issue($deviceId, $m->id, $chat, AppFileTickets::UPLOAD, $id, $size > WebsocketMessenger::UPLOAD_MAX ? WebsocketMessenger::BIG_TTL : null)];
    }

    /**
     * The text of a dictation the member uploaded, for their input.
     *
     * spec: brief/client-app.md#голос-в-клиентском-приложении
     *
     * @param array<array-key, mixed> $p
     * @return array{text: string}
     */
    private function dictate(Member $m, int $deviceId, array $p): array {
        $dictation = $this->dictation ?? throw new MethodNotFound();
        if ($this->speech === null || !($this->speech)()) {
            throw new MethodNotFound();
        }
        $model = $this->dictationModel($m, $p, \OpenCCK\Infrastructure\Config\SpeechTraits::FILE);
        // the bound first: each call spends the models of speech of the owner of the agent
        $this->bound($deviceId, 'dictation', AppDictation::PER_MINUTE);
        $text = $dictation->text($m, self::string($p, 'file', 64), $model);
        if ($text === null) {
            throw new RpcError('speech: not recognised', RpcError::SERVER);
        }
        return ['text' => $text];
    }

    /**
     * Opens a stream of the dictation of the device: counted as a dictation, each spends the models of the owner.
     *
     * spec: brief/client-app.md#потоковая-диктовка
     *
     * @param array<array-key, mixed> $p `model` — the model the device chose (speech.models), else the server's
     * @return array{stream: string}
     */
    private function streamOpen(Member $m, int $deviceId, array $p): array {
        $streams = $this->speechStreams ?? throw new MethodNotFound();
        $model = $this->dictationModel($m, $p, \OpenCCK\Infrastructure\Config\SpeechTraits::STREAM);
        if ($this->speech === null || !($this->speech)() || ($model === null && !$streams->available())) {
            throw new MethodNotFound();
        }
        $this->bound($deviceId, 'dictation', AppDictation::PER_MINUTE);
        return ['stream' => $streams->open($m, $deviceId, $model)];
    }

    /**
     * The models the member may dictate with and the one the server would take.
     *
     * spec: brief/client-app.md#выбор-модели-диктовки
     *
     * @return array{models: list<array{id: string, title: string, traits: list<string>}>, default: ?string}
     */
    private function dictationModels(Member $m): array {
        $models = $this->speechModels ?? throw new MethodNotFound();
        if ($this->dictation === null || $this->speech === null || !($this->speech)()) {
            throw new MethodNotFound();
        }
        return $models->of($m);
    }

    /**
     * The model asked for (`model`), checked against the member's list and the trait it needs; null — none asked.
     *
     * @param array<array-key, mixed> $p
     */
    private function dictationModel(Member $m, array $p, string $trait): ?string {
        if (!isset($p['model'])) {
            return null;
        }
        $ref = self::string($p, 'model', 200);
        $traits = $this->speechModels?->traitsOf($m, $ref);
        if ($traits === null || !in_array($trait, $traits, true)) {
            throw new RpcError('model: not one of speech.models for this', self::INVALID_PARAMS);
        }
        return $ref;
    }

    /**
     * A piece of the sound of the stream, base64 of 16 kHz mono PCM; the text heard so far.
     *
     * @param array<array-key, mixed> $p
     * @return array{text: string}
     */
    private function streamAudio(Member $m, int $deviceId, array $p): array {
        $streams = $this->speechStreams ?? throw new MethodNotFound();
        $this->bound($deviceId, 'speech', AppSpeechStreams::PIECES_PER_MINUTE);
        $pcm = base64_decode(self::string($p, 'pcm', intdiv(AppSpeechStreams::PIECE_MAX * 4, 3) + 4, true), true);
        if ($pcm === false) {
            throw new RpcError('pcm: base64 of 16 kHz mono PCM', self::INVALID_PARAMS);
        }
        return ['text' => $streams->audio($m, $deviceId, self::string($p, 'stream', 64), $pcm)];
    }

    /**
     * Ends the sound of the stream: the whole text.
     *
     * @param array<array-key, mixed> $p
     * @return array{text: string}
     */
    private function streamClose(Member $m, int $deviceId, array $p): array {
        $streams = $this->speechStreams ?? throw new MethodNotFound();
        $text = $streams->close($m, $deviceId, self::string($p, 'stream', 64));
        if ($text === null) {
            throw new RpcError('speech: not recognised', RpcError::SERVER);
        }
        return ['text' => $text];
    }

    /**
     * @param array<array-key, mixed> $p
     * @return array{}
     */
    private function streamCancel(Member $m, int $deviceId, array $p): array {
        $streams = $this->speechStreams ?? throw new MethodNotFound();
        $streams->cancel($m, $deviceId, self::string($p, 'stream', 64));
        return [];
    }

    private function talking(): bool {
        $talks = $this->conversations;
        return $talks !== null && $this->speech !== null && ($this->speech)() && $talks->available();
    }

    /**
     * Starts a live conversation of the device in a chat the member may write to: each utterance becomes their message
     * of that chat.
     *
     * spec: brief/client-app.md#живой-разговор
     *
     * @param array<array-key, mixed> $p
     * @return array{conversation: string}
     */
    private function conversationOpen(Member $m, int $deviceId, array $p): array {
        $talks = $this->conversations ?? throw new MethodNotFound();
        if (!$this->talking()) {
            throw new MethodNotFound();
        }
        $chat = self::string($p, 'chat', 80);
        $this->writable($m, $chat, 'submit');
        $this->bound($deviceId, 'dictation', AppDictation::PER_MINUTE);
        // spec: brief/client-app.md#голос-в-настройках-клиента — the device may ask for no voices
        $speakers = !array_key_exists('speakers', $p) || $p['speakers'] === null || self::bool($p, 'speakers', true);
        $id = $talks->open($m, $deviceId, $chat, function (string $text, ?string $forAgent, bool $answer) use ($m, $deviceId, $chat): void {
            // the same way as a typed message: the rights of the chat are checked again, its queue and limits apply;
            // another voice is shown in the chat and starts no turn
            $this->submit($m, $deviceId, ['chat' => $chat, 'clientId' => 'talk-' . bin2hex(random_bytes(8)), 'text' => $text], $forAgent, $answer);
        }, null, $speakers);
        return ['conversation' => $id];
    }

    /**
     * A piece of the sound of the conversation: the utterance heard so far; `open` false — the conversation ended.
     *
     * @param array<array-key, mixed> $p
     * @return array{text: string, open: bool}
     */
    private function conversationAudio(Member $m, int $deviceId, array $p): array {
        $talks = $this->conversations ?? throw new MethodNotFound();
        $this->bound($deviceId, 'conversation', AppConversations::PIECES_PER_MINUTE);
        $pcm = base64_decode(self::string($p, 'pcm', intdiv(AppConversations::PIECE_MAX * 4, 3) + 4, true), true);
        if ($pcm === false) {
            throw new RpcError('pcm: base64 of 16 kHz mono PCM', self::INVALID_PARAMS);
        }
        return $talks->audio($m, $deviceId, self::string($p, 'conversation', 64), $pcm);
    }

    /**
     * @param array<array-key, mixed> $p
     * @return array{}
     */
    private function conversationClose(Member $m, int $deviceId, array $p): array {
        $talks = $this->conversations ?? throw new MethodNotFound();
        $talks->close($m, $deviceId, self::string($p, 'conversation', 64));
        return [];
    }

    /**
     * An answer of the agent said aloud in an open conversation of the device, while a model of speech synthesis is
     * set: the sound in base64. The text is the device's (the answer it shows), bounded; the speech is counted as the
     * member's.
     *
     * @param array<array-key, mixed> $p
     * @return array{audio: string, type: string}
     */
    private function conversationSpeak(Member $m, int $deviceId, array $p): array {
        $talks = $this->conversations ?? throw new MethodNotFound();
        $speak = $this->speak ?? throw new MethodNotFound();
        if (!$talks->has($m, $deviceId, self::string($p, 'conversation', 64))) {
            throw new RpcError(AppChatError::NOT_FOUND, self::NOT_FOUND);
        }
        $text = trim(self::string($p, 'text', self::SPEAK_MAX * 4));
        if ($text === '' || mb_strlen($text) > self::SPEAK_MAX) {
            throw new RpcError(sprintf('text: 1 to %d characters', self::SPEAK_MAX), self::INVALID_PARAMS);
        }
        // spec: brief/client-app.md#голос-в-настройках-клиента — the voice the device chose, only one of the list
        $model = array_key_exists('model', $p) && $p['model'] !== null ? self::string($p, 'model', 200) : null;
        if ($model !== null && !in_array($model, $this->voices === null ? [] : ($this->voices)(), true)) {
            throw new RpcError('model: not one of speech.voices', self::INVALID_PARAMS);
        }
        $this->bound($deviceId, 'speak', self::SPEAKS_PER_MINUTE);
        $sound = $speak($m, $text, $model) ?? throw new RpcError('speech: not made', RpcError::SERVER);
        return ['audio' => base64_encode($sound['bytes']), 'type' => $sound['type']];
    }

    /**
     * The model a live conversation is recognised with: always a stream of the server, whatever model the device
     * dictates with — the settings show it beside the switch of the voices.
     *
     * spec: brief/client-app.md#голос-в-настройках-клиента
     *
     * @return array{model: ?array{id: string, title: string}}
     */
    private function conversationModel(int $deviceId): array {
        $talks = $this->conversations;
        if ($talks === null || !$this->talking()) {
            throw new MethodNotFound();
        }
        $this->bound($deviceId, 'reads', self::READS_PER_MINUTE);
        $ref = $talks->model();
        return ['model' => $ref === null ? null : ['id' => $ref, 'title' => AppSpeechModels::title($ref)]];
    }

    /**
     * The models the answers of a live conversation can be said with: the device chooses one.
     *
     * spec: brief/client-app.md#голос-в-настройках-клиента
     *
     * @return array{models: list<array{id: string, title: string}>}
     */
    private function speechVoices(Member $m, int $deviceId): array {
        $voices = $this->voices;
        if ($voices === null || !$this->talking() || $this->speak === null) {
            throw new MethodNotFound();
        }
        $this->bound($deviceId, 'reads', self::READS_PER_MINUTE);
        $models = [];
        foreach (array_slice($voices(), 0, 40) as $ref) {
            $models[] = ['id' => $ref, 'title' => AppSpeechModels::title($ref)];
        }
        return ['models' => $models];
    }

    /**
     * Whether an upload is the member's recorded voice and how long a sound or a video plays: only a sound (`audio/*`)
     * is a voice, a sound or a video (`video/*`, taken by the camera of the input) has a length, at most ten minutes.
     *
     * spec: brief/client-app.md#голос-в-клиентском-приложении
     * spec: brief/client-app.md#фото-и-видео-с-камеры
     *
     * @param array<array-key, mixed> $p
     * @return array{bool, ?int}
     */
    private static function sound(array $p, ?string $mime): array {
        $voice = self::bool($p, 'voice', false);
        $duration = array_key_exists('duration', $p) && $p['duration'] !== null ? self::int($p, 'duration', 1) : null;
        if ($duration !== null && $duration > WebsocketMessenger::VOICE_SECONDS_MAX) {
            throw new RpcError(sprintf('duration: 1 to %d seconds', WebsocketMessenger::VOICE_SECONDS_MAX), self::INVALID_PARAMS);
        }
        $sound = $mime !== null && str_starts_with($mime, 'audio/');
        if ($voice && !$sound) {
            throw new RpcError('voice: only with a mime audio/*', self::INVALID_PARAMS);
        }
        if ($duration !== null && !$sound && ($mime === null || !str_starts_with($mime, 'video/'))) {
            throw new RpcError('duration: only with a mime audio/* or video/*', self::INVALID_PARAMS);
        }
        return [$voice, $duration];
    }

    /**
     * The address to GET a file a message of the chat carried; a file no longer kept is `gone`.
     *
     * @param array<array-key, mixed> $p
     * @return array{url: string}
     */
    private function download(Member $m, int $deviceId, array $p): array {
        [$files, $tickets] = $this->fileStores();
        $this->bound($deviceId, 'files', self::FILES_PER_MINUTE);
        $chat = $this->readable($m, $p, 'download');
        $file = self::string($p, 'file', 128);
        // spec: brief/client-app.md#места-мессенджеров-в-клиентском-приложении — a file of a place: the copy of the feed or the
        //       messenger's, kept for the ticket like a file of an app chat
        $place = $this->place($chat);
        // spec: brief/client-app.md#большие-файлы-чатов — a big file is on the disk, whole
        $shelved = $place === null ? $files->shelved($chat, $file) !== null : $this->places?->shelved($place, $file) === true;
        if ($place !== null && $this->places !== null && !$shelved && !$files->has($chat, $file)) {
            // a file too big for the memory is brought from its messenger onto the disk
            $shelved = $this->places->bring($place, $file);
            $found = $shelved ? null : $this->places->file($place, $file);
            if ($found !== null) {
                $files->keep($chat, $file, $found['name'], $found['mime'], $found['bytes']);
            }
        }
        if (!$shelved && !$files->has($chat, $file)) {
            throw new RpcError('gone', self::NOT_FOUND);
        }
        // spec: brief/client-app.md#видео-в-чате — a player reads one address many times, by parts
        $stream = self::bool($p, 'stream', false);
        if ($stream) {
            $files->shelve($chat, $file);
        }
        return ['url' => self::FILES_PATH . $tickets->issue($deviceId, $m->id, $chat, $stream ? AppFileTickets::STREAM : AppFileTickets::DOWNLOAD, $file)];
    }

    /** @return array{AppFiles, AppFileTickets} */
    private function fileStores(): array {
        if ($this->files === null || $this->tickets === null) {
            throw new MethodNotFound();
        }
        return [$this->files, $this->tickets];
    }

    /** The chat is one the member writes in; else forbidden when it is read, not found when it is not. */
    private function writable(Member $m, string $chat, string $action): void {
        if (!$this->chats->canWrite($m, $chat)) {
            $reads = $this->chats->canRead($m, $chat);
            $this->logger->notice('App chat refused', ['member' => $m->id, 'chat' => self::loggable($chat), 'action' => $action, 'reason' => $reads ? 'forbidden' : 'not_found']);
            throw $reads ? new RpcError(AppChatError::FORBIDDEN, self::FORBIDDEN) : new RpcError(AppChatError::NOT_FOUND, self::NOT_FOUND);
        }
    }

    /**
     * The events of a chat after `seq`; a snapshot is needed when they are gone, the server restarted or they would not
     * fit one answer.
     *
     * @param array<array-key, mixed> $p
     * @return array<string, mixed>
     */
    private function since(Member $m, int $deviceId, array $p): array {
        $this->bound($deviceId, 'reads', self::READS_PER_MINUTE);
        $chat = $this->readable($m, $p, 'since');
        $seq = self::int($p, 'seq', 0);
        $epoch = self::string($p, 'epoch', 128, true);
        $frames = $this->messenger->since($chat, $seq, $epoch);
        if ($frames === null) {
            return ['snapshot' => true];
        }
        $events = array_map(self::event(...), $frames);
        try {
            $bytes = strlen(json_encode($events, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        } catch (\JsonException) {
            return ['snapshot' => true];
        }
        return $bytes > self::REPLY_MAX ? ['snapshot' => true] : ['events' => $events];
    }

    /**
     * The layout of the panes of a project (no `project` — chats without one).
     *
     * spec: brief/client-app.md#раскладка-панелей
     *
     * @param array<array-key, mixed> $p
     * @return array<string, mixed>
     */
    private function layoutGet(Member $m, int $deviceId, array $p): array {
        $this->bound($deviceId, 'reads', self::READS_PER_MINUTE);
        $layouts = $this->layouts ?? throw new MethodNotFound();
        $got = $layouts->get($m, self::project($p), self::window($p));
        return ['layout' => $got['layout'] ?? new \stdClass(), 'version' => $got['version'], 'dropped' => $got['dropped']];
    }

    /**
     * Keeps the layout; the other devices of the member are told `layout.changed {project, version}`.
     *
     * @param array<array-key, mixed> $p
     * @return array{version: int}
     */
    private function layoutPut(Member $m, int $deviceId, array $p): array {
        $this->bound($deviceId, 'layout', self::LAYOUTS_PER_MINUTE);
        $layouts = $this->layouts ?? throw new MethodNotFound();
        $project = self::project($p);
        $window = self::window($p);
        $version = $layouts->put($m, $project, $p['layout'] ?? null, $window);
        foreach ($this->listeners as $key => [$memberId, $notify]) {
            if ($memberId === $m->id && !$notify('layout.changed', ['project' => $project, 'version' => $version, 'window' => $window])) {
                unset($this->listeners[$key]);
            }
        }
        return ['version' => $version];
    }

    /**
     * The window a call is about: `window` given, else the first one.
     *
     * spec: brief/client-app.md#окна-приложения
     *
     * @param array<array-key, mixed> $p
     */
    private static function window(array $p): string {
        $window = $p['window'] ?? null;
        if ($window === null) {
            return AppWindows::MAIN;
        }
        if (!is_string($window) || !AppWindows::valid($window)) {
            throw new RpcError('window', self::INVALID_PARAMS);
        }
        return $window;
    }

    private ?AppWindows $windows = null;

    /** spec: brief/client-app.md#окна-приложения */
    private ?AppJobs $jobs = null;
    /** @var \Closure(int): ?Member|null a member by number, for telling who sees a changed job */
    private ?\Closure $memberOf = null;
    /** @var array<int, true> jobs whose change waits to be told */
    private array $changedJobs = [];
    /** @var array<int, true> jobs whose run ended since the last telling */
    private array $endedJobs = [];

    /** A run of the job ended with something to look at: the event of its change says so. */
    public function jobEnded(\OpenCCK\Domain\Job\Job $job): void {
        if ($this->jobs !== null) {
            $this->endedJobs[$job->id] = true;
            $this->jobChanged($job);
        }
    }

    /**
     * spec: brief/client-app.md#задания-и-службы-в-приложении
     *
     * @param \Closure(int): ?Member $memberOf
     */
    public function useJobs(AppJobs $jobs, \Closure $memberOf): void {
        $this->jobs = $jobs;
        $this->memberOf = $memberOf;
    }

    /**
     * A job changed (a run, a result, a question, an action): the devices of whoever sees it are told `jobs.changed
     * {job, project, ended}` once a second at most; a client reads the list of its open panel again and marks the
     * project when a run ended.
     *
     * spec: brief/client-app.md#задания-и-службы-в-приложении
     */
    public function jobChanged(\OpenCCK\Domain\Job\Job $job): void {
        if ($this->jobs === null || isset($this->changedJobs[$job->id])) {
            return;
        }
        $this->changedJobs[$job->id] = true;
        \Revolt\EventLoop::delay(1.0, function () use ($job): void {
            $ended = isset($this->endedJobs[$job->id]);
            unset($this->changedJobs[$job->id], $this->endedJobs[$job->id]);
            $seen = [];
            foreach ($this->listeners as $key => [$memberId, $notify]) {
                $seen[$memberId] ??= ($m = $this->memberOf === null ? null : ($this->memberOf)($memberId)) !== null && $this->jobs?->seesJob($m, $job) === true;
                if ($seen[$memberId] && !$notify('jobs.changed', ['job' => $job->id, 'project' => $job->projectId, 'ended' => $ended])) {
                    unset($this->listeners[$key]);
                }
            }
        });
    }

    /** the events of the panels of a context, by the kind of the panel */
    private const PANEL_EVENTS = ['daemons' => 'daemons.changed', 'background' => 'background.changed', 'subagents' => 'subagents.changed', 'browser' => 'browser.tabs.changed', 'skills' => 'skills.changed', 'mcp' => 'mcp.changed', 'machines' => 'machines.changed', 'files' => 'explorer.changed'];
    /** @var (\Closure(Member, string): bool)|null whether a member sees a context */
    private ?\Closure $panelSees = null;
    /** @var array<string, true> changes of a context waiting to be told, `kind|context` */
    private array $changedPanels = [];

    /**
     * @param \Closure(Member, string): bool $sees whether a member sees a context
     * @param \Closure(int): ?Member $memberOf
     */
    public function usePanels(\Closure $sees, \Closure $memberOf): void {
        $this->panelSees = $sees;
        $this->memberOf ??= $memberOf;
    }

    /**
     * Something a panel of a context shows changed: daemons, subagents, browser tabs, skills, MCP or files. The devices of
     * whoever sees the context are told `<kind>.changed {context}` once a second at most; the event carries no
     * content — a client reads the list again, and the read checks the rights.
     *
     * spec: brief/client-app.md#события-панелей
     */
    public function contextChanged(string $kind, string $context): void {
        $event = self::PANEL_EVENTS[$kind] ?? null;
        $key = $kind . '|' . $context;
        if ($event === null || $this->panelSees === null || isset($this->changedPanels[$key]) || preg_match('/^(member:\d{1,10}|project:\d{1,10}|global)$/D', $context) !== 1) {
            return;
        }
        $this->changedPanels[$key] = true;
        \Revolt\EventLoop::delay(1.0, function () use ($key, $event, $context): void {
            unset($this->changedPanels[$key]);
            $seen = [];
            foreach ($this->listeners as $listener => [$memberId, $notify]) {
                if (!isset($seen[$memberId])) {
                    $member = $this->memberOf === null ? null : ($this->memberOf)($memberId);
                    $seen[$memberId] = $member !== null && $this->panelSees !== null && ($this->panelSees)($member, $context);
                }
                if ($seen[$memberId] && !$notify($event, ['context' => $context])) {
                    unset($this->listeners[$listener]);
                }
            }
        });
    }

    /**
     * @param array<array-key, mixed> $p
     * @return array<string, mixed>
     */
    private function jobsCall(Member $m, int $deviceId, string $method, array $p): array {
        $jobs = $this->jobs ?? throw new MethodNotFound();
        if ($method === 'job.act') {
            $this->bound($deviceId, 'layout', self::WRITES_PER_MINUTE);
            return $jobs->act($m, self::int($p, 'id', 1), self::string($p, 'action', 20));
        }
        $this->bound($deviceId, 'reads', self::READS_PER_MINUTE);
        return match ($method) {
            'jobs.contexts' => ['items' => $jobs->contexts($m)],
            'jobs.runs' => $jobs->runs($m, self::int($p, 'id', 1)),
            default => $jobs->list($m, self::string($p, 'context', 40)),
        };
    }

    private ?\OpenCCK\App\Service\DaemonCommands $daemons = null;

    public function useDaemons(\OpenCCK\App\Service\DaemonCommands $daemons): void {
        $this->daemons = $daemons;
    }

    /**
     * spec: brief/client-app.md#задания-и-службы-в-приложении
     *
     * @param array<array-key, mixed> $p
     * @return array<string, mixed>
     */
    private function daemonsCall(Member $m, int $deviceId, string $method, array $p): array {
        $daemons = $this->daemons ?? throw new MethodNotFound();
        if ($method === 'daemon.act') {
            $this->bound($deviceId, 'layout', self::WRITES_PER_MINUTE);
            return $daemons->act($m, self::int($p, 'id', 1), self::string($p, 'action', 20)) ?? throw new AppChatError(AppChatError::NOT_FOUND);
        }
        $this->bound($deviceId, 'reads', self::READS_PER_MINUTE);
        if ($method === 'daemon.log') {
            return ['text' => $daemons->logOf($m, self::int($p, 'id', 1)) ?? throw new AppChatError(AppChatError::NOT_FOUND)];
        }
        $context = self::string($p, 'context', 40);
        return ['context' => $context, 'items' => $daemons->rows($m, $context) ?? throw new AppChatError(AppChatError::NOT_FOUND)];
    }

    private ?AppBackground $background = null;

    public function useBackground(AppBackground $background): void {
        $this->background = $background;
    }

    /**
     * spec: brief/client-app.md#задания-и-службы-в-приложении
     *
     * @param array<array-key, mixed> $p
     * @return array<string, mixed>
     */
    private function backgroundCall(Member $m, int $deviceId, string $method, array $p): array {
        $background = $this->background ?? throw new MethodNotFound();
        if ($method === 'background.act') {
            $this->bound($deviceId, 'layout', self::WRITES_PER_MINUTE);
            $done = self::string($p, 'action', 20) === 'stop' ? $background->stop($m, self::int($p, 'id', 1)) : null;
            return $done ?? throw new AppChatError(AppChatError::NOT_FOUND);
        }
        $this->bound($deviceId, 'reads', self::READS_PER_MINUTE);
        if ($method === 'background.log') {
            return ['text' => $background->output($m, self::int($p, 'id', 1)) ?? throw new AppChatError(AppChatError::NOT_FOUND)];
        }
        $context = self::string($p, 'context', 40);
        return ['context' => $context, 'items' => $background->rows($m, $context) ?? throw new AppChatError(AppChatError::NOT_FOUND)];
    }

    /** a watched tab asks for a picture every two seconds, a list — one for each tab */
    private const SHOTS_PER_MINUTE = 240;
    private ?AppBrowserTabs $browserTabs = null;

    public function useBrowserTabs(AppBrowserTabs $tabs): void {
        $this->browserTabs = $tabs;
    }

    /**
     * spec: brief/client-app.md#задания-и-службы-в-приложении
     *
     * @param array<array-key, mixed> $p
     * @return array<string, mixed>
     */
    private function browserTabsCall(Member $m, int $deviceId, string $method, array $p): array {
        $tabs = $this->browserTabs ?? throw new MethodNotFound();
        $context = self::string($p, 'context', 40);
        if ($method === 'browser.tab') {
            $this->bound($deviceId, 'layout', self::WRITES_PER_MINUTE);
            return $tabs->act($m, $context, self::string($p, 'id', 80), self::string($p, 'action', 20));
        }
        if ($method === 'browser.shot') {
            $this->bound($deviceId, 'browser.shot', self::SHOTS_PER_MINUTE);
            return $tabs->shot($m, $context, self::string($p, 'profile', 32), self::string($p, 'id', 80), ($p['small'] ?? false) === true);
        }
        $this->bound($deviceId, 'reads', self::READS_PER_MINUTE);
        return $tabs->list($m, $context);
    }

    /** a watched tab asks for the next frame up to five times a second */
    private const FRAMES_PER_MINUTE = 1200;
    /** packs of presses and keys, not each of them */
    private const INPUTS_PER_MINUTE = 1500;
    private const TAB_ACTS_PER_MINUTE = 120;
    private ?AppBrowserControl $browserControl = null;
    /** @var list<string> how the addresses of the tabs of this agent begin */
    private array $tabLinks = [];

    /**
     * spec: brief/internet.md#ссылка-на-вкладку
     *
     * @param list<string> $links
     */
    public function useBrowserControl(AppBrowserControl $control, array $links = []): void {
        $this->browserControl = $control;
        $this->tabLinks = $links;
    }

    /**
     * A member acts in a tab of the browser. What they type, answer and copy passes through and is not kept.
     *
     * spec: brief/internet.md#управление-вкладкой
     *
     * @param array<array-key, mixed> $p
     * @return array<string, mixed>
     */
    private function browserControlCall(Member $m, int $deviceId, string $method, #[\SensitiveParameter] array $p): array {
        $control = $this->browserControl ?? throw new MethodNotFound();
        $at = new TabAddress(self::string($p, 'context', 40), self::string($p, 'profile', 32), self::string($p, 'id', 80));
        if ($method === 'browser.frame') {
            $this->bound($deviceId, 'browser.frame', self::FRAMES_PER_MINUTE);
            $panel = self::string($p, 'panel', 20);
            if (preg_match('/^[A-Za-z0-9_-]+$/D', $panel) !== 1) {
                throw new RpcError('panel: letters and digits', self::INVALID_PARAMS);
            }
            return $control->frame($m, $at, 'd' . $deviceId . '-' . $panel, self::bool($p, 'control', false), self::int($p, 'after', 0), self::string($p, 'hash', 64, true), self::int($p, 'wait', 0));
        }
        if ($method === 'browser.input') {
            $this->bound($deviceId, 'browser.input', self::INPUTS_PER_MINUTE);
            /** @var mixed $given */
            $given = $p['events'] ?? null;
            $given = is_array($given) ? $given : [];
            $events = array_values(array_filter($given, 'is_array'));
            if ($events === [] || count($events) !== count($given) || count($events) > AppBrowserControl::EVENTS_MAX) {
                throw new RpcError('events: up to ' . AppBrowserControl::EVENTS_MAX, self::INVALID_PARAMS);
            }
            return $control->input($m, $at, $events);
        }
        $this->bound($deviceId, 'browser.act', self::TAB_ACTS_PER_MINUTE);
        switch ($method) {
            case 'browser.go':
                return $control->go($m, $at, self::string($p, 'op', 10), isset($p['url']) ? self::string($p, 'url', 2048) : '');
            case 'browser.copy':
                return $control->copy($m, $at, self::bool($p, 'cut', false));
            case 'browser.window':
                return $control->window($m, $at, self::string($p, 'op', 10), isset($p['n']) ? self::int($p, 'n', 1) : null);
            case 'browser.answer':
                $answer = ['ok' => self::bool($p, 'ok', false)];
                foreach (['text' => 16_000, 'user' => 2000, 'password' => 4000, 'value' => 400] as $key => $max) {
                    if (isset($p[$key])) {
                        $answer[$key] = self::string($p, $key, $max, true);
                    }
                }
                return $control->answer($m, $at, self::string($p, 'ask', 40), $answer);
        }
        $tickets = $this->tickets ?? throw new MethodNotFound();
        [$direction, $file] = $method === 'browser.upload'
            ? [AppFileTickets::TAB_IN, $control->announce($m, $at, self::string($p, 'ask', 40), self::string($p, 'name', 1000), self::int($p, 'size', 0), self::bool($p, 'more', false))]
            : [AppFileTickets::TAB_OUT, $control->saved($m, $at, self::string($p, 'guid', 64))];
        return ['url' => self::FILES_PATH . $tickets->issue($deviceId, $m->id, $at->context, $direction, $file)];
    }

    private ?AppMachines $machinesPanel = null;

    public function useMachinesPanel(AppMachines $machines): void {
        $this->machinesPanel = $machines;
    }

    /**
     * spec: brief/client-app.md#задания-и-службы-в-приложении
     *
     * @param array<array-key, mixed> $p
     * @return array<string, mixed>
     */
    private function machinesCall(Member $m, int $deviceId, string $method, array $p): array {
        $machines = $this->machinesPanel ?? throw new MethodNotFound();
        $context = self::string($p, 'context', 40);
        if ($method === 'machine.act') {
            $this->bound($deviceId, 'layout', self::WRITES_PER_MINUTE);
            return $machines->act($m, $context, self::int($p, 'id', 1), self::string($p, 'action', 20));
        }
        $this->bound($deviceId, 'reads', self::READS_PER_MINUTE);
        return ['context' => $context, 'items' => $machines->list($m, $context)];
    }

    /** asks of the next picture and sound a device makes a minute: several a second for both */
    private const WATCH_PER_MINUTE = 1800;

    /**
     * spec: brief/connections.md#живой-экран-и-звук
     *
     * @param array<array-key, mixed> $p
     * @return array<string, mixed>
     */
    private function machineWatchCall(Member $m, int $deviceId, string $method, array $p): array {
        $machines = $this->machinesPanel ?? throw new MethodNotFound();
        if ($method === 'machine.watch.next') {
            $this->bound($deviceId, 'watch', self::WATCH_PER_MINUTE);
            return $machines->next($m, $deviceId, self::string($p, 'watch', 32), self::int($p, 'after', 0));
        }
        $this->bound($deviceId, 'layout', self::WRITES_PER_MINUTE);
        return match ($method) {
            'machine.watch.close' => $machines->close($m, $deviceId, self::string($p, 'watch', 32)),
            'machine.watcher.forget' => $machines->forgetWatcher($m, self::int($p, 'id', 1), self::int($p, 'member', 1), self::string($p, 'kind', 10)),
            'machine.displays' => $machines->displays($m, self::string($p, 'context', 40), self::int($p, 'id', 1)),
            default => $machines->open($m, $deviceId, self::string($p, 'context', 40), self::int($p, 'id', 1), self::string($p, 'kind', 10), self::string($p, 'target', 10)),
        };
    }

    private ?AppSubagents $subagents = null;

    public function useSubagents(AppSubagents $subagents): void {
        $this->subagents = $subagents;
    }

    /**
     * spec: brief/client-app.md#задания-и-службы-в-приложении
     *
     * @param array<array-key, mixed> $p
     * @return array<string, mixed>
     */
    private function subagentsCall(Member $m, int $deviceId, string $method, array $p): array {
        $subagents = $this->subagents ?? throw new MethodNotFound();
        if ($method === 'subagent.act') {
            $this->bound($deviceId, 'layout', self::WRITES_PER_MINUTE);
            /** @var mixed $position */
            $position = $p['position'] ?? null;
            /** @var mixed $text */
            $text = $p['text'] ?? null;
            return $subagents->act($m, self::int($p, 'id', 1), self::string($p, 'action', 20), is_int($position) ? $position : 0, is_string($text) ? $text : '');
        }
        $this->bound($deviceId, 'reads', self::READS_PER_MINUTE);
        $context = self::string($p, 'context', 40);
        return ['context' => $context, 'items' => $subagents->list($m, $context)];
    }

    public function useWindows(AppWindows $windows): void {
        $this->windows = $windows;
    }

    /**
     * The windows of the client app of the member, kept and forgotten; the other devices of the member are told
     * `windows.changed {}`.
     *
     * spec: brief/client-app.md#окна-приложения
     *
     * @param array<array-key, mixed> $p
     * @return array<string, mixed>
     */
    private function windowsCall(Member $m, int $deviceId, string $method, array $p): array {
        $windows = $this->windows ?? throw new MethodNotFound();
        if ($method === 'windows.list') {
            $this->bound($deviceId, 'reads', self::READS_PER_MINUTE);
            return ['items' => $windows->list($m)];
        }
        $this->bound($deviceId, 'layout', self::WRITES_PER_MINUTE);
        $result = $method === 'windows.put'
            ? ['window' => $windows->put($m, isset($p['window']) && is_array($p['window']) ? $p['window'] : [])]
            : ['ok' => $windows->remove($m, isset($p['id']) && is_string($p['id']) ? $p['id'] : '')];
        foreach ($this->listeners as $key => [$memberId, $notify]) {
            if ($memberId === $m->id && !$notify('windows.changed', new \stdClass())) {
                unset($this->listeners[$key]);
            }
        }
        return $result;
    }

    /**
     * The open nodes of the list of chats of the member.
     *
     * spec: brief/client-app.md#вид-чат
     *
     * @return array{nodes: array<string, bool>|\stdClass, version: int}
     */
    private function sidebarGet(Member $m, int $deviceId): array {
        $this->bound($deviceId, 'reads', self::READS_PER_MINUTE);
        $got = ($this->sidebarNodes ?? throw new MethodNotFound())->get($m);
        return ['nodes' => $got['nodes'] === [] ? new \stdClass() : $got['nodes'], 'version' => $got['version']];
    }

    /**
     * Keeps the open nodes; the devices of the member are told `sidebar.changed {version}`.
     *
     * @param array<array-key, mixed> $p
     * @return array{version: int}
     */
    private function sidebarPut(Member $m, int $deviceId, array $p): array {
        $this->bound($deviceId, 'sidebar', self::WRITES_PER_MINUTE);
        $version = ($this->sidebarNodes ?? throw new MethodNotFound())->put($m, $p['nodes'] ?? null);
        foreach ($this->listeners as $key => [$memberId, $notify]) {
            if ($memberId === $m->id && !$notify('sidebar.changed', ['version' => $version])) {
                unset($this->listeners[$key]);
            }
        }
        return ['version' => $version];
    }

    /**
     * @param array<array-key, mixed> $p
     * @throws RpcError
     */
    private static function project(array $p): ?int {
        return array_key_exists('project', $p) && $p['project'] !== null ? self::int($p, 'project', 1) : null;
    }

    /**
     * @param array<array-key, mixed> $p
     * @return array{stopped: bool}
     */
    private function stopRun(Member $m, int $deviceId, array $p): array {
        $this->bound($deviceId, 'writes', self::WRITES_PER_MINUTE);
        $chat = $this->readable($m, $p, 'stop');
        $askedBy = $this->askedBy === null ? null : ($this->askedBy)($chat);
        if (!$this->chats->canStop($m, $chat, $askedBy)) {
            $this->logger->notice('App chat refused', ['member' => $m->id, 'chat' => $chat, 'action' => 'stop', 'reason' => 'forbidden']);
            throw new RpcError(AppChatError::FORBIDDEN, self::FORBIDDEN);
        }
        return ['stopped' => $this->stop !== null && ($this->stop)($m, $chat)];
    }

    /**
     * Takes back the member's own messages the model has not got: each comes back whole and leaves the chat. A message
     * that is not in the answer was delivered, is someone else's or does not exist: these look alike.
     *
     * spec: brief/client-app.md#отзыв-сообщения
     *
     * @param array<array-key, mixed> $p
     * @return array{withdrawn: list<array{message: string, text: string, replyTo: ?string, quote: ?string, files: list<array{file: string, name: string, mime: ?string, size: int, kind: string}>, lost: list<string>}>}
     */
    private function withdrawn(Member $m, int $deviceId, array $p): array {
        $this->bound($deviceId, 'writes', self::WRITES_PER_MINUTE);
        $chat = self::string($p, 'chat', 80);
        $this->writable($m, $chat, 'withdraw');
        // a message of a place is already published to its people there
        if ($this->withdraw === null || $this->place($chat) !== null) {
            throw new RpcError(AppChatError::NOT_FOUND, self::NOT_FOUND);
        }
        /** @var mixed $given */
        $given = $p['messages'] ?? null;
        $ids = is_array($given) ? array_values(array_filter($given, static fn(mixed $id): bool => is_string($id) && $id !== '' && strlen($id) <= 64)) : [];
        if ($ids === [] || $ids !== $given || count($ids) > self::WITHDRAW_MAX) {
            throw new RpcError(sprintf('messages: 1 to %d ids', self::WITHDRAW_MAX), self::INVALID_PARAMS);
        }
        $withdraw = $this->withdraw;
        $withdrawn = [];
        foreach ($ids as $id) {
            $message = $this->history->writtenBy($chat, $id, $m->id);
            if ($message === null || !$withdraw($chat, $id)) {
                continue;
            }
            $files = [];
            $lost = [];
            foreach ($message->files as $file) {
                $upload = $file['file'] !== null && $this->messenger->returnUpload('p' . $m->id, $file['file']) ? $this->files?->returned($file['file'], $m->id, $chat) : null;
                if ($upload === null) {
                    $lost[] = $file['name'];
                } else {
                    $files[] = ['file' => $upload, 'name' => $file['name'], 'mime' => $file['mime'], 'size' => $file['size'], 'kind' => $file['kind']];
                }
            }
            $this->messenger->delete($chat, $id);
            $withdrawn[] = ['message' => $id, 'text' => $message->text, 'replyTo' => $message->replyTo, 'quote' => $message->quote, 'files' => $files, 'lost' => $lost];
        }
        $this->logger->info('App messages withdrawn', ['member' => $m->id, 'chat' => $chat, 'asked' => count($ids), 'withdrawn' => count($withdrawn)]);
        return ['withdrawn' => $withdrawn];
    }

    /**
     * The chat of the params, which the member reads; anything else looks missing.
     *
     * @param array<array-key, mixed> $p
     */
    private function readable(Member $m, array $p, string $action): string {
        $chat = self::string($p, 'chat', 80);
        if (!$this->chats->canRead($m, $chat)) {
            $this->logger->notice('App chat refused', ['member' => $m->id, 'chat' => self::loggable($chat), 'action' => $action, 'reason' => 'not_found']);
            throw new RpcError(AppChatError::NOT_FOUND, self::NOT_FOUND);
        }
        return $chat;
    }

    /** A chat id from a client as the journal may show it: one plain token or a place, or a mark. */
    private static function loggable(string $chat): string {
        return preg_match(self::CHAT_PATTERN, $chat) === 1 || AppPlaces::parse($chat) !== null ? $chat : '?';
    }

    /** An upload went with a message: it is not named again. */
    private function spent(string $upload): void {
        $this->files?->used($upload);
    }

    /** The place of another messenger a chat id names; null — a chat of the messenger ws. */
    private function place(string $chat): ?\OpenCCK\Domain\Messenger\Place {
        $place = AppPlaces::parse($chat);
        if ($place !== null && $this->places === null) {
            // a server without places: such a chat looks missing
            throw new RpcError(AppChatError::NOT_FOUND, self::NOT_FOUND);
        }
        return $place;
    }

    /**
     * Tells the devices of the given personal chats that their list of chats changed.
     *
     * @param list<string> $audience
     */
    private function changed(array $audience): void {
        $members = [];
        foreach ($audience as $chat) {
            if (preg_match('/^ws:p([1-9][0-9]{0,17})$/D', $chat, $match) === 1) {
                $members[(int) $match[1]] = true;
            }
        }
        foreach ($this->listeners as $key => [$memberId, $notify]) {
            if (isset($members[$memberId]) && !$notify('chats.changed', new \stdClass())) {
                unset($this->listeners[$key]);
            }
        }
    }

    /**
     * Counts a call of a device; past the bound in a minute — `-32005 too often`.
     *
     * @throws RpcError
     */
    private function bound(int $deviceId, string $kind, int $perMinute): void {
        $now = ($this->clock)();
        $key = $deviceId . ':' . $kind;
        $recent = array_values(array_filter($this->calls[$key] ?? [], static fn(float $at): bool => $now - $at < 60.0));
        if (count($recent) >= $perMinute) {
            $this->calls[$key] = $recent;
            throw new RpcError('too often', self::LIMIT);
        }
        unset($this->calls[$key]);
        $recent[] = $now;
        $this->calls[$key] = $recent;
        if (count($this->calls) > self::DEVICES_COUNTED) {
            unset($this->calls[array_key_first($this->calls)]);
        }
    }

    /**
     * @param array<array-key, mixed> $p
     * @throws RpcError
     */
    private static function string(array $p, string $key, int $maxBytes, bool $empty = false): string {
        $value = $p[$key] ?? null;
        if (!is_string($value) || strlen($value) > $maxBytes || (!$empty && $value === '')) {
            throw new RpcError($key . ': a string', self::INVALID_PARAMS);
        }
        return $value;
    }

    /**
     * @param array<array-key, mixed> $p
     * @throws RpcError
     */
    private static function int(array $p, string $key, int $min): int {
        $value = $p[$key] ?? null;
        if (!is_int($value) || $value < $min) {
            throw new RpcError(sprintf('%s: a number from %d', $key, $min), self::INVALID_PARAMS);
        }
        return $value;
    }

    /**
     * @param array<array-key, mixed> $p
     * @throws RpcError
     */
    private static function bool(array $p, string $key, bool $default): bool {
        if (!array_key_exists($key, $p)) {
            return $default;
        }
        if (!is_bool($p[$key])) {
            throw new RpcError($key . ': true or false', self::INVALID_PARAMS);
        }
        return $p[$key];
    }
}
