<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\MessageHandler;
use Mercurius\Messenger\OutgoingMessage;
use OpenCCK\App\Agent\ApprovalService;
use OpenCCK\App\Agent\RunQueue;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\Domain\Entity\Permission;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Repository\ConversationRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function Mercurius\I18n\t;

/**
 * Handles one incoming message: checks who writes, answers commands, and hands everything else to the run scheduler.
 * It returns at once, so the chat queue is never held by a running task and /stop always gets through.
 *
 * spec: brief/members.md#новый-посетитель — a visitor waits for the owner; a refused one is refused
 * spec: brief/agent-loop.md#приостановленный-вызов-и-исход — control commands bypass a busy conversation
 */
final class ChatService implements MessageHandler {
    // spec: brief/operations.md#язык-агента — the texts live in the mercurius-i18n catalogs; these are their keys
    public const REFUSAL = 'chat.refusal';
    public const NOT_TEXT = 'chat.not_text';
    public const NEW_CONVERSATION = 'chat.new_conversation';
    public const GREETING = 'chat.greeting';
    public const NOTHING_TO_STOP = 'chat.nothing_to_stop';
    public const NO_GRANTS = 'chat.no_grants';
    public const AGENT_OWNER_ONLY = 'chat.owner_only';
    /**
     * Old commands, still understood for one release: the list of grants was /permissions.
     *
     * spec: brief/glossary.md#имена-хранения
     */
    private const RENAMED_COMMANDS = ['/permissions' => '/grants', '/aliases' => '/words', '/dream' => '/sleep'];
    public const PRIVATE_ONLY = 'chat.private_only';
    public const MEMORY_PRIVATE = 'chat.memory_private';
    public const SECRET_PRIVATE = 'chat.secret_private';
    private const REPORT_LIMIT = 3500;
    /** @var array<string, true> messages of the update being handled that are already deleted */
    private array $gone = [];

    public function __construct(
        private readonly SenderResolver $senderResolver,
        private readonly ConversationRepository $conversations,
        private readonly RunQueue $scheduler,
        private readonly Messenger $messenger,
        private readonly ?ApprovalService $approvals = null,
        private readonly ?RunReports $reports = null,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly ?MemoryCommands $memory = null,
        private readonly ?ProjectCommands $projects = null,
        private readonly ?ServerCommands $servers = null,
        private readonly ?SkillCommands $skills = null,
        private readonly ?McpCommands $mcp = null,
        private readonly ?JobCommands $jobs = null,
        private readonly ?Doctor $doctor = null,
        private readonly ?SettingsCommands $settings = null,
        private readonly ?PeerCommands $peers = null,
        private readonly ?GroupGate $groups = null,
        /** the bot's id: a reply to its own message is named so */
        private readonly string $botId = '',
        /** names the run that wrote the message a reply answers */
        private readonly ?\OpenCCK\Domain\Repository\RunMessageRepository $runMessages = null,
        /** answers to the agent's personal messages go back to who asked */
        private readonly ?RelayService $relays = null,
        /** files of messages go into the sandbox and are described to the agent; null — files are not taken */
        private readonly ?\OpenCCK\App\Agent\Media\AttachmentIntake $intake = null,
        private readonly ?\OpenCCK\App\Service\PolicyService $policies = null,
        /** keys of the WebSocket API; null — no such channel */
        private readonly ?ApiKeyCommands $wsApiKeys = null,
        /** versions of the notes to the prompt; null — no self-improvement */
        private readonly ?PromptCommands $prompt = null,
    ) {}

    /**
     * The message answers words of somebody who is no active member: they stand in the request, however old they are.
     *
     * spec: brief/agent-loop.md#чужое-сообщение-в-группе
     */
    private function quotesOutsider(IncomingMessage $message): bool {
        $replied = $message->replied;
        if ($replied === null || ($replied->authorId !== null && $replied->authorId === $this->botId)) {
            return false;
        }
        return $replied->authorId === null || !$this->senderResolver->active($message->messenger, $replied->authorId);
    }

    /** @var (\Closure(string, string, string): void)|null */
    private ?\Closure $renewed = null;
    private ?\OpenCCK\App\Agent\Context\ChatCompactionPoints $chatCompaction = null;

    /** spec: brief/agent-loop.md#точка-сжатия-чата */
    public function useCompaction(\OpenCCK\App\Agent\Context\ChatCompactionPoints $compaction): void {
        $this->chatCompaction = $compaction;
    }

    /**
     * spec: brief/client-app.md#расход-беседы — a new conversation: the header of the chat in the client app is read again
     *
     * @param \Closure(string, string, string): void $renewed the messenger, the chat and the thread
     */
    public function useRenewed(\Closure $renewed): void {
        $this->renewed = $renewed;
    }

    /** proposals of improvements: /proposals shows the undecided ones again */
    private ?\OpenCCK\App\Improve\Improvements $improvements = null;

    public function useImprovements(\OpenCCK\App\Improve\Improvements $improvements): void {
        $this->improvements = $improvements;
    }

    /** the owner passes ownership on: /owner <number> */
    private ?AgentOwnershipTransfer $agentOwnership = null;

    public function useAgentOwnership(AgentOwnershipTransfer $agentOwnership): void {
        $this->agentOwnership = $agentOwnership;
    }

    /** @var (\Closure(IncomingMessage, array<string, string>): void)|null where what the member's own voices said goes */
    private ?\Closure $transcripts = null;

    /**
     * What the member's own voice in a message said, masked, by file — told once the files are taken in, for a channel
     * that shows it under the voice (the client app).
     *
     * spec: brief/client-app.md#голос-в-клиентском-приложении
     *
     * @param \Closure(IncomingMessage, array<string, string>): void $transcripts
     */
    public function useTranscripts(\Closure $transcripts): void {
        $this->transcripts = $transcripts;
    }

    /** @var (\Closure(int, \OpenCCK\Domain\Entity\Member): bool)|null whether a member who is not the owner may see the trace of a run */
    private ?\Closure $runVisible = null;

    /** @param \Closure(int, \OpenCCK\Domain\Entity\Member): bool $visible */
    public function useRunVisibility(\Closure $visible): void {
        $this->runVisible = $visible;
    }

    /** the owner's list of roles: /roles and /role */
    private ?RoleCatalog $roles = null;
    private ?\OpenCCK\App\Agent\Model\ModelRoles $modelRoles = null;

    /** spec: brief/self-improvement.md#самоулучшение — /models: roles, their history and a rollback */
    private ?\OpenCCK\App\Agent\Model\ProviderPauses $pauses = null;

    public function useModelRoles(\OpenCCK\App\Agent\Model\ModelRoles $roles, ?\OpenCCK\App\Agent\Model\ProviderPauses $pauses = null): void {
        $this->modelRoles = $roles;
        $this->pauses = $pauses;
    }

    private ?\OpenCCK\App\Export\ExportCommands $export = null;

    /** spec: brief/operations.md#экспорт-и-импорт-агента — /export: the owner's archive of the agent */
    public function useExport(\OpenCCK\App\Export\ExportCommands $export): void {
        $this->export = $export;
    }

    private ?\OpenCCK\App\Export\ImportCommands $import = null;

    /** spec: brief/operations.md#экспорт-и-импорт-агента — /import: the agent replaced by an archive */
    public function useImport(\OpenCCK\App\Export\ImportCommands $import): void {
        $this->import = $import;
    }

    private ?CodexCommands $codex = null;
    private ?GrokCommands $grok = null;
    private ?MiniMaxCommands $minimax = null;
    private ?CopilotCommands $copilot = null;
    private ?KiloCommands $kilo = null;
    private ?ClaudeCommands $claude = null;

    private ?AntigravityCommands $antigravity = null;

    private ?KimiCommands $kimi = null;

    /** spec: brief/models.md#подписка-kimi-code-условия-и-лимиты — /kimi: the owner's Kimi Code subscription */
    public function useKimi(KimiCommands $kimi): void {
        $this->kimi = $kimi;
    }

    /** spec: brief/models.md#google-по-подписке — /antigravity: the owner's Google Antigravity plan */
    public function useAntigravity(AntigravityCommands $antigravity): void {
        $this->antigravity = $antigravity;
    }

    /** spec: brief/models.md#вход-в-подписку-claude — /claude: the owner's Claude subscription */
    public function useClaude(ClaudeCommands $claude): void {
        $this->claude = $claude;
    }

    /** spec: brief/models.md#провайдеры-моделей-openrouter-и-openai — /codex: the owner's ChatGPT subscription */
    public function useCodex(CodexCommands $codex): void {
        $this->codex = $codex;
    }

    /** spec: brief/models.md#подписка-supergrok — /grok: the owner's SuperGrok subscription */
    public function useGrok(GrokCommands $grok): void {
        $this->grok = $grok;
    }

    /** spec: brief/models.md#minimax-coding-plan — /minimax: the owner's MiniMax Coding Plan */
    public function useMiniMax(MiniMaxCommands $minimax): void {
        $this->minimax = $minimax;
    }

    private ?GeminiCommands $gemini = null;

    /** spec: brief/models.md#команда-gemini — /gemini: the models of Google by a key of Google AI Studio */
    public function useGemini(GeminiCommands $gemini): void {
        $this->gemini = $gemini;
    }

    /** spec: brief/models.md#github-copilot — /copilot: the owner's GitHub Copilot */
    public function useCopilot(CopilotCommands $copilot): void {
        $this->copilot = $copilot;
    }

    /** spec: brief/models.md#вход-в-kilo-code — /kilo: the owner's Kilo Code account without a key */
    public function useKilo(KiloCommands $kilo): void {
        $this->kilo = $kilo;
    }

    private ?\OpenCCK\App\Agent\Model\ModelListEditor $modelLists = null;

    private ?MirrorCommand $mirrorCommand = null;

    /** spec: brief/channels.md#зеркало-места — /mirror */
    public function useMirrorCommand(MirrorCommand $command): void {
        $this->mirrorCommand = $command;
    }

    /** spec: brief/models.md#списки-категорий-в-клиентском-приложении — /models changes the lists of the categories */
    public function useModelLists(\OpenCCK\App\Agent\Model\ModelListEditor $lists): void {
        $this->modelLists = $lists;
    }

    /**
     * /models — the roles and their latest changes; /models rollback <number> — a role back to that record;
     * /models lists — every category; /models add|remove|set|up|down <category> <models> — a list changed, the same way
     * the tool model_list changes it.
     */
    private function modelsCommand(\OpenCCK\App\Agent\Model\ModelRoles $roles, Member $sender, string $argument): string {
        $parts = preg_split('/\s+/', trim($argument)) ?: [];
        if (($parts[0] ?? '') === 'rollback') {
            return $roles->rollback((int) ltrim($parts[1] ?? '0', '#'), $sender);
        }
        if ($this->modelLists !== null && ($parts[0] ?? '') === 'lists') {
            return $this->modelLists->show();
        }
        $action = $parts[0] ?? '';
        if ($this->modelLists !== null && in_array($action, \OpenCCK\App\Agent\Model\ModelListEditor::ACTIONS, true)) {
            $split = preg_split('/[\s,]+/', implode(' ', array_slice($parts, 2)), -1, PREG_SPLIT_NO_EMPTY);
            $models = $split === false ? [] : $split;
            try {
                return $this->modelLists->change($sender, $parts[1] ?? '', $action, $models);
            } catch (\DomainException $e) {
                return $e->getMessage();
            }
        }
        $lines = [];
        foreach ($roles->current() as $role) {
            $lines[] = sprintf('%s: %s (%s)', $role->role, $role->model, $role->setBy === \OpenCCK\Domain\Agent\ModelRole::SET_BY_LIST ? $role->reason : $role->setBy)
                // spec: brief/models.md#модель-вне-плана-подписки — a role whose model the plan lacks now says so
                . (($warning = $this->pauses?->planWarning((string) $role->model)) === null ? '' : ' — ' . $warning);
        }
        $history = $roles->history(10);
        $lines[] = '';
        $lines[] = $history === [] ? t('model.model_roles.history_empty') : t('model.model_roles.history');
        foreach ($history as $record) {
            $lines[] = sprintf('#%d %s → %s · %s · %s', $record['id'], $record['role'], $record['model'], gmdate('Y-m-d H:i', $record['at']), mb_substr($record['reason'], 0, 120));
        }
        return implode("\n", $lines);
    }

    private ?\OpenCCK\App\Agent\BanList $bans = null;
    private ?\OpenCCK\App\Export\ProjectArchiveCommands $projectArchives = null;
    private ?\OpenCCK\App\Peer\StreamCommands $streamCommands = null;
    private ?AgentOwnerOverview $overview = null;

    public function useOverview(AgentOwnerOverview $overview): void {
        $this->overview = $overview;
    }

    /** @var (\Closure(Member): string)|null a line `mdc1.` to sign in to the client app as this member */
    private ?\Closure $appInvite = null;

    /**
     * spec: brief/client-app.md#вход-в-клиентское-приложение — `/app` gives the sender a line to sign in to the client app
     *
     * @param \Closure(Member): string $invite
     */
    public function useAppInvite(\Closure $invite): void {
        $this->appInvite = $invite;
    }

    public function useStreams(\OpenCCK\App\Peer\StreamCommands $commands): void {
        $this->streamCommands = $commands;
    }

    public function useProjectArchives(\OpenCCK\App\Export\ProjectArchiveCommands $archives): void {
        $this->projectArchives = $archives;
    }

    private ?SshKeyCommands $sshKeys = null;

    public function useSshKeys(SshKeyCommands $keys): void {
        $this->sshKeys = $keys;
    }

    private ?\OpenCCK\App\Machine\MachineCommands $machines = null;

    /** spec: brief/connections.md#регистрация-машины — /machine: the list, disconnecting, renaming */
    public function useMachines(\OpenCCK\App\Machine\MachineCommands $machines): void {
        $this->machines = $machines;
    }

    private ?ContextCommands $contexts = null;
    private ?ConversationContexts $places = null;
    private ?FolderTree $tree = null;
    private ?SandboxHolders $holders = null;

    /**
     * The policy of a message's own handling (its attachments) in the folder of the place: the root of the shared
     * context, the folder of a project, the member's own.
     *
     * spec: brief/agent-loop.md#папка-контекста
     */
    private function inContext(\OpenCCK\Domain\Entity\Member $sender, \OpenCCK\Domain\Agent\MemberPolicy $policy, IncomingMessage $message): \OpenCCK\Domain\Agent\MemberPolicy {
        if ($this->places === null) {
            return $policy;
        }
        $place = $this->places->of($sender, $message->messenger, $message->chatId, MessageMeta::topicKey($message));
        $holder = match (true) {
            $place->kind === ConversationContext::GLOBAL && $sender->isAgentOwner() => 0,
            $place->project !== null => $this->holders?->forProject($place->project),
            default => null,
        };
        return $holder === null ? $policy : $policy->withMcpContext($policy->mcpContext, $policy->mcpOpen, $holder);
    }
    /** @var (\Closure(\OpenCCK\Domain\Entity\Member): ?\OpenCCK\Domain\Agent\SandboxLimits)|null */
    private ?\Closure $sandboxLimits = null;

    /** spec: brief/channels.md#команда-diff */
    public function useDiff(DiffCommands $diff): void {
        $this->diff = $diff;
    }

    private ?DiffCommands $diff = null;

    /**
     * spec: brief/members.md#контекст-беседы-в-личном-чате — /context switches the context of the conversation,
     * /ls shows its folder
     *
     * @param \Closure(\OpenCCK\Domain\Entity\Member): ?\OpenCCK\Domain\Agent\SandboxLimits $sandboxLimits
     */
    public function useContexts(ContextCommands $contexts, ConversationContexts $places, FolderTree $tree, \Closure $sandboxLimits, ?SandboxHolders $holders = null): void {
        $this->holders = $holders;
        $this->contexts = $contexts;
        $this->places = $places;
        $this->tree = $tree;
        $this->sandboxLimits = $sandboxLimits;
    }

    private ?\OpenCCK\App\Agent\Model\ProviderQuotas $quotas = null;

    /** spec: brief/models.md#остатки-подписок-и-ключей — /usage starts with what is left */
    public function useQuotas(\OpenCCK\App\Agent\Model\ProviderQuotas $quotas): void {
        $this->quotas = $quotas;
    }

    /** /usage [days]: what is left, then the spend; /usage <provider>: what is left of one. */
    private function usage(string $argument): string {
        $argument = trim($argument);
        $reports = $this->reports;
        $spend = $reports === null ? '' : $reports->usage(ctype_digit($argument) ? (int) $argument : 7);
        if ($this->quotas === null) {
            return $spend;
        }
        if ($argument !== '' && !ctype_digit($argument)) {
            $one = \OpenCCK\App\Agent\Tool\Self\SpendingTool::quota($this->quotas, $argument);
            return $one->content;
        }
        return \OpenCCK\App\Agent\Model\ProviderQuotas::render($this->quotas->all()) . "\n\n" . $spend;
    }

    private ?ChatChoices $chatChoices = null;

    /** spec: brief/models.md#команды-model-и-effort — /model and the effort of the chat in /effort */
    public function useChatChoices(ChatChoices $choices): void {
        $this->chatChoices = $choices;
    }

    private ?EffortCommands $effort = null;
    private ?\OpenCCK\Domain\Repository\ConversationRepository $effortConversations = null;

    /** spec: brief/models.md#усилие-мышления — /effort */
    public function useEffort(EffortCommands $effort, \OpenCCK\Domain\Repository\ConversationRepository $conversations): void {
        $this->effort = $effort;
        $this->effortConversations = $conversations;
    }

    public function useBans(\OpenCCK\App\Agent\BanList $bans): void {
        $this->bans = $bans;
    }

    public function useRoles(RoleCatalog $roles): void {
        $this->roles = $roles;
    }

    /** /roles — the list; /role add|set|remove … — a change. */
    private function roleCommand(RoleCatalog $roles, string $argument): string {
        $parts = preg_split('/\s+/', trim($argument), 4) ?: [];
        try {
            return match ($parts[0] ?? '') {
                'add' => $roles->add($parts[1] ?? '', trim(($parts[2] ?? '') . ' ' . ($parts[3] ?? ''))),
                'set' => $roles->set($parts[1] ?? '', $parts[2] ?? '', $parts[3] ?? ''),
                'remove' => $roles->remove($parts[1] ?? ''),
                default => $roles->describe(),
            };
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage();
        }
    }

    /** The run that wrote the agent's message this one answers; null when it is not known. */
    private function runOfReply(IncomingMessage $message): ?int {
        $replied = MessageMeta::repliedToAgent($message, $this->botId);
        return $replied === null ? null : $this->runMessages?->runOf($message->messenger, $message->chatId, $replied);
    }

    private ?RepliedLookup $replied = null;

    /** spec: brief/channels.md#ответ-на-сообщение-агента — a reply whose text the messenger did not give gets it */
    public function useReplied(RepliedLookup $replied): void {
        $this->replied = $replied;
    }

    private ?\OpenCCK\App\Peer\PlaceFeed $feed = null;

    /** spec: brief/network.md#чтение-мест-агентами */
    public function useFeed(\OpenCCK\App\Peer\PlaceFeed $feed): void {
        $this->feed = $feed;
    }

    private ?AccountLinks $links = null;
    private ?ProjectMirror $mirror = null;

    /** spec: brief/channels.md#поток-проекта-в-нескольких-местах */
    private ?\OpenCCK\App\Job\MessageJobs $messageJobs = null;

    /** spec: brief/scheduler.md#задание-по-сообщению — a message in a place starts the jobs set to run on it */
    private ?DaemonCommands $daemonCommands = null;
    private ?\OpenCCK\App\Daemon\DaemonEndpoint $daemonEndpoint = null;

    /** spec: brief/agent-loop.md#точка-входа-служб */
    public function useDaemonEndpoint(\OpenCCK\App\Daemon\DaemonEndpoint $endpoint): void {
        $this->daemonEndpoint = $endpoint;
    }

    /** spec: brief/agent-loop.md#службы-песочницы */
    public function useDaemons(DaemonCommands $daemons): void {
        $this->daemonCommands = $daemons;
    }

    public function useMessageJobs(\OpenCCK\App\Job\MessageJobs $jobs): void {
        $this->messageJobs = $jobs;
    }

    public function useMirror(ProjectMirror $mirror): void {
        $this->mirror = $mirror;
    }

    /** spec: brief/members.md#связь-аккаунтов */
    /** @var (\Closure(string, string, \DateTimeImmutable, ?string): void)|null */
    private ?\Closure $seen = null;

    /** @param \Closure(string, string, \DateTimeImmutable, ?string): void $seen marks the account (channel, id) a person wrote from, with the name it shows now */
    public function useSeen(\Closure $seen): void {
        $this->seen = $seen;
    }

    public function useLinks(AccountLinks $links): void {
        $this->links = $links;
    }

    private ?\OpenCCK\App\Api\BotLogin $botLogin = null;

    /** spec: brief/client-app.md#вход-в-клиентское-приложение — sign-in of the client app through a link to the bot */
    public function useBotLogin(\OpenCCK\App\Api\BotLogin $botLogin): void {
        $this->botLogin = $botLogin;
    }

    /**
     * `/start login_<token>` in a private chat of Telegram: a known active member gets the card of the sign-in; a
     * person nobody knows goes the way of every visitor and learns that the sign-in works once the agent owner lets
     * them in. The token never reaches the feed of the place, the greeting or the visitor card. The agent owner answers
     * a card by typing the device's number in the same chat.
     */
    private function loginLink(IncomingMessage $message): bool {
        if ($this->botLogin === null || !$message->isPrivateChat || $message->messenger !== 'telegram' || \OpenCCK\App\Api\BotLogin::token($message->text) === null) {
            return false;
        }
        // the visitor card quotes the message: it gets a bare /start, the token stays out of it
        $member = $this->senderResolver->resolveMessage(self::withText($message, '/start'));
        if ($member === null || $member->status === MemberStatus::Rejected) {
            $this->logger->notice('Sign-in link from an unknown member refused', ['channel' => $message->messenger, 'user_id' => $message->userId]);
            $this->reply($message, t(self::REFUSAL));
        } elseif ($member->status === MemberStatus::Pending) {
            $this->reply($message, t(VisitorService::WAITING) . "\n\n" . t('login.after_admission'));
        } else {
            $this->botLogin->opened($message, $member);
        }
        return true;
    }

    /**
     * /link in a private chat, before the account is resolved: a code entered from an account nobody holds yet links it
     * and makes no visitor of it. The code never reaches the feed of the place.
     */
    private function linkCommand(IncomingMessage $message): bool {
        $text = trim($message->text);
        // the code is the first word after the command; what follows it (a thanks on the next line) is not part of it
        if ($this->links === null || !$message->isPrivateChat || !preg_match('~^/link(?:@\S+)?(?:\s+(\S+))?(?:\s|$)~iu', $text, $m)) {
            return false;
        }
        $code = trim($m[1] ?? '');
        if ($code !== '') {
            $this->reply($message, $this->links->redeem($message->messenger, $message->userId, $message->displayName ?? $message->userName, $code));
            return true;
        }
        $sender = $this->senderResolver->resolve($message->messenger, $message->userId, $message->displayName ?? $message->userName);
        if ($sender === null || $sender->status !== MemberStatus::Active) {
            // a visitor asking for a code goes the way of every visitor
            return false;
        }
        $this->reply($message, $this->links->issue($sender));
        return true;
    }

    public function handle(IncomingMessage $message): void {
        $this->gone = [];
        $message = $this->replied?->fill($message) ?? $message;
        // spec: brief/channels.md#домашний-мессенджер — a person is written to in the messenger they wrote from last
        if (!$message->fromBot && $this->seen !== null) {
            try {
                ($this->seen)($message->messenger, $message->userId, $message->receivedAt, $message->displayName);
            } catch (\Throwable $e) {
                $this->logger->warning('The account a person wrote from was not marked', ['error' => $e::class]);
            }
        }
        // spec: brief/channels.md#поток-проекта-в-нескольких-местах — the words of a person in one place of a project reach
        //       its other places; each place is written to on its own, nobody waits for them here
        if (!$message->isPrivateChat && $this->mirror !== null) {
            $this->mirror->heard($message);
        }
        if (!$message->isPrivateChat && $this->messageJobs !== null) {
            try {
                $this->messageJobs->heard($message);
            } catch (\Throwable $e) {
                $this->logger->warning('Jobs by message were not checked', ['error' => $e::class]);
            }
        }
        if (!$message->isPrivateChat && $this->groups !== null) {
            // spec: brief/channels.md#на-что-агент-отвечает-и-когда-молчит — a group decides who is answered and when
            $routed = $this->groups->route($message);
            if ($routed === null) {
                return;
            }
            [$known, $message, $silenceAllowed, $own, $said, $explicit] = $routed;
            $this->proceed($known, $message, $silenceAllowed, $own, $said, $explicit);
            return;
        }
        // spec: brief/members.md#связь-аккаунтов — a code is entered in a private chat only
        if ($this->linkCommand($message)) {
            return;
        }
        if ($this->loginLink($message)) {
            return;
        }
        if ($this->botLogin !== null && $message->messenger === 'telegram' && $this->botLogin->answered($message)) {
            return;
        }
        // spec: brief/network.md#чтение-мест-агентами — the owner's private chat is a place too; a secret in it is masked
        //       here and its message leaves the feed when it is deleted
        $this->feed?->heard($message);
        $member = $this->senderResolver->resolveMessage($message);
        if ($member === null || $member->status === MemberStatus::Rejected) {
            $this->logger->notice('Message from an unknown member refused', ['channel' => $message->messenger, 'user_id' => $message->userId]);
            $this->reply($message, t(self::REFUSAL));
            return;
        }
        if ($member->status === MemberStatus::Pending) {
            $this->reply($message, \Mercurius\I18n\t(VisitorService::WAITING));
            return;
        }
        // spec: brief/channels.md#личные-сообщения-участникам — an answer to the agent's question goes to the conversation that asked
        if ($this->relays?->answer($member, $message) === true) {
            return;
        }
        // spec: brief/agent-loop.md#точка-входа-служб — a reply to a question of a daemon is its answer, not a request
        if ($this->daemonEndpoint?->answered($message, $member) === true) {
            return;
        }
        $this->proceed($member, $message);
    }

    private ?RelayReminder $reminders = null;

    /** spec: brief/channels.md#напоминание-о-переданном */
    public function useReminders(RelayReminder $reminders): void {
        $this->reminders = $reminders;
    }

    /**
     * @param string|null $own the member's own words in the message, when they are not its whole text (a group)
     * @param string|null $said the text of the message when a header stands before it (a group)
     * @param bool $explicit the message itself is for the agent (RunQueue::submit)
     */
    private function proceed(Member $member, IncomingMessage $message, bool $silenceAllowed = false, ?string $own = null, ?string $said = null, bool $explicit = true): void {
        // spec: brief/channels.md#как-сделано-группы — a command in a group is a command: it is read from the member's
        //       own words, not from the message the group wraps them in; one no command knows goes to the agent wrapped
        $wrapped = null;
        if ($own !== null && str_starts_with(ltrim($own), '/')) {
            $wrapped = $message;
            $message = self::withText($message, ltrim($own));
        }
        $text = trim($message->text);
        if ($message->attachments === [] && $message->repliedAttachments === []) {
            // spec: brief/operations.md#команды-в-одном-сообщении — every command line is its own command
            $pieces = CommandBatch::split($text);
            if (count($pieces) > 1) {
                foreach ($pieces as $piece) {
                    // in a group each command line is the member's own words of its own
                    if ($wrapped === null) {
                        $this->proceed($member, self::withText($message, $piece), $silenceAllowed, $own, explicit: $explicit);
                    } else {
                        $this->proceed($member, $wrapped, $silenceAllowed, $piece, $piece, $explicit);
                    }
                }
                return;
            }
        }
        // spec: brief/internet.md#приём — a message with files is not empty: a photo without a caption reaches the agent
        $intake = $this->intake;
        $policies = $this->policies;
        $attached = ($message->attachments !== [] || $message->repliedAttachments !== []) && $intake !== null && $policies !== null;
        if ($text === '' && !$attached) {
            $this->reply($message, t(self::NOT_TEXT));
            return;
        }
        $original = $message;
        // a command ends at any white space: "/claude\tcode" is the command /claude
        $command = $text === '' ? '' : strtolower((preg_split('~\s~u', $text, 2) ?: [''])[0]);
        // a command addressed to the bot ("/secret@bot") is the command: every check below reads the bare name, and
        //      a secret it carries is deleted and masked as without the address (CommandSecrets reads it the same way)
        if (str_starts_with($command, '/') && str_contains($command, '@')) {
            $bare = explode('@', $command, 2)[0];
            $text = $bare . substr($text, strlen($command));
            $command = $bare;
        }
        $renamed = self::RENAMED_COMMANDS[$command] ?? null;
        if ($renamed !== null) {
            $text = $renamed . substr($text, strlen($command));
            $command = $renamed;
        }
        if ($command === '/start') {
            // spec: brief/channels.md#особенности-мессенджера-в-промпте — Slack takes "/…" itself: commands go through /mercurius
            $this->reply($message, t(self::GREETING) . ($message->messenger === \Mercurius\Messenger\Slack\SlackMessenger::NAME ? "\n\n" . t('chat.slack_commands') : ''));
            return;
        }
        // spec: brief/client-app.md#вход-в-клиентское-приложение — a line to sign in, only where nobody else reads it; a new
        //       device of a member who is not the agent owner still waits for the agent owner's approval after it enters
        if ($command === '/app' && $this->appInvite !== null) {
            if (!$message->isPrivateChat || $wrapped !== null) {
                $this->reply($message, t(self::PRIVATE_ONLY));
                return;
            }
            try {
                $this->reply($message, sprintf(t('chat.app_invite'), ($this->appInvite)($member)));
            } catch (\OpenCCK\App\Api\AppChatError) {
                $this->reply($message, t('chat.app_invite_limit'));
            }
            return;
        }
        if ($command === '/stop') {
            // The run's status message says "Остановлено." itself.
            if (!$this->scheduler->stop($this->conversations->openConversation($member->id, $message->messenger, $message->chatId, MessageMeta::topicKey($message)))) {
                $this->reply($message, t(self::NOTHING_TO_STOP));
            }
            return;
        }
        // spec: brief/members.md#связь-аккаунтов — accounts are linked and unlinked in a private chat only
        if (in_array($command, ['/link', '/unlink'], true) && $this->links !== null) {
            $code = $command === '/link' ? trim((preg_split('~\s+~u', trim(substr($text, strlen($command))), 2) ?: [''])[0]) : '';
            if ((!$message->isPrivateChat || $wrapped !== null) && $code !== '') {
                // a code shown to a group is spent: anyone there could enter it and take the issuer's account
                $this->links->burn($code);
                $this->reply($message, t('link.code_burned'));
                return;
            }
            $this->reply($message, match (true) {
                !$message->isPrivateChat || $wrapped !== null => t('link.private_only'),
                $command === '/unlink' => $this->links->unlink($member, substr($text, strlen($command))),
                // a /link line of several commands in one message: its code is entered as well
                $code !== '' => $this->links->redeem($message->messenger, $message->userId, $message->displayName ?? $message->userName, $code),
                default => $this->links->issue($member),
            });
            return;
        }
        // spec: brief/members.md#обзор-владельца-агента — a member at a glance, from the owner's own chat
        if ($command === '/overview' && $this->overview !== null) {
            $this->reply($message, $this->overview->show($member, trim(substr($text, strlen($command)))));
            return;
        }
        // spec: brief/network.md#потоки-мест-для-агентов — the owner gives agents the streams of places
        if (in_array($command, ['/stream', '/streams'], true) && $this->streamCommands !== null) {
            $this->reply($message, $this->streamCommands->handle($member, $message, $command, trim(substr($text, strlen($command)))));
            return;
        }
        // spec: brief/agent-loop.md#запреты — bans by command: the owner of the agent, and the owner of a project for it
        if ($command === '/deny' && $this->bans !== null) {
            $this->bans->command($member, trim(substr($text, strlen($command))), $message->chatId, $message->messageId, MessageMeta::topicKey($message) ?: null);
            return;
        }
        if ($command === '/grants') {
            $argument = trim(substr($text, strlen($command)));
            if (!$member->isAgentOwner()) {
                $this->reply($message, t(self::AGENT_OWNER_ONLY));
            } elseif (str_starts_with(strtolower($argument), 'allow') && $this->approvals !== null) {
                // spec: brief/agent-loop.md#разрешения-навсегда — a grant for an area as a whole, by the owner's command
                $this->reply($message, $this->approvals->allow($member, substr($argument, 5)));
            } elseif ($this->approvals?->showGrants($message->chatId, $message->messageId, $argument, MessageMeta::topicKey($message) ?: null) !== true) {
                $this->reply($message, t(self::NO_GRANTS));
            }
            return;
        }
        if (in_array($command, ['/usage', '/runs', '/trace', '/delegation'], true) && $this->reports !== null) {
            $this->report($member, $command, trim(substr($text, strlen($command))), $message);
            return;
        }
        if (in_array($command, ['/memory', '/forget', '/consolidate', '/sleep', '/words', '/probe'], true) && $this->memory !== null) {
            // spec: brief/members.md#контекст-по-месту-и-аудитории — memory is shown only in a private chat: to the owner
            //       theirs and the agent's, to a member the facts about themselves
            $own = in_array($command, ['/memory', '/forget'], true);
            if (!$member->isAgentOwner() && $own && $message->isPrivateChat) {
                $argument = substr($text, strlen($command));
                $this->reply($message, $command === '/memory' ? $this->memory->showOwn($member, $argument) : $this->memory->forgetOwn($member, $argument));
            } elseif (!$member->isAgentOwner() && !$own) {
                $this->reply($message, t(self::AGENT_OWNER_ONLY));
            } elseif (!$message->isPrivateChat) {
                $this->reply($message, t(self::MEMORY_PRIVATE));
            } else {
                $this->reply($message, match ($command) {
                    '/memory' => $this->memory->show(substr($text, strlen($command)), $message->messenger, $message->chatId),
                    '/consolidate', '/sleep' => $this->memory->consolidate(substr($text, strlen($command))),
                    '/words' => $this->memory->words(substr($text, strlen($command))),
                    '/probe' => $this->memory->probe(substr($text, strlen($command))),
                    default => $this->memory->forget(substr($text, strlen($command)), $member),
                });
            }
            return;
        }
        if ($command === '/secret' && $this->servers !== null) {
            // spec: brief/servers.md#как-сделано-хранилище-реестр-и-ssh — a secret goes to the vault and its message leaves the chat
            $argument = substr($text, strlen($command));
            // spec: brief/client-app.md#секрет-набранный-в-приложении — a removal is "- <name>" alone, as the copy reads it
            $carries = CommandSecrets::secretCarries($argument);
            if (!$member->role->may(Permission::Secrets)) {
                $this->reply($message, t(self::AGENT_OWNER_ONLY));
            } else {
                // spec: brief/servers.md#команда-секрета-по-контексту — in a chat of a project the command of the project
                //       comes first: a personal secret is not seen by the runs of the project
                $project = $this->projects?->activeName($message->messenger, $message->chatId, MessageMeta::topicKey($message));
                $plain = trim($argument) !== '' && preg_match('~^\s*[^\s:]{1,100}:~u', $argument) !== 1 && !str_starts_with(ltrim($argument), '-') && !str_starts_with(ltrim($argument), 'inherit');
                if (!$message->isPrivateChat) {
                    $this->reply($message, t(self::SECRET_PRIVATE) . ($project === null ? '' : "\n" . sprintf(t('secret.command.in_project'), $project, $project)));
                } else {
                    $saved = $this->servers->secret($member, $argument);
                    $name = preg_split('~\s+~', trim($argument))[0] ?? '';
                    $this->reply($message, $saved . ($project !== null && $plain && $carries ? "\n" . sprintf(t('secret.command.personal_in_project'), $project, $project, $name) : ''));
                }
            }
            if ($carries && !$this->deleteOnce($message)) {
                $this->reply($message, t('service.chat.ne_udalos_udalit_soobschenie_s'));
            }
            return;
        }
        if ($command === '/codex' && $this->codex !== null) {
            if (!$member->isAgentOwner()) {
                $this->reply($message, t(self::AGENT_OWNER_ONLY));
            } elseif (!$message->isPrivateChat) {
                $this->reply($message, t(self::SECRET_PRIVATE));
            } else {
                $this->reply($message, $this->codex->handle($message->chatId, substr($text, strlen($command))));
            }
            return;
        }
        if ($command === '/copilot' && $this->copilot !== null) {
            if (!$member->isAgentOwner()) {
                $this->reply($message, t(self::AGENT_OWNER_ONLY));
            } elseif (!$message->isPrivateChat) {
                $this->reply($message, t(self::SECRET_PRIVATE));
            } else {
                $this->reply($message, $this->copilot->handle($message->chatId, substr($text, strlen($command))));
            }
            return;
        }
        if ($command === '/kilo' && $this->kilo !== null) {
            if (!$member->isAgentOwner()) {
                $this->reply($message, t(self::AGENT_OWNER_ONLY));
            } elseif (!$message->isPrivateChat) {
                $this->reply($message, t(self::SECRET_PRIVATE));
            } else {
                $this->reply($message, $this->kilo->handle($message->chatId, substr($text, strlen($command))));
            }
            return;
        }
        if ($command === '/minimax' && $this->minimax !== null) {
            if (!$member->isAgentOwner()) {
                $this->reply($message, t(self::AGENT_OWNER_ONLY));
            } elseif (!$message->isPrivateChat) {
                $this->reply($message, t(self::SECRET_PRIVATE));
            } else {
                $this->reply($message, $this->minimax->handle($message->chatId, substr($text, strlen($command))));
            }
            return;
        }
        if ($command === '/grok' && $this->grok !== null) {
            if (!$member->isAgentOwner()) {
                $this->reply($message, t(self::AGENT_OWNER_ONLY));
            } elseif (!$message->isPrivateChat) {
                $this->reply($message, t(self::SECRET_PRIVATE));
            } else {
                $this->reply($message, $this->grok->handle($message->chatId, substr($text, strlen($command))));
            }
            return;
        }
        if ($command === '/claude' || str_starts_with($command, '/claude@')) {
            // the code of a sign-in is a secret: its message leaves the chat, and the command never reaches the history —
            // also where the module is not switched on, so a code sent there does not go to the model as text
            $argument = (preg_split('~\s~u', $text, 2) ?: [])[1] ?? '';
            if ($this->claude === null) {
                $this->reply($message, t('claude.module_off'));
            } elseif (!$member->isAgentOwner()) {
                $this->reply($message, t(self::AGENT_OWNER_ONLY));
            } elseif (!$message->isPrivateChat) {
                $this->reply($message, t(self::SECRET_PRIVATE));
            } else {
                $this->reply($message, $this->claude->handle($argument));
            }
            if (ClaudeCommands::carriesSecret($argument) && !$this->deleteOnce($message)) {
                $this->reply($message, t('service.chat.ne_udalos_udalit_soobschenie_s'));
            }
            return;
        }
        if ($this->kimi !== null && ($command === '/kimi' || str_starts_with($command, '/kimi@'))) {
            $argument = (preg_split('~\s~u', $text, 2) ?: [])[1] ?? '';
            $this->reply($message, $member->isAgentOwner() ? $this->kimi->handle($argument) : t(self::AGENT_OWNER_ONLY));
            return;
        }
        if ($command === '/gemini' || str_starts_with($command, '/gemini@')) {
            // spec: brief/models.md#команда-gemini — the key is a secret: its message leaves the chat and never
            // reaches the history or the model, also where the command is not set up
            $argument = (preg_split('~\s~u', $text, 2) ?: [])[1] ?? '';
            if ($this->gemini === null) {
                $this->reply($message, t('gemini.no_key'));
            } elseif (!$member->isAgentOwner()) {
                $this->reply($message, t(self::AGENT_OWNER_ONLY));
            } elseif (!$message->isPrivateChat) {
                $this->reply($message, t(self::SECRET_PRIVATE));
            } else {
                $this->reply($message, $this->gemini->handle($member, $argument));
            }
            if (GeminiCommands::carriesSecret($argument) && !$this->deleteOnce($message)) {
                $this->reply($message, t('service.chat.ne_udalos_udalit_soobschenie_s'));
            }
            return;
        }
        if ($command === '/antigravity' || str_starts_with($command, '/antigravity@')) {
            // spec: brief/models.md#google-по-подписке — the code of a sign-in is a secret: its message leaves the chat
            // and never reaches the history, also where the module is not switched on
            $argument = (preg_split('~\s~u', $text, 2) ?: [])[1] ?? '';
            if ($this->antigravity === null) {
                $this->reply($message, t('antigravity.module_off'));
            } elseif (!$member->isAgentOwner()) {
                $this->reply($message, t(self::AGENT_OWNER_ONLY));
            } elseif (!$message->isPrivateChat) {
                $this->reply($message, t(self::SECRET_PRIVATE));
            } else {
                $this->reply($message, $this->antigravity->handle($argument));
            }
            if (AntigravityCommands::carriesSecret($argument) && !$this->deleteOnce($message)) {
                $this->reply($message, t('service.chat.ne_udalos_udalit_soobschenie_s'));
            }
            return;
        }
        if ($command === '/export' && $this->export !== null) {
            // spec: brief/operations.md#экспорт-и-импорт-агента — the password goes in a private chat, and its message leaves the chat
            $argument = trim(substr($text, strlen($command)));
            if (!$member->isAgentOwner()) {
                $this->reply($message, t(self::AGENT_OWNER_ONLY));
            } elseif (!$message->isPrivateChat) {
                $this->reply($message, t(self::SECRET_PRIVATE));
            } else {
                $this->reply($message, $this->export->start($message->chatId, null, $argument));
            }
            if ($argument !== '' && !$this->deleteOnce($message)) {
                $this->reply($message, t('service.chat.ne_udalos_udalit_soobschenie_s'));
            }
            return;
        }
        if ($command === '/import' && $this->import !== null) {
            // spec: brief/operations.md#экспорт-и-импорт-агента — the archive comes with its password, and the message leaves the chat
            $argument = trim(substr($text, strlen($command)));
            $file = $message->attachments[0] ?? $message->repliedAttachments[0] ?? null;
            if (!$member->isAgentOwner()) {
                $this->reply($message, t(self::AGENT_OWNER_ONLY));
            } elseif (!$message->isPrivateChat) {
                $this->reply($message, t(self::SECRET_PRIVATE));
            } else {
                $this->reply($message, $this->import->start($message->chatId, $argument, $file, $member->id));
            }
            if (!in_array(strtolower($argument), \OpenCCK\App\Export\ImportCommands::WORDS, true) && !$this->deleteOnce($message)) {
                $this->reply($message, t('service.chat.ne_udalos_udalit_soobschenie_s'));
            }
            return;
        }
        if ($command === '/mirror' && $this->mirrorCommand !== null) {
            $this->reply($message, $this->mirrorCommand->run($member, $message, substr($text, strlen($command))));
            return;
        }
        if ($command === '/models' && $this->modelRoles !== null) {
            $this->reply($message, $member->isAgentOwner() ? $this->modelsCommand($this->modelRoles, $member, substr($text, strlen($command))) : t(self::AGENT_OWNER_ONLY));
            return;
        }
        if (in_array($command, ['/settings', '/set', '/restart'], true) && $this->settings !== null) {
            // spec: brief/operations.md#настройки-агента — settings by commands, without a model; a secret value leaves the chat
            $argument = substr($text, strlen($command));
            if (!$member->isAgentOwner()) {
                $this->reply($message, t(self::AGENT_OWNER_ONLY));
            } elseif ($command === '/set' && SettingsCommands::carriesSecret($argument) && !$message->isPrivateChat) {
                $this->reply($message, t(self::SECRET_PRIVATE));
            } else {
                $this->reply($message, match ($command) {
                    '/settings' => $this->settings->show($argument),
                    '/set' => $this->settings->set($member, $argument),
                    default => $this->settings->restart(),
                });
            }
            if ($command === '/set' && SettingsCommands::carriesSecret($argument) && !$this->deleteOnce($message)) {
                $this->reply($message, t('service.chat.ne_udalos_udalit_soobschenie_s_2'));
            }
            return;
        }
        if (in_array($command, ['/peer', '/peers'], true) && $this->peers !== null) {
            // spec: brief/network.md#подключения-агентов — tokens are shown once, so only in the private chat
            $this->reply($message, match (true) {
                !$member->isAgentOwner() => t(self::AGENT_OWNER_ONLY),
                !$message->isPrivateChat => t(self::SECRET_PRIVATE),
                default => $this->peers->handle($member, $command === '/peers' ? '' : substr($text, strlen($command))),
            });
            return;
        }
        if (in_array($command, ['/roles', '/role'], true) && $this->roles !== null) {
            // spec: brief/members.md#свои-роли — only the owner, only in the private chat
            $this->reply($message, match (true) {
                !$member->isAgentOwner() => t(self::AGENT_OWNER_ONLY),
                !$message->isPrivateChat => t(self::PRIVATE_ONLY),
                default => $this->roleCommand($this->roles, $command === '/roles' ? '' : substr($text, strlen($command))),
            });
            return;
        }
        if ($command === '/owner' && $this->agentOwnership !== null) {
            // spec: brief/members.md#несколько-пользователей — only the owner, only in the private chat, always by a card
            $answer = match (true) {
                !$member->isAgentOwner() => t(self::AGENT_OWNER_ONLY),
                !$message->isPrivateChat => t(self::PRIVATE_ONLY),
                default => $this->agentOwnership->ask($member, $message->chatId, trim(substr($text, strlen($command)))),
            };
            if ($answer !== null) {
                $this->reply($message, $answer);
            }
            return;
        }
        if ($command === '/proposals' && $this->improvements !== null) {
            // spec: brief/self-improvement.md#самоулучшение — a lost card is shown again
            if (!$member->isAgentOwner()) {
                $this->reply($message, t(self::AGENT_OWNER_ONLY));
            } elseif ($this->improvements->showOpen() === 0) {
                $this->reply($message, t('improve.none_open'));
            }
            return;
        }
        if ($command === '/prompt' && $this->prompt !== null) {
            // spec: brief/self-improvement.md#самоулучшение — versions of the notes and a rollback, the owner only
            $this->reply($message, $member->isAgentOwner() ? $this->prompt->handle(substr($text, strlen($command))) : t(self::AGENT_OWNER_ONLY));
            return;
        }
        if ($command === '/apikey' && $this->wsApiKeys !== null) {
            // spec: brief/operations.md#второй-мессенджер-websocket-api — a key is shown once, so only in the private chat
            $this->reply($message, match (true) {
                !$member->isAgentOwner() => t(self::AGENT_OWNER_ONLY),
                !$message->isPrivateChat => t(self::SECRET_PRIVATE),
                default => $this->wsApiKeys->handle(substr($text, strlen($command))),
            });
            return;
        }
        if ($command === '/doctor' && $this->doctor !== null) {
            $this->reply($message, $member->isAgentOwner() ? Doctor::render($this->doctor->run()) : t(self::AGENT_OWNER_ONLY));
            return;
        }
        if ($command === '/daemons' && $this->daemonCommands !== null) {
            // spec: brief/agent-loop.md#службы-песочницы — each sees and manages the daemons of their contexts
            $this->reply($message, $this->daemonCommands->handle($member, substr($text, strlen($command))));
            return;
        }
        if (in_array($command, ['/jobs', '/hook'], true) && $this->jobs !== null) {
            $this->reply($message, match (true) {
                !$member->isAgentOwner() => t(self::AGENT_OWNER_ONLY),
                $command === '/jobs' => $this->jobs->jobs(),
                default => $this->jobs->hook(substr($text, strlen($command))),
            });
            return;
        }
        if ($command === '/mcp' && $this->mcp !== null) {
            // spec: brief/members.md#свои-роли — MCP servers are managed by whoever has the permission mcp
            $this->reply($message, $member->role->may(Permission::Mcp) ? $this->mcp->handle(substr($text, strlen($command)), $member) : t(self::AGENT_OWNER_ONLY));
            return;
        }
        if (in_array($command, ['/skills', '/skill'], true) && $this->skills !== null) {
            $this->reply($message, !$member->isAgentOwner() ? t(self::AGENT_OWNER_ONLY) : ($command === '/skills' ? $this->skills->list($member, $message) : $this->skills->skill($member, $message, substr($text, strlen($command)))));
            return;
        }
        if ($command === '/secrets' && $this->servers !== null) {
            $this->reply($message, $member->role->may(Permission::Secrets) && $message->isPrivateChat ? $this->servers->secrets($member, substr($text, strlen($command))) : t(self::SECRET_PRIVATE));
            return;
        }
        if (in_array($command, ['/servers', '/server', '/audit'], true) && $this->servers !== null) {
            $this->reply($message, match (true) {
                !$member->isAgentOwner() => t(self::AGENT_OWNER_ONLY),
                $command === '/servers' => $this->servers->servers(),
                $command === '/server' => $this->servers->server(substr($text, strlen($command))),
                default => $this->servers->audit(),
            });
            return;
        }
        // spec: brief/connections.md#права-и-принадлежность — machines are handled by whoever may connect them
        if (in_array($command, ['/machine', '/machines'], true) && $this->machines !== null) {
            $this->reply($message, $member->role->may(Permission::Machines) ? $this->machines->handle($member, substr($text, strlen($command))) : t(self::AGENT_OWNER_ONLY));
            return;
        }
        // spec: brief/servers.md#ключи-ssh-в-песочнице — one's own key goes into ~/.ssh past the model; the file leaves the chat
        if ($command === '/sshkey' && $this->sshKeys !== null) {
            $words = preg_split('~\s+~', trim(substr($text, strlen($command)))) ?: [];
            $file = $message->attachments[0] ?? $message->repliedAttachments[0] ?? null;
            if (!$message->isPrivateChat) {
                $this->reply($message, t('sshkey.private_only'));
            } elseif (strtolower($words[0] ?? '') !== 'add') {
                $this->reply($message, t('sshkey.usage'));
            } else {
                $this->reply($message, $this->sshKeys->add($member, $words[1] ?? '', $file));
            }
            if ($file !== null && !$this->deleteOnce($message)) {
                $this->reply($message, t('service.chat.ne_udalos_udalit_soobschenie_s'));
            }
            return;
        }
        // spec: brief/members.md#экспорт-и-импорт-проекта — a project moves as a sealed file; its password leaves the chat
        $sub = strtolower(explode(' ', trim(substr($text, strlen($command))), 2)[0]);
        if ($command === '/project' && in_array($sub, ['export', 'import'], true) && $this->projectArchives !== null) {
            $argument = trim(substr(trim(substr($text, strlen($command))), strlen($sub)));
            if (!$message->isPrivateChat) {
                $this->reply($message, t(self::SECRET_PRIVATE));
            } elseif ($sub === 'export') {
                $this->reply($message, $this->projectArchives->export($member, $message->chatId, $argument));
            } else {
                $this->reply($message, $this->projectArchives->import($member, $message->chatId, $argument, $message->attachments[0] ?? $message->repliedAttachments[0] ?? null));
            }
            if ($argument !== '' && !$this->deleteOnce($message)) {
                $this->reply($message, t('service.chat.ne_udalos_udalit_soobschenie_s'));
            }
            return;
        }
        if (in_array($command, ['/project', '/projects'], true) && $this->projects !== null) {
            if (!$member->isAgentOwner()) {
                $this->reply($message, t(self::AGENT_OWNER_ONLY));
            } else {
                $answer = $command === '/projects'
                    ? $this->projects->list($message->messenger, $message->chatId, MessageMeta::topicKey($message))
                    : $this->projects->project($message->messenger, $message->chatId, substr($text, strlen($command)), MessageMeta::topicKey($message));
                // spec: brief/members.md#удаление-проекта — null: the question about deleting went with its buttons
                if ($answer !== null) {
                    $this->reply($message, $answer);
                }
            }
            return;
        }
        if ($command === '/model' && $this->chatChoices !== null && $this->effortConversations !== null) {
            // spec: brief/models.md#команды-model-и-effort — the model of this chat: shown, chosen, or left to the roles
            $meta = $this->effortConversations->meta($this->effortConversations->openConversation($member->id, $message->messenger, $message->chatId, MessageMeta::topicKey($message)));
            $this->reply($message, $meta === null ? t('effort.no_context') : $this->chatChoices->modelCommand($member, $meta->messenger, $meta->chatId, $meta->threadId, substr($text, strlen($command))));
            return;
        }
        if ($command === '/effort' && $this->effort !== null && $this->effortConversations !== null) {
            // spec: brief/models.md#усилие-мышления — the effort of the roles in the context of this conversation
            $meta = $this->effortConversations->meta($this->effortConversations->openConversation($member->id, $message->messenger, $message->chatId, MessageMeta::topicKey($message)));
            $argument = substr($text, strlen($command));
            // spec: brief/models.md#команды-model-и-effort — a level alone or "auto" is the effort of the chat; without an
            //       argument the chat comes first, then the roles for who manages them
            $ofChat = $meta === null ? null : $this->chatChoices?->effortCommand($member, $meta->messenger, $meta->chatId, $meta->threadId, $argument);
            if ($meta === null) {
                $this->reply($message, t('effort.no_context'));
            } elseif ($ofChat === null) {
                $this->reply($message, $this->effort->handle($member, $meta, $argument));
            } else {
                $this->reply($message, trim($argument) === '' && $member->isAgentOwner() ? $ofChat . "\n\n" . $this->effort->handle($member, $meta, '') : $ofChat);
            }
            return;
        }
        if ($command === '/autocompact' && $this->chatCompaction !== null && $this->effortConversations !== null) {
            // spec: brief/agent-loop.md#точка-сжатия-чата — where the conversation of this chat is compacted: shown, set, left to the levels above
            $meta = $this->effortConversations->meta($this->effortConversations->openConversation($member->id, $message->messenger, $message->chatId, MessageMeta::topicKey($message)));
            $this->reply($message, $meta === null ? t('effort.no_context') : $this->chatCompaction->command($member, $meta, substr($text, strlen($command))));
            return;
        }
        if ($command === '/context' && $this->contexts !== null) {
            $answer = $message->isPrivateChat
                ? $this->contexts->command($member, $message->messenger, $message->chatId, substr($text, strlen($command)))
                : t('place.private_only');
            if ($answer !== null) {
                $this->reply($message, $answer);
            }
            return;
        }
        if ($command === '/diff' && $this->diff !== null) {
            $this->diff->handle($member, $message, substr($text, strlen($command)));
            return;
        }
        [$tree, $places, $sandboxLimits] = [$this->tree, $this->places, $this->sandboxLimits];
        if ($command === '/ls' && $tree !== null && $places !== null && $sandboxLimits !== null) {
            $limits = $sandboxLimits($member);
            $depth = max(1, min(3, (int) (trim(substr($text, strlen($command))) ?: 2)));
            $this->reply($message, $limits === null
                ? t('ls.no_sandbox')
                : $tree->show($member, $places->of($member, $message->messenger, $message->chatId, MessageMeta::topicKey($message)), $limits, $depth, new \Amp\TimeoutCancellation(90)));
            return;
        }
        if ($command === '/new') {
            $this->scheduler->stop($this->conversations->openConversation($member->id, $message->messenger, $message->chatId, MessageMeta::topicKey($message)));
            $this->conversations->close($message->messenger, $message->chatId, MessageMeta::topicKey($message));
            $this->chatCompaction?->renewed($message->messenger, $message->chatId, MessageMeta::topicKey($message));
            if ($this->renewed !== null) {
                ($this->renewed)($message->messenger, $message->chatId, MessageMeta::topicKey($message));
            }
            $this->reply($message, t(self::NEW_CONVERSATION));
            return;
        }

        $message = $this->withoutSecrets($member, $wrapped ?? $message);
        // spec: brief/memory.md#как-сделано-области-и-факты — facts are looked up by what the member wrote: not by what
        //      their files said, not by the message they answer (the header below quotes it), not by a forwarded text
        $own = $own !== null ? SecretMasker::mask($own) : (MessageMeta::forwarded($message) ? '' : $message->text);
        $said ??= $message->text;
        $files = '';
        // spec: brief/channels.md#напоминание-о-переданном — taken only by a message that goes to the agent: a command is not one
        $reminder = $message->isPrivateChat ? $this->reminders?->for($member, $message) : null;
        if ($message->isPrivateChat) {
            // spec: brief/channels.md#разговор-группы — the agent sees what a message answers
            $header = MessageMeta::header($message, $this->botId, run: $this->runOfReply($message));
            if ($header !== '') {
                $message = self::withText($message, $header . "\n" . $message->text);
            }
            if ($reminder !== null) {
                $message = self::withText($message, $reminder['block'] . "\n\n" . $message->text);
            }
        }
        $conversationId = $this->conversations->openConversation($member->id, $message->messenger, $message->chatId, MessageMeta::topicKey($message));
        $outside = $reminder['outside'] ?? null;
        if (!$message->isPrivateChat && ($original->forwarded || $original->fromBot || $this->quotesOutsider($original))) {
            // spec: brief/agent-loop.md#чужое-сообщение-в-группе — it marks the run that takes it, a run under way too
            $outside = \OpenCCK\Domain\Agent\ContextOrigins::OUTSIDER;
        }
        if (($original->attachments !== [] || $original->repliedAttachments !== []) && $intake !== null && $policies !== null) {
            // the spend of the media models is counted on the conversation
            $taken = $intake->intake($member, $this->inContext($member, $policies->forMember($member), $message), $original, new \Amp\TimeoutCancellation(180), $conversationId);
            $outside = implode(', ', array_filter([$outside, $taken->outside ? 'attachments' : null])) ?: null;
            $files = $taken->text;
            if ($taken->transcripts !== [] && $this->transcripts !== null) {
                // what the chat shows must not keep the run from starting
                try {
                    ($this->transcripts)($original, $taken->transcripts);
                } catch (\Throwable $e) {
                    $this->logger->error('Transcripts not shown', ['chat' => $original->chatId, 'error' => $e->getMessage()]);
                }
            }
            $message = self::withText($message, trim($message->text . "\n\n" . $taken->text));
            // the member's own voice is their words: it counts with the text
            $own = $taken->outside ? $own : trim($own . "\n\n" . $taken->text);
        }
        $this->scheduler->submit($member, $message, $conversationId, $silenceAllowed, $outside, $own, words: \OpenCCK\App\Agent\MemberWords::said($message, $said, $files, $this->botId, $this->runOfReply($message)), explicit: $explicit);
    }

    /**
     * A secret pasted into an ordinary message: the message leaves the chat, its text is kept in the vault (in a private
     * chat), and the agent gets the text with the secret masked and the name it is kept under.
     *
     * spec: brief/servers.md#как-сделано-хранилище-реестр-и-ssh — a secret that appeared in Telegram is deleted by the bot and kept in the vault
     */
    private function withoutSecrets(Member $member, IncomingMessage $message): IncomingMessage {
        if (!SecretMasker::carriesSecret($message->text) || $this->servers === null) {
            return $message;
        }
        $masked = SecretMasker::mask($message->text);
        if ($masked === $message->text) {
            return $message;
        }
        $name = $message->isPrivateChat && $member->role->may(Permission::Secrets) ? $this->servers->stash($member, $message->text, $message->messageId) : null;
        $deleted = $this->deleteOnce($message);
        $this->reply($message, sprintf(
            t('service.chat.v_soobschenii_byl_sekret'),
            $deleted ? t('service.chat.ya_udalil_soobschenie_iz_chata') : t('service.chat.udalit_soobschenie_ne_udalos_udalite'),
            $name === null ? t('service.chat.sohranit_sekret_mozhno_tolko_v') : sprintf(t('service.chat.tekst_sohranen_v_hranilische_kak'), $name),
        ));
        $note = $name === null ? '' : sprintf(t('service.chat.soobschenie_soderzhalo_sekret_ono_udalen'), $name);
        return self::withText($message, $masked . $note);
    }

    /**
     * Deletes the message from the chat once: several commands of one message that carried secrets delete it together.
     */
    private function deleteOnce(IncomingMessage $message): bool {
        $key = $message->chatId . ':' . $message->messageId;
        if (isset($this->gone[$key])) {
            return true;
        }
        $deleted = $this->messenger->delete($message->chatId, $message->messageId);
        if ($deleted) {
            $this->gone[$key] = true;
        }
        return $deleted;
    }

    /** The same message with another text; everything else, the files included, stays. */
    private static function withText(IncomingMessage $message, string $text): IncomingMessage {
        return MessageCopy::withText($message, $text);
    }

    /** spec: brief/operations.md#команды-и-отчёты-владельца-агента — reports for the owner; a long one goes as a file */
    private function report(\OpenCCK\Domain\Entity\Member $member, string $command, string $argument, IncomingMessage $message): void {
        // spec: brief/members.md#свои-роли — reports are a permission of a role too
        if ((!$member->isAgentOwner() && !$member->role->may(\OpenCCK\Domain\Entity\Permission::Reports)) || $this->reports === null) {
            $this->reply($message, t(self::AGENT_OWNER_ONLY));
            return;
        }
        // spec: brief/members.md#контекст-по-месту-и-аудитории — a group hears what is said; reports are for the owner alone
        if (!$message->isPrivateChat) {
            $this->reply($message, t(self::PRIVATE_ONLY));
            return;
        }
        $words = preg_split('/\s+/', trim($argument)) ?: [];
        // spec: brief/operations.md#команды-и-отчёты-владельца-агента — /trace <run> <step>: the step's prompt and answer as a file
        if ($command === '/trace' && count($words) === 2 && ctype_digit($words[0]) && ctype_digit($words[1])) {
            $run = (int) $words[0];
            $visible = $member->isAgentOwner() || $this->runVisible === null || ($this->runVisible)($run, $member);
            $payload = $visible ? $this->reports->payload($run, (int) $words[1]) : null;
            if ($payload !== null && $payload['json'] !== null) {
                $this->messenger->sendFile($message->chatId, sprintf('trace-%d-%d.json', $run, (int) $words[1]), $payload['json'], t('service.chat.otchet_tselikom'), MessageMeta::topicKey($message) ?: null);
                return;
            }
            $this->reply($message, $payload['note'] ?? \Mercurius\I18n\t(RunReports::NO_RUN));
            return;
        }
        $text = match ($command) {
            '/usage' => $this->usage($argument),
            '/runs' => $this->reports->runs(
                isset($words[0]) && ctype_digit($words[0]) ? (int) $words[0] : 10,
                isset($words[0]) && !ctype_digit($words[0]) ? $words[0] : ($words[1] ?? null),
            ),
            '/delegation' => $this->reports->delegation(ctype_digit($argument) ? (int) $argument : 14),
            // the trace of a run in another one's private chat is the owner's to see
            default => ctype_digit($argument) && ($member->isAgentOwner() || $this->runVisible === null || ($this->runVisible)((int) $argument, $member)) ? $this->reports->trace((int) $argument) : null,
        } ?? \Mercurius\I18n\t(RunReports::NO_RUN);
        if (mb_strlen($text) > self::REPORT_LIMIT) {
            $this->messenger->sendFile($message->chatId, sprintf('%s-%s.txt', ltrim($command, '/'), $argument === '' ? 'report' : $argument), $text, t('service.chat.otchet_tselikom'), MessageMeta::topicKey($message) ?: null);
            return;
        }
        $this->reply($message, $text);
    }

    private function reply(IncomingMessage $message, string $text): void {
        $result = // spec: brief/channels.md#ответ-на-команду-в-теме — the answer goes to the topic of the command: the feed of the
        //       topic, which the client app shows, keeps it there
        $result = $this->messenger->send(new OutgoingMessage($message->chatId, $text, $message->messageId, threadId: MessageMeta::topicKey($message) ?: null));
        if (!$result->success) {
            $this->logger->warning('Reply was not delivered', ['kind' => $result->errorKind?->value]);
        }
    }
}
