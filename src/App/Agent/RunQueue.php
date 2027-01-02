<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent;

use Amp\DeferredCancellation;
use Amp\Future;
use Closure;
use DateTimeImmutable;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\OutgoingMessage;
use OpenCCK\App\Agent\Delegation\BackgroundDelegations;
use OpenCCK\App\Agent\Model\ModelRouter;
use OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper;
use OpenCCK\App\Agent\Trace\RunEvents;
use OpenCCK\App\Agent\Trace\NullRunEvents;
use OpenCCK\App\Machine\MachineLine;
use OpenCCK\App\Service\PolicyService;
use OpenCCK\App\Service\CorePrompt;
use OpenCCK\App\Skill\SkillLibrary;
use OpenCCK\Domain\Agent\ChangeNotice;
use OpenCCK\Domain\Agent\ConversationMeta;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\ModelRef;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Agent\MessageView;
use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Agent\RunStatus;
use OpenCCK\Domain\Agent\StopReason;
use OpenCCK\Domain\Agent\ToolCallStatus;
use OpenCCK\Domain\Entity\Permission;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\ConversationRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use OpenCCK\Domain\Repository\RunRepository;
use OpenCCK\Domain\Repository\TranscriptRepository;
use Mercurius\Memory\App\MemoryContext;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function Amp\async;
use function Amp\delay;

use function Mercurius\I18n\t;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;

/**
 * At most one active run per conversation, each in its own fiber outside the chat queue: the message handler only
 * hands the message over and returns, so /stop and later messages are never stuck behind a run. A message that
 * arrives during a run goes into it as a steering note; messages that come within a short window are merged.
 *
 * spec: brief/agent-loop.md#запуск-и-цикл — one active run per conversation, steering
 * spec: brief/agent-loop.md#устойчивость — resume after restart without repeating side effects
 * ref: references/hermes-agent/gateway/platforms/base.py@e96221fa:L3690-L3697 (_text_debounce_delay) — merge window
 *      0.35 s after the last message, at most 1 s after the first
 * ref: references/hermes-agent/gateway/run_busy.py@e96221fa:L200-L215 — a steering note left after the turn becomes
 *      the next turn instead of vanishing
 */
final class RunQueue {
    /** @var array<int, bool> conversation => its last message expects no answer */
    private array $silence = [];
    public const RESUMED = 'agent.run_scheduler.resumed';
    public const INTERRUPTED = 'agent.run_scheduler.interrupted';
    public const CRASHED = 'agent.run_scheduler.crashed';
    public const NOT_STARTED = 'agent.run_scheduler.not_started';

    /** @var array<int, true> conversations whose run was told to stop and is still finishing */
    private array $stopping = [];

    /** @var array<int, array{cancellation: DeferredCancellation, observer: MessengerRunObserver, future: Future<void>}> conversation id => running fiber */
    private array $active = [];
    /** @var array<int, array{notes: non-empty-list<array{note: \OpenCCK\Domain\Agent\SteeringNote, member: Member, message: IncomingMessage, told: bool}>, first: float, last: float, quiet: bool, outside: list<string>, future: Future<void>}> */
    private array $pending = [];
    /** @var array<int, MessengerRunObserver> the observer of each run that paused for the owner: its message is updated once decided */
    private array $waiting = [];
    /** seconds the recall of memory may take before a run starts without it */
    private const RECALL_SECONDS = 3.0;
    private ?ApprovalService $approvals = null;
    /** @var (Closure(string, string, string): list<string>)|null who spoke in a group chat or topic in the last day */
    private ?Closure $senders = null;
    /** @var list<ChatlessRuns> */
    private array $jobRuns = [];
    /** @var array<int, string|null> the forum topic of each conversation, from its last message */
    private array $threads = [];
    private ?BackgroundDelegations $background = null;
    private ?MemoryContext $memory = null;
    private ?ProjectContext $projects = null;
    private ?\OpenCCK\App\Improve\PromptNotes $notes = null;
    private string $instance = '';
    private ?SkillLibrary $skills = null;
    private ?ChangeNotices $changes = null;
    private ?ConversationAudience $audience = null;
    /** @var array<int, Future<void>> deliveries waiting for the conversation's run to end */
    private array $deliveries = [];
    private int $nextDelivery = 0;
    private bool $shuttingDown = false;
    /** Seconds between looks at a conversation whose run waits for the owner, when a delivery waits for it. */
    private const DELIVERY_POLL = 2.0;

    public function __construct(
        private readonly AgentLoop $loop,
        private readonly RunRepository $runs,
        private readonly TranscriptRepository $transcript,
        private readonly ConversationRepository $conversations,
        private readonly MemberRepository $members,
        private readonly PolicyService $policies,
        private readonly Messenger $messenger,
        private readonly string $model,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly float $debounce = 0.35,
        private readonly float $debounceCap = 1.0,
        /** talk nobody addressed to the agent (a free group) waits for this much silence… */
        private readonly float $quietDebounce = 8.0,
        /** …but not longer than this after its first message */
        private readonly float $quietCap = 30.0,
        /** seconds a run waits for the rest of a series of one person, from its first message */
        private readonly float $seriesWait = 8.0,
        private readonly float $editInterval = 1.5,
        private readonly ?ModelRouter $router = null,
        private readonly RunEvents $events = new NullRunEvents(),
        /** @var list<string>|(\Closure(): list<string>) providers known now, answering or not; empty — not checked */
        private readonly array|\Closure $providers = [],
        /** remembers which run wrote each message, so a reply names its run */
        private readonly ?\OpenCCK\Domain\Repository\RunMessageRepository $runMessages = null,
        /** obligations to deliver final answers */
        private readonly ?\OpenCCK\Domain\Repository\AnswerDeliveryRepository $answers = null,
    ) {
        $this->loop->useCap($this->capOf(...));
    }

    private ?ChoiceQuestions $questions = null;

    /** spec: brief/agent-loop.md#вопрос-с-вариантами — a text of the sender while a question of the run waits is its answer */
    public function useQuestions(ChoiceQuestions $questions): void {
        $this->questions = $questions;
    }

    private ?\OpenCCK\Domain\Repository\RunStepRepository $steps = null;

    /** spec: brief/client-app.md#подробности-шага — the steps of the chats of the client app are kept with what is behind them */
    public function useSteps(\OpenCCK\Domain\Repository\RunStepRepository $steps): void {
        $this->steps = $steps;
    }

    private ?\OpenCCK\App\Agent\Step\RunningSteps $running = null;

    /** spec: brief/client-app.md#подробности-шага — the steps that run now, for who watches a run that goes on */
    public function useRunning(\OpenCCK\App\Agent\Step\RunningSteps $running): void {
        $this->running = $running;
    }

    private ?\OpenCCK\App\Service\RunLinks $links = null;
    /** @var (Closure(): string)|null */
    private ?Closure $summary = null;

    /**
     * spec: brief/channels.md#сводка-хода — a line of what a run did under its answer in other messengers
     *
     * @param Closure(): string $summary when it is told (STEPS_SUMMARY): auto, always, off
     */
    public function useSummary(\OpenCCK\App\Service\RunLinks $links, Closure $summary): void {
        $this->links = $links;
        $this->summary = $summary;
    }

    private ?\OpenCCK\App\Job\MemberClock $times = null;
    /** @var (Closure(int): list<\OpenCCK\Domain\Agent\BackgroundCommand>)|null */
    private ?Closure $left = null;

    /** spec: brief/agent-loop.md#пульс-и-долг-статуса — the time in a chat is the time of its people */
    public function useTimes(\OpenCCK\App\Job\MemberClock $times): void {
        $this->times = $times;
    }

    /**
     * spec: brief/agent-loop.md#фоновые-команды
     *
     * @param Closure(int): list<\OpenCCK\Domain\Agent\BackgroundCommand> $pending the commands of a run that go on and will give a turn
     */
    public function usePending(Closure $pending): void {
        $this->left = $pending;
    }

    /** The clock of a turn: of the member in a chat only they read, of the agent in a chat of several people. */
    private function turnOf(ConversationMeta $meta, Member $member, ?\DateTimeImmutable $began): ?\OpenCCK\App\Agent\Step\TurnClock {
        if ($this->times === null) {
            return null;
        }
        $shared = \OpenCCK\App\Service\PlaceKind::shared($meta->chatId);
        return new \OpenCCK\App\Agent\Step\TurnClock($this->times->zone($shared ? null : $member->id), (float) ($began?->getTimestamp() ?? time()));
    }

    /** What a run that goes on did so far; null — nothing is kept, it is counted anew. */
    private function digestOf(Run $run): ?\OpenCCK\App\Agent\Step\RunDigest {
        try {
            return $this->steps === null ? null : \OpenCCK\App\Agent\Step\RunDigest::recalled($this->steps, $run->id);
        } catch (Throwable $e) {
            $this->logger->warning('The steps of a run were not recalled', ['run' => $run->id, 'error' => $e::class]);
            return null;
        }
    }

    public function useApprovals(ApprovalService $approvals): void {
        $this->approvals = $approvals;
    }

    /**
     * Who spoke in a group chat or topic in the last day: a run there gets no more rights than the weakest of them,
     * and someone who joins during a run narrows it before the model reads their words.
     *
     * spec: brief/channels.md#права-запуска-в-группе — in a group the rights of the weakest active member
     * @param Closure(string, string, string): list<string> $senders channel, chat, topic => user ids of the channel
     */
    public function useGroupSenders(Closure $senders): void {
        $this->senders = $senders;
    }

    /** @var (Closure(ConversationMeta, int, list<string>): ?\OpenCCK\App\Service\GroupTalkBlock)|null */
    private ?Closure $talk = null;

    /**
     * What a group said since the conversation was last shown it: goes before the message written into the conversation.
     *
     * spec: brief/channels.md#разговор-группы
     * @param Closure(ConversationMeta, int, list<string>): ?\OpenCCK\App\Service\GroupTalkBlock $talk the conversation,
     *        the last line it was shown, the messages being written
     */
    public function useGroupTalk(Closure $talk): void {
        $this->talk = $talk;
        $this->loop->useGroupTalk(fn(int $conversationId, array $messages): ?\OpenCCK\App\Service\GroupTalkBlock => $this->talkFor($this->conversations->meta($conversationId), $messages));
    }

    /** @param list<string> $messages */
    private function talkFor(?ConversationMeta $meta, array $messages): ?\OpenCCK\App\Service\GroupTalkBlock {
        if ($this->talk === null || $meta === null || !\OpenCCK\App\Service\PlaceKind::shared($meta->chatId)) {
            return null;
        }
        try {
            return ($this->talk)($meta, $this->conversations->talkSeen($meta->id), $messages);
        } catch (Throwable $e) {
            $this->logger->warning('The talk of the group was not read', ['conversation' => $meta->id, 'error' => $e::class]);
            return null;
        }
    }

    /**
     * The policy of a run in this conversation: the member's own, and in a group no more than that of anyone who
     * spoke there in the last day. Someone the channel knows but who is not an active member, and a visitor,
     * count as a visitor.
     */
    /** @var (\Closure(string, string, string): bool)|null */
    private ?\Closure $outsiders = null;

    /**
     * spec: brief/agent-loop.md#чужое-сообщение-в-группе
     *
     * @param \Closure(string, string, string): bool $outsiders whether a forwarded text or an answer of a bot came to a place
     *        in the last day: its messenger, chat and thread
     */
    public function useGroupOutsiders(\Closure $outsiders): void {
        $this->outsiders = $outsiders;
    }

    /**
     * Whether the words of somebody who is no active member may be in the context of a run of a shared chat: an author of the
     * last day or of what is shown with the message, a forwarded text, an answer of a bot, or the history of the
     * conversation. Members are not outside data, whoever of them began the run: they narrow its rights.
     *
     * spec: brief/agent-loop.md#чужое-сообщение-в-группе
     */
    private function outsidersSpoke(ConversationMeta $meta, ?\OpenCCK\App\Service\GroupTalkBlock $observed, int $conversationId): bool {
        if (!\OpenCCK\App\Service\PlaceKind::shared($meta->chatId)) {
            return false;
        }
        $senders = $this->senders;
        if ($senders === null || $observed?->outsider === true || ($this->outsiders !== null && ($this->outsiders)($meta->messenger, $meta->chatId, $meta->threadId))) {
            return true;
        }
        foreach ($senders($meta->messenger, $meta->chatId, $meta->threadId) as $userId) {
            if ($this->members->findByMessengerAccount($meta->messenger, $userId)?->status !== \OpenCCK\Domain\Entity\MemberStatus::Active) {
                return true;
            }
        }
        // the mark holds until /new: the words stay in the history longer than a day
        return in_array(\OpenCCK\Domain\Agent\ContextOrigins::OUTSIDER, $this->transcript->contextOrigins($conversationId, 0)->outside, true);
    }

    private ?\OpenCCK\App\Service\ProjectPolicy $projectPolicy = null;
    private ?\OpenCCK\App\Service\ConversationContexts $places = null;
    private ?\OpenCCK\App\Service\SandboxHolders $holders = null;

    /** spec: brief/agent-loop.md#папка-контекста — a run of a project works in the project's folder */
    public function useSandboxHolders(\OpenCCK\App\Service\SandboxHolders $holders): void {
        $this->holders = $holders;
    }
    /** @var array<int, string> conversation => the notice of a context lost, for the first line of the next answer */
    private array $placeNotices = [];

    /** spec: brief/members.md#контекст-беседы-в-личном-чате — a private conversation works in the context it was switched to */
    public function useConversationPlaces(\OpenCCK\App\Service\ConversationContexts $places): void {
        $this->places = $places;
    }

    /** @var (Closure(int): ?string)|null the role a conversation was opened in */
    private ?Closure $roleOf = null;

    /**
     * spec: brief/models.md#усилие-мышления — a run answers in the role its conversation was opened in
     *
     * @param Closure(int): ?string $roleOf
     */
    public function useRunRoles(Closure $roleOf): void {
        $this->roleOf = $roleOf;
    }

    /** The place of a conversation for this member; a context they lost is taken off and its notice kept for the answer. */
    private function placeOf(?ConversationMeta $meta, Member $member): \OpenCCK\App\Service\ConversationContext {
        if ($meta === null || $this->places === null) {
            return \OpenCCK\App\Service\ConversationContext::personal();
        }
        [$place, $notice] = $this->places->current($meta, $member);
        if ($notice !== null) {
            $this->placeNotices[$meta->id] = $notice;
        }
        return $place;
    }

    /** The first lines of an answer: the notice of a lost context, then the mark of the place. */
    private function markOf(ConversationMeta $meta, Member $member): string {
        $mark = $this->placeOf($this->conversations->meta($meta->id) ?? $meta, $member)->mark($meta->messenger);
        $notice = $this->placeNotices[$meta->id] ?? '';
        unset($this->placeNotices[$meta->id]);
        return trim($notice . "\n" . $mark);
    }

    /** spec: brief/members.md#политика-проекта — a run in a project's chat, topic or job works with the project's rights */
    public function useProjectPolicy(\OpenCCK\App\Service\ProjectPolicy $policies): void {
        $this->projectPolicy = $policies;
    }

    /** The policy a member's run in a conversation gets now: for a background delegation after a restart. */
    /** @param int|null $runId the run it goes on for: who narrowed it narrows this too */
    public function policyFor(int $conversationId, Member $member, ?int $runId = null): MemberPolicy {
        $policy = $this->policyIn($conversationId, $member);
        $cap = $runId === null ? null : $this->capOf($runId);
        return $cap === null ? $policy : $policy->narrowedBy($cap, agentOwnersRun: $member->isAgentOwner());
    }

    /**
     * The ceiling of a run after people with fewer rights joined it, by their rights now; null — nobody did. Who they
     * are is kept with the run, so a decision card or a restart does not give the rights back.
     *
     * ref: references/hermes-agent/gateway/run_busy.py@e96221fa:L160-L171 (_carry_over_event) — what is left of a turn keeps
     *      who said it; there a turn of several people has no author, here their rights are intersected
     * spec: brief/channels.md#права-запуска-в-группе
     */
    private function capOf(int $runId): ?MemberPolicy {
        $run = $this->runs->find($runId);
        if ($run === null || $run->narrowedBy === []) {
            return null;
        }
        $starter = $this->members->find($run->memberId);
        $cap = $starter === null ? $this->policies->visitor() : $this->policyIn($run->conversationId, $starter);
        foreach ($run->narrowedBy as $id) {
            $joined = $id === 0 ? null : $this->members->find($id);
            $cap = $joined === null || $joined->status !== \OpenCCK\Domain\Entity\MemberStatus::Active
                ? $cap->readOnlyCopy()->capTo($this->policies->visitor())
                : $cap->capTo($this->joinerCap($run->conversationId, $joined));
        }
        return $cap;
    }

    /** The project of the conversation's chat or topic, when project rights apply here. */
    private function projectAt(?ConversationMeta $meta): ?\OpenCCK\Domain\Project\Project {
        return $meta === null || $this->projectPolicy === null ? null : $this->projects?->active($meta->messenger, $meta->chatId, $meta->threadId);
    }

    private function policyIn(int $conversationId, Member $member): MemberPolicy {
        $policy = $this->policies->forMember($member);
        $meta = $this->conversations->meta($conversationId);
        // spec: brief/members.md#политика-проекта — in a project the project's rights, whoever of its members writes
        $project = $this->projectAt($meta);
        $inProject = $project === null ? null : $this->projectPolicy?->forRun($project, $member);
        $members = null;
        if ($inProject !== null) {
            $policy = $inProject;
            $members = $project;
        } elseif ($this->projectPolicy !== null) {
            // spec: brief/members.md#политика-проекта — who writes in a project manages it from any chat
            $policy = $this->projectPolicy->outside($member, $policy);
        }
        // spec: brief/skills-mcp.md#процессы-и-реестр-инструментов-по-контекстам — a chat of a project gets the project's
        //       connections, a private chat the member's own; a group without a project none
        // spec: brief/members.md#контекст-беседы-в-личном-чате — the shared context of the owners has their connections
        $inAgentOwnersContext = $members === null && $this->placeOf($meta, $member)->kind === \OpenCCK\App\Service\ConversationContext::GLOBAL;
        $policy = $policy->withMcpContext(match (true) {
            $members !== null => 'project:' . $members->id,
            $inAgentOwnersContext => \OpenCCK\App\Service\ConversationContext::GLOBAL,
            $meta !== null && !\OpenCCK\App\Service\PlaceKind::shared($meta->chatId) => 'member:' . $member->id,
            default => null,
        // spec: brief/agent-loop.md#папка-контекста — a project works in its own folder, by its own user
        }, open: true, holder: $members === null ? null : $this->holders?->forProject($members));
        $senders = $this->senders;
        if ($senders === null || $meta === null) {
            return $policy;
        }
        $messenger = $meta->messenger;
        $chatId = $meta->chatId;
        if (!\OpenCCK\App\Service\PlaceKind::shared($chatId)) {
            return $policy;
        }
        $visitor = null;
        $present = array_map(fn(string $userId): ?Member => $this->members->findByMessengerAccount($messenger, $userId), $senders($messenger, $chatId, $meta->threadId));
        // spec: brief/agent-loop.md#происхождение-контекста — the words of someone who wrote last week are still in the history
        $written = array_map(fn(int $id): ?Member => $id === 0 ? null : $this->members->find($id), $this->origins($conversationId)->members ?? []);
        foreach ([...$present, ...$written] as $sender) {
            if ($sender !== null && $sender->id === $member->id) {
                continue;
            }
            // a member of the project does not narrow its rights: the owner of the project set them; anyone else does
            if ($members !== null && $sender !== null && $sender->status === \OpenCCK\Domain\Entity\MemberStatus::Active && $this->projectPolicy?->forRun($members, $sender) !== null) {
                continue;
            }
            if ($sender === null || $sender->status !== \OpenCCK\Domain\Entity\MemberStatus::Active) {
                $visitor ??= $this->policies->visitor();
                $policy = $policy->narrowedBy($visitor, agentOwnersRun: $member->isAgentOwner());
                continue;
            }
            $policy = $policy->narrowedBy($this->policies->forMember($sender), agentOwnersRun: $member->isAgentOwner());
        }
        return $policy;
    }

    /** Where the context of the conversation came from; null — its history is not pinned, and the last day decides. */
    private function origins(int $conversationId): ?\OpenCCK\Domain\Agent\ContextOrigins {
        $compaction = $this->conversations->compaction($conversationId);
        if ($compaction->historyStart === null) {
            return null;
        }
        // a summary tells of everything since the conversation was opened
        return $this->transcript->contextOrigins($conversationId, $compaction->summary !== null ? 0 : $compaction->historyStart);
    }

    /**
     * Whose words the message of a run in a group may hold: the observed talk is shown with it.
     *
     * @param list<int> $narrowedBy
     * @return list<int>
     */
    private function authors(ConversationMeta $meta, Member $member, array $narrowedBy): array {
        $spoke = $this->senders === null || !\OpenCCK\App\Service\PlaceKind::shared($meta->chatId) ? [] : ($this->senders)($meta->messenger, $meta->chatId, $meta->threadId);
        $ids = array_map(fn(string $userId): int => $this->members->findByMessengerAccount($meta->messenger, $userId)->id ?? 0, $spoke);
        return array_values(array_diff(array_unique([...$narrowedBy, ...$ids]), [$member->id]));
    }

    /** What someone who joins a run brings: the project's rights for its member, their own otherwise. */
    private function joinerCap(int $conversationId, Member $member): MemberPolicy {
        $project = $this->projectAt($this->conversations->meta($conversationId));
        $inProject = $project === null ? null : $this->projectPolicy?->forRun($project, $member);
        return $inProject ?? $this->policies->forMember($member);
    }

    /** Runs of scheduled jobs go on through the job scheduler. */
    public function useChatlessRuns(ChatlessRuns $jobs): void {
        $this->jobRuns[] = $jobs;
    }

    private function jobRunsOf(Run $run): ?ChatlessRuns {
        foreach ($this->jobRuns as $agentOwner) {
            if ($agentOwner->owns($run)) {
                return $agentOwner;
            }
        }
        return null;
    }

    public function useBackground(BackgroundDelegations $background): void {
        $this->background = $background;
    }

    private ?\OpenCCK\App\Agent\Sandbox\BackgroundCommands $commands = null;

    /** spec: brief/agent-loop.md#фоновые-команды */
    public function useCommands(\OpenCCK\App\Agent\Sandbox\BackgroundCommands $commands): void {
        $this->commands = $commands;
        $commands->useQueue($this);
    }

    /**
     * The person who began the turn that goes in a conversation or waits there for a decision; null — no turn of a person:
     * nothing goes, or what goes is a job, a question of a peer, a run being stopped.
     *
     * spec: brief/channels.md#сообщение-во-время-своего-запуска
     */
    public function beginnerOf(int $conversationId): ?int {
        $run = isset($this->stopping[$conversationId]) ? null : $this->runs->active($conversationId);
        if ($run === null || $this->chatless($run)) {
            return null;
        }
        return $this->members->find($run->memberId)?->isAgent() === false ? $run->memberId : null;
    }

    /** @var (\Closure(IncomingMessage): bool)|null */
    private ?\Closure $arrivals = null;

    /**
     * spec: brief/agent-loop.md#серия-сообщений
     *
     * @param \Closure(IncomingMessage): bool $more whether more of the person who wrote this message is on its way
     */
    public function useArrivals(\Closure $more): void {
        $this->arrivals = $more;
    }

    /** Whether a run answers nobody's chat: a subagent, a job, a task of a peer. */
    public function chatless(Run $run): bool {
        return $run->parentRunId !== null || $this->jobRunsOf($run) !== null;
    }

    /**
     * A message from the agent itself (a background delegation's report) becomes the first message of a new run, once
     * the conversation is free — not a steering note: a note can be dropped by /stop, and in a group the running run
     * may be another member's. The callback gets the run only after the text is saved in it; a restart before
     * that leaves the message undelivered, to be delivered again.
     *
     * spec: brief/orchestration.md#часть-3--фоновое-делегирование — delivery
     *
     * @param \Closure(int): void $onDelivered gets the run the text started
     */
    /**
     * Outside data came to a conversation outside a run (the answer of a peer): the run now going, or the next
     * one, is marked — no saved grant applies in it.
     *
     * spec: brief/agent-loop.md#запуск-начатый-внешними-данными
     */
    public function taint(int $conversationId, string $source): void {
        $run = $this->runs->active($conversationId);
        if ($run !== null) {
            $this->runs->markOutside($run->id, $source);
            return;
        }
        $this->conversations->taint($conversationId, $source);
    }

    /**
     * @param \Closure(int): void $onDelivered
     * @param string|null $outside where the text came from when it is not the agent's own (a subagent's report)
     * @param list<int> $narrowedBy who narrowed the run the text comes from: the run that takes it has no more rights
     * @param (\Closure(int): void)|null $onJoined the text may join a run of this member under way, as a note of the agent
     *        itself; gets that run
     */
    public function deliver(Member $member, int $conversationId, string $text, \Closure $onDelivered, ?string $outside = null, array $narrowedBy = [], ?\Closure $onJoined = null): void {
        $this->deliverRun($member, $conversationId, $text, $onDelivered, $outside, null, $narrowedBy, $onJoined);
    }

    /**
     * A question of an agent of the network in a place: a run of its own once the place is free — never a steering
     * note in the run of someone else going there, never merged with the messages of people within the debounce. Its
     * words are the agent's, data from outside: the run is marked and no facts are looked up by them.
     *
     * spec: brief/network.md#сообщения-агента-в-места — a question is a run of its own
     */
    public function submitApart(Member $member, IncomingMessage $message, int $conversationId, ?string $outside = null): void {
        $this->deliverRun($member, $conversationId, trim($message->text), static function (int $runId): void {}, $outside, $message);
    }

    /**
     * A note of the agent itself into a run of this member under way; null — there is none.
     *
     * @param list<int> $narrowedBy
     */
    private function join(Member $member, int $conversationId, string $text, ?string $outside, array $narrowedBy): ?int {
        $run = isset($this->stopping[$conversationId]) ? null : $this->runs->active($conversationId);
        if ($run === null || $run->memberId !== $member->id) {
            return null;
        }
        // before the note: the model may take it at once
        if ($outside !== null) {
            $this->runs->markOutside($run->id, $outside);
        }
        foreach ($narrowedBy as $id) {
            $this->runs->narrow($run->id, $id);
        }
        $this->transcript->inbox($run->id, new \OpenCCK\Domain\Agent\SteeringNote($text, null, \OpenCCK\Domain\Agent\SteeringNoteKind::System, $member->id, $outside, '', ''));
        return $run->id;
    }

    /**
     * @param \Closure(int): void $onDelivered
     * @param list<int> $narrowedBy
     * @param (\Closure(int): void)|null $onJoined
     */
    private function deliverRun(Member $member, int $conversationId, string $text, \Closure $onDelivered, ?string $outside, ?IncomingMessage $message, array $narrowedBy = [], ?\Closure $onJoined = null): void {
        $id = $this->nextDelivery++;
        $this->deliveries[$id] = async(function () use ($id, $member, $conversationId, $text, $onDelivered, $outside, $message, $narrowedBy, $onJoined): void {
            try {
                while (!$this->shuttingDown) {
                    $joined = $onJoined === null ? null : $this->join($member, $conversationId, $text, $outside, $narrowedBy);
                    if ($onJoined !== null && $joined !== null) {
                        $onJoined($joined);
                        return;
                    }
                    if (isset($this->active[$conversationId])) {
                        $this->active[$conversationId]['future']->await();
                        continue;
                    }
                    if (isset($this->pending[$conversationId])) {
                        $this->pending[$conversationId]['future']->await();
                        continue;
                    }
                    if ($this->runs->active($conversationId) !== null) {
                        // A run waiting for the owner's decision: its fiber is gone, so look again a bit later.
                        delay(self::DELIVERY_POLL);
                        continue;
                    }
                    // spec: brief/orchestration.md#часть-3--фоновое-делегирование — /new is a clean start: a report that finished
                    //       before it does not bring the old conversation back
                    if (!$this->conversations->isOpen($conversationId)) {
                        $this->logger->info('Delivery dropped: the conversation was closed', ['conversation' => $conversationId]);
                        return;
                    }
                    if ($message !== null) {
                        // a question is asked: the answer goes to the topic it came from and is never silent
                        $this->threads[$conversationId] = $message->threadId;
                        $this->silence[$conversationId] = false;
                        $this->audience()->remember($conversationId, $message->isPrivateChat);
                    }
                    // A delivered report is the agent's own text, often quoting the web: no recall on it.
                    $runId = $this->start($member, $conversationId, $text, $message?->messageId, mayJoin: false, recall: false, outside: $outside === null ? [] : explode(', ', $outside), narrowedBy: $narrowedBy, kind: $message === null ? MessageView::SYSTEM : MessageView::ASSIGNMENT);
                    if ($runId !== null) {
                        $onDelivered($runId);
                        return;
                    }
                }
            } catch (Throwable $e) {
                $this->logger->error('Could not deliver a message', ['conversation' => $conversationId, 'error' => $e::class]);
            } finally {
                unset($this->deliveries[$id]);
            }
        });
    }

    /** Hands a message over and returns at once. */
    /** @param bool $silenceAllowed nobody asked the agent (a free group): it may answer [SILENT] */
    /**
     * @param string|null $outside where the data from outside in the message came from (files, someone's answer): the
     *        run that takes it is marked; null — the message is the member's own words
     * @param string|null $own the member's own words in the message, which facts of memory are looked up by; null —
     *        the whole text when nothing came from outside, none when it did (someone's answer)
     * @param Member|null $author who wrote it when it is not the member it is handed over for (someone's answer)
     * @param string|null $words what the member said, as the conversation keeps it (MemberWords::said); null — the
     *        whole text when nothing came from outside, nobody's words in someone's answer
     * @param bool $explicit the message is for the agent by itself: a private chat, a mention, a reply to it
     */
    public function submit(Member $member, IncomingMessage $message, int $conversationId, bool $silenceAllowed = false, ?string $outside = null, ?string $own = null, ?Member $author = null, ?string $words = null, bool $explicit = true): void {
        // spec: brief/channels.md#форум-темы--проекты — the answer goes to the forum topic the message came from
        $this->threads[$conversationId] = $message->threadId;
        $text = trim($message->text);
        // spec: brief/memory.md#как-сделано-области-и-факты — facts are looked up by the member's own words: what a
        //      file said or someone else's answer brings facts of words nobody of the conversation wrote
        $own = trim($own ?? ($outside === null ? $text : ''));
        $note = new \OpenCCK\Domain\Agent\SteeringNote($text, $message->messageId, $author === null ? \OpenCCK\Domain\Agent\SteeringNoteKind::Member : \OpenCCK\Domain\Agent\SteeringNoteKind::Outside, ($author ?? $member)->id, $outside, $own, $author !== null ? '' : $words ?? ($outside === null ? $text : null));
        $this->audience()->remember($conversationId, $message->isPrivateChat);
        // A run being stopped takes no more steering: the message waits and starts the next run.
        $run = isset($this->stopping[$conversationId]) ? null : $this->runs->active($conversationId);
        // the batch, and the run under way, may stay silent only if nobody in it asked the agent
        $joins = $run !== null || isset($this->pending[$conversationId]);
        $this->silence[$conversationId] = $joins ? ($this->silence[$conversationId] ?? false) && $silenceAllowed : $silenceAllowed;
        if ($run !== null && !$silenceAllowed) {
            ($this->active[$conversationId]['observer'] ?? null)?->expectAnswer();
        }
        // spec: brief/agent-loop.md#вопрос-с-вариантами — the sender answers a question of the run in text: the run takes
        //      the answer from the waiting call, the text is no steering note
        if ($run !== null && $this->questions?->heard($conversationId, $member, $text) === true) {
            return;
        }
        // spec: brief/agent-loop.md#приостановленный-вызов-и-исход — a text from the owner while the run waits is a denial with that reason
        //       — said to the agent itself: a word of a group the agent only overhears decides nothing
        if ($run !== null && $explicit && $run->status === RunStatus::WaitingApproval && $member->isAgentOwner() && $this->approvals?->denyPending($run->id, $text, t('agent.run_scheduler.otkazano_vladelets_otvetil_tekstom'), $member->id) === true) {
            $this->resumeRun($run->id, byText: true);
            return;
        }
        if ($run !== null) {
            // spec: brief/channels.md#права-запуска-в-группе — someone who joins a run narrows it when the model is given
            //      their words (AgentLoop::deliverInbox); a call already decided on before that is not taken back
            if ($outside !== null) {
                // spec: brief/internet.md#безопасность — files are data from outside: no saved grant in this run from now on
                $this->runs->markOutside($run->id, $outside);
            }
            // told before the note is written: the model may take it at once, and that is told after
            $this->tellNotes($conversationId, [$message->messageId], true);
            $this->transcript->inbox($run->id, $note);
            return;
        }
        // the run is being stopped: the message waits for it to end, which may take a while
        $told = isset($this->active[$conversationId]);
        if ($told) {
            $this->tellNotes($conversationId, [$message->messageId], true);
        }
        $now = microtime(true);
        if (isset($this->pending[$conversationId])) {
            $this->pending[$conversationId]['notes'][] = ['note' => $note, 'member' => $member, 'message' => $message, 'told' => $told];
            $this->pending[$conversationId]['last'] = $now;
            $this->pending[$conversationId]['outside'] = $outside === null ? $this->pending[$conversationId]['outside'] : [...$this->pending[$conversationId]['outside'], $outside];
            // someone asked: the batch no longer waits for the group to fall silent
            $this->pending[$conversationId]['quiet'] = $this->pending[$conversationId]['quiet'] && $silenceAllowed;
            return;
        }
        $this->pending[$conversationId] = [
            'notes' => [['note' => $note, 'member' => $member, 'message' => $message, 'told' => $told]],
            'first' => $now,
            'last' => $now,
            'quiet' => $silenceAllowed,
            'outside' => $outside === null ? [] : [$outside],
            'future' => async($this->startAfterDebounce(...), $conversationId),
        ];
    }

    /** @var (\Closure(int, list<string>, bool, bool): void)|null */
    private ?\Closure $notesTold = null;

    /**
     * Who is told that messages of a conversation wait for the model (true) or wait no more (false); the second flag —
     * the model got them, so they come after all it has done; false — a stop dropped them.
     *
     * spec: brief/agent-loop.md#отзыв-дописки
     *
     * @param \Closure(int, list<string>, bool, bool): void $told
     */
    public function onNotes(\Closure $told): void {
        $this->notesTold = $told;
    }

    /** @param list<string> $messageIds */
    private function tellNotes(int $conversationId, array $messageIds, bool $waiting, bool $got = false): void {
        if ($messageIds !== [] && $this->notesTold !== null) {
            ($this->notesTold)($conversationId, $messageIds, $waiting, $got);
        }
    }

    /**
     * Takes back a message the model has not got: from the batch of a run not started yet, or from the notes of the run
     * under way. What the message changed in the rights of the run (data from outside, the narrower ceiling of who
     * joined) stays. False — the model has it, or there is no such message.
     *
     * spec: brief/agent-loop.md#отзыв-дописки
     */
    public function withdraw(int $conversationId, string $messageId): bool {
        foreach ($this->pending[$conversationId]['notes'] ?? [] as $i => $note) {
            if ($note['message']->messageId === $messageId) {
                $left = array_values(array_diff_key($this->pending[$conversationId]['notes'], [$i => true]));
                if ($left === []) {
                    unset($this->pending[$conversationId]);
                } else {
                    $this->pending[$conversationId]['notes'] = $left;
                }
                return true;
            }
        }
        $run = $this->runs->active($conversationId);
        return $run !== null && $this->transcript->withdrawNote($run->id, $messageId);
    }

    /** @return list<string> the messages of the conversation that wait for the model, in order */
    public function waitingNotes(int $conversationId): array {
        $run = $this->runs->active($conversationId);
        $batch = isset($this->active[$conversationId]) ? $this->pending[$conversationId]['notes'] ?? [] : [];
        return [
            ...($run === null ? [] : $this->transcript->waitingNotes($run->id)),
            ...array_map(static fn(array $note): string => $note['message']->messageId, $batch),
        ];
    }

    /** Stops the conversation's run and its background delegations; false when nothing runs. */
    public function stop(int $conversationId): bool {
        $background = $this->background?->stop($conversationId) ?? false;
        $commands = $this->commands?->stopOf($conversationId) ?? false;
        return $this->stopRun($conversationId) || $background || $commands;
    }

    /**
     * Whether anything of the conversation is under way: a message waits for its run, a run works or waits for an
     * approval, a background delegation works. The conversation may change whose it is only when nothing is.
     *
     * spec: brief/client-app.md#личный-чат-становится-общим
     */
    public function busy(int $conversationId): bool {
        return isset($this->pending[$conversationId]) || isset($this->active[$conversationId])
            || $this->runs->active($conversationId) !== null || ($this->background?->runs($conversationId) ?? false) || ($this->commands?->runs($conversationId) ?? false);
    }

    /**
     * The conversations a turn goes in, waits its start or waits for a decision.
     *
     * @return list<int>
     */
    public function busyConversations(): array {
        $waiting = array_map(static fn(Run $r): int => $r->conversationId, $this->runs->waitingApproval());
        return array_values(array_unique([...array_keys($this->pending), ...array_keys($this->active), ...$waiting]));
    }

    private function stopRun(int $conversationId): bool {
        if (isset($this->pending[$conversationId])) {
            $this->pending[$conversationId]['future']->ignore();
            unset($this->pending[$conversationId]);
            return true;
        }
        if (isset($this->active[$conversationId])) {
            $this->stopping[$conversationId] = true;
            $this->active[$conversationId]['cancellation']->cancel();
            return true;
        }
        $run = $this->runs->active($conversationId);
        return $run !== null && $run->status === RunStatus::WaitingApproval && $this->stopWaiting($run);
    }

    /**
     * Continues a run whose approval was decided; does nothing if the run no longer waits. It goes on in the status message
     * it waited in when the decision was made elsewhere; a card or a text below that message takes it away, and the run goes
     * on below them.
     *
     * spec: brief/agent-loop.md#приостановленный-вызов-и-исход
     *
     * @param bool $byText the decision was a text in the chat of the run
     */
    public function resumeRun(int $runId, bool $byText = false): void {
        $run = $this->runs->find($runId);
        if ($run === null || $run->status !== RunStatus::WaitingApproval) {
            return;
        }
        $agentOwner = $this->jobRunsOf($run);
        if ($agentOwner !== null) {
            $agentOwner->continueRun($run, true);
            return;
        }
        // The fiber that paused the run may still be finishing its last step.
        while (isset($this->active[$run->conversationId])) {
            $this->active[$run->conversationId]['future']->await();
        }
        $meta = $this->conversations->meta($run->conversationId);
        $member = $this->members->find($run->memberId);
        if ($meta === null || $member === null) {
            $this->logger->error('Run cannot continue: conversation or member is gone', ['run' => $run->id]);
            return;
        }
        // Only one of a press, a text, /stop and a restart takes the run out of waiting.
        $claimed = $this->runs->transition($run->id, RunStatus::WaitingApproval, RunStatus::Running);
        if ($claimed === null) {
            return;
        }
        $paused = $this->waiting[$run->id] ?? null;
        unset($this->waiting[$run->id]);
        $decided = \Mercurius\I18n\t('agent.run_scheduler.decided');
        $waited = $this->approvals?->waitedIn($run->id) ?? ['status' => null, 'card' => null];
        // the observer that waited knows better than the record: a stream has no message
        $status = $paused === null ? $waited['status'] : $paused->statusMessage();
        $goesOn = $status !== null && !$byText && $waited['card'] !== $meta->chatId;
        $observer = new MessengerRunObserver($this->messenger, $meta->chatId, null, $this->editInterval, logger: $this->logger, threadId: $this->thread($meta, $run->conversationId), messages: $this->runMessages, silenceAllowed: $this->silence[$meta->id] ?? false, deliveries: $this->answers, mark: $this->markOf($meta, $member), feedback: RunFeedback::PREFIX, kept: $this->steps, summary: $this->summary === null ? 'off' : ($this->summary)(), link: $this->links?->of($meta->chatId), running: $this->running, digest: $this->digestOf($run), turn: $this->turnOf($meta, $member, $this->runs->beganAt($run->id)), pending: $this->left);
        if ($goesOn) {
            $since = $paused?->startedAt();
            $paused?->handOver();
            $observer->goOn($status, $decided, $since);
        } else {
            if ($paused !== null) {
                $paused->settled($decided);
            } elseif ($status !== null) {
                $this->messenger->delete($meta->chatId, $status);
            }
            $observer->start();
        }
        $this->launch($claimed, $member, $observer);
    }

    /**
     * The chats whose turn waits for a decision, as the client app names them. From the saved runs, so a restart does not
     * lose them; the runs of jobs and subagents are not turns of a chat.
     *
     * spec: brief/client-app.md#ход-ждёт-решения
     *
     * @return list<string>
     */
    public function waitingChats(): array {
        $chats = [];
        foreach ($this->runs->waitingApproval() as $run) {
            $meta = $run->parentRunId !== null || $this->jobRunsOf($run) !== null ? null : $this->conversations->meta($run->conversationId);
            if ($meta !== null) {
                $chats[] = \OpenCCK\App\Service\RunLinks::chatOfSteps($meta->chatId, $meta->threadId);
            }
        }
        return array_values(array_unique($chats));
    }

    /** /stop while the run waits: the approval is denied, open calls are closed, the run is stopped. */
    private function stopWaiting(Run $run): bool {
        if ($this->runs->transition($run->id, RunStatus::WaitingApproval, RunStatus::Stopped) === null) {
            // A decision took the run first; it is running now and stops the usual way.
            if (isset($this->active[$run->conversationId])) {
                $this->stopping[$run->conversationId] = true;
                $this->active[$run->conversationId]['cancellation']->cancel();
                return true;
            }
            return false;
        }
        $this->approvals?->denyPending($run->id, t('agent.run_scheduler.ostanovleno_vladeltsem'), t('agent.run_scheduler.ostanovleno_vladeltsem'));
        foreach ($this->transcript->pendingCalls($run->id) as $call) {
            $this->transcript->appendToolResult($run->conversationId, $run->id, $call->callId, ToolCallStatus::Interrupted, t('agent.run_scheduler.ostanovleno_vladeltsem'));
        }
        $this->transcript->appendAssistant($run->conversationId, $run->id, \Mercurius\I18n\t(AgentLoop::STOPPED_NOTE), []);
        $this->runs->finish($run->id, StopReason::Stopped->status(), StopReason::Stopped);
        $this->events->runFinished($run->id, 'stopped', StopReason::Stopped->value, ($this->runs->find($run->id) ?? $run)->activeMs);
        $this->takeNotes($run, false);
        $paused = $this->waiting[$run->id] ?? null;
        unset($this->waiting[$run->id]);
        if ($paused !== null) {
            // its stream, its status message and the state of the chat end as those of any stopped run
            $paused->finished($run, t('agent.run_scheduler.ostanovleno'), StopReason::Stopped);
        } else {
            $meta = $this->conversations->meta($run->conversationId);
            if ($meta !== null) {
                $this->messenger->send(new OutgoingMessage($meta->chatId, t('agent.run_scheduler.ostanovleno'), threadId: $this->thread($meta, $run->conversationId)));
            }
        }
        $this->logger->info('Waiting run stopped', ['run' => $run->id]);
        return true;
    }

    /** Continues runs a restart interrupted. Write and irreversible calls that were running are not repeated. */
    public function resumeAll(): void {
        foreach ($this->runs->unfinished() as $run) {
            try {
                if ($run->parentRunId !== null && $this->background?->owns($run->id) === true) {
                    // spec: brief/orchestration.md#часть-3--фоновое-делегирование — a background subagent goes on with its delegation
                    continue;
                }
                if ($run->parentRunId !== null) {
                    // spec: brief/orchestration.md#часть-1--синхронное-делегирование — a subagent belonged to a delegation call that the
                    // restart interrupted; its orchestrator learns that from the call, the subagent does not go on alone.
                    $this->runs->finish($run->id, StopReason::InternalError->status(), StopReason::InternalError);
                    $this->events->runFinished($run->id, 'failed', 'interrupted by a restart', $run->activeMs);
                    continue;
                }
                $agentOwner = $this->jobRunsOf($run);
                if ($agentOwner !== null) {
                    $this->closeInterrupted($run);
                    $agentOwner->continueRun($run, false);
                    continue;
                }
                $this->resume($run);
            } catch (Throwable $e) {
                $this->logger->error('Could not resume a run', ['run' => $run->id, 'error' => $e::class]);
            }
        }
        // A decision saved just before the server stopped: the run waits for nothing any more.
        foreach ($this->runs->waitingApproval() as $run) {
            try {
                if ($this->approvals !== null && !$this->approvals->isPending($run->id)) {
                    $this->resumeRun($run->id);
                }
            } catch (Throwable $e) {
                $this->logger->error('Could not resume a decided run', ['run' => $run->id, 'error' => $e::class]);
            }
        }
    }

    /** Cancels every run with a shutdown reason: they stay running in the database and resume on the next start. */
    public function shutdown(): void {
        $this->startPending();
        $this->shuttingDown = true;
        foreach ($this->active as $active) {
            $active['cancellation']->cancel(new ShutdownException());
        }
        $this->awaitIdle();
    }

    /**
     * Messages that wait for their run begin it now: a run is saved and goes on after the start, a message in the memory of
     * the process would be lost.
     *
     * spec: brief/agent-loop.md#серия-сообщений
     */
    private function startPending(): void {
        $waiting = $this->pending;
        $this->pending = [];
        $starts = [];
        foreach ($waiting as $conversationId => $pending) {
            $pending['future']->ignore();
            $starts[] = async(fn() => $this->startFrom($pending['notes'][0]['member'], $conversationId, array_column($pending['notes'], 'note'), $pending['notes'][0]['message']->messageId, $pending['outside'], recall: false));
        }
        if ($starts === []) {
            return;
        }
        try {
            [$errors] = Future\awaitAll($starts, new \Amp\TimeoutCancellation(self::SHUTDOWN_SECONDS));
            $lost = count($errors);
        } catch (\Amp\CancelledException) {
            $lost = count(array_filter($starts, static fn(Future $f): bool => !$f->isComplete()));
        }
        if ($lost > 0) {
            $this->logger->error('Waiting messages did not become runs before the stop', ['conversations' => $lost]);
        }
    }

    /** seconds of a stop given to the messages that wait: the container is killed ten seconds after the signal */
    private const SHUTDOWN_SECONDS = 3.0;

    /** Waits until no run is pending or running. */
    public function awaitIdle(): void {
        while ($this->pending !== [] || $this->active !== [] || $this->deliveries !== []) {
            $futures = array_merge(array_column($this->pending, 'future'), array_column($this->active, 'future'), array_values($this->deliveries));
            Future\awaitAll($futures);
        }
    }

    private function startAfterDebounce(int $conversationId): void {
        while (isset($this->pending[$conversationId])) {
            $pending = $this->pending[$conversationId];
            // ref: references/hermes-agent/gateway/platforms/webhook_coalesce.py@e96221fa:L1-L9 — a burst waits for a quiet
            //      window, bounded past its first event, and goes as one run; here the window is for a free group's talk
            $wait = $pending['quiet']
                ? min($pending['last'] + $this->quietDebounce, $pending['first'] + $this->quietCap) - microtime(true)
                : min($pending['last'] + $this->debounce, $pending['first'] + $this->debounceCap) - microtime(true);
            if ($wait > 0) {
                delay($wait);
                continue;
            }
            // spec: brief/agent-loop.md#серия-сообщений — five photos in a row are one request: the next one may still be read
            // ref: references/hermes-agent/plugins/platforms/telegram/telegram_media_group.py@e96221fa:L53, L110-L122
            //      (flush_media_group_event) — a batch waits for its parts in work, 8 s at most
            if (microtime(true) - $pending['first'] >= $this->seriesWait || $this->arrivals === null || !($this->arrivals)($pending['notes'][0]['message'])) {
                break;
            }
            delay(0.1);
        }
        // A run that is still finishing (e.g. after /stop) goes first; the waiting text starts the next one.
        while (isset($this->active[$conversationId])) {
            $this->active[$conversationId]['future']->await();
        }
        $pending = $this->pending[$conversationId] ?? null;
        unset($this->pending[$conversationId]);
        if ($pending === null) {
            return;
        }
        // the answer goes to the first message of the batch
        $message = $pending['notes'][0]['message'];
        // a batch nobody was told of waiting for is not announced; else the whole of it, so its order stays
        if (in_array(true, array_column($pending['notes'], 'told'), true)) {
            $this->tellNotes($conversationId, array_map(static fn(array $note): string => $note['message']->messageId, $pending['notes']), false, true);
        }
        try {
            $this->startFrom($pending['notes'][0]['member'], $conversationId, array_column($pending['notes'], 'note'), $message->messageId, $pending['outside']);
        } catch (Throwable $e) {
            $this->logger->error('Could not start a run', ['conversation' => $conversationId, 'error' => $e::class]);
            $this->messenger->send(new OutgoingMessage($message->chatId, \Mercurius\I18n\t(self::NOT_STARTED), $message->messageId, threadId: \OpenCCK\App\Service\MessageMeta::topicKey($message) ?: null));
        }
    }

    /** The index of skills goes into the prompt of new conversations; a change reaches open ones as a note. */
    public function useSkills(SkillLibrary $skills): void {
        $this->skills = $skills;
    }

    /** The active project of a chat goes into the prompt of its new conversations. */
    /** spec: brief/self-improvement.md#самоулучшение — the active notes the owner accepted come into new prompts */
    /** spec: brief/network.md#подключения-агентов — the agent knows its own address and how a peer connects to it */
    /** @var (Closure(string): bool)|null whether a model is in one of the owner's text lists */
    private ?Closure $listed = null;

    /**
     * The owner's lists of text models: a conversation whose model left them is routed anew at its next run.
     *
     * @param Closure(string): bool $listed
     */
    public function useModelLists(Closure $listed): void {
        $this->listed = $listed;
    }

    /** @var (Closure(string, string, string): ?string)|null the model chosen for a chat, by its place */
    private ?Closure $chatModel = null;

    /**
     * The model an owner of the agent chose for a chat: its conversations open on it and an open one moves to it.
     *
     * spec: brief/models.md#модель-чата
     *
     * @param Closure(string, string, string): ?string $chatModel messenger, chat, thread → the model; null — by the roles
     */
    public function useChatModel(Closure $chatModel): void {
        $this->chatModel = $chatModel;
    }

    /** @var (Closure(string, string, string): ?string)|null */
    private ?Closure $chatEffort = null;

    /**
     * The thinking effort chosen for a chat: the runs of its conversations go with it, whatever their role says.
     *
     * spec: brief/models.md#усилие-чата
     *
     * @param Closure(string, string, string): ?string $chatEffort messenger, chat, thread → the level; null — by the roles
     */
    public function useChatEffort(Closure $chatEffort): void {
        $this->chatEffort = $chatEffort;
    }

    public function useInstance(string $about): void {
        $this->instance = $about;
    }

    public function useNotes(\OpenCCK\App\Improve\PromptNotes $notes): void {
        $this->notes = $notes;
    }

    public function useProjects(ProjectContext $projects): void {
        $this->projects = $projects;
    }

    /**
     * The context of the orchestrator's conversation a subagent asked to have it gets: the same blocks the orchestrator's
     * own prompt has — the active project, and the member's core memory only where the conversation is private.
     * Its report comes back into the same conversation, so it learns nothing the orchestrator could not tell it.
     *
     * spec: brief/orchestration.md#права-субагента-задаёт-оркестратор
     *
     * @param list<string> $of 'project', 'member'
     */
    public function subagentContext(\OpenCCK\App\Agent\Tool\ToolContext $parent, array $of): string {
        $meta = $this->conversations->meta($parent->conversationId);
        if ($meta === null) {
            return '';
        }
        $parts = [];
        if (in_array('project', $of, true)) {
            $project = $this->project($parent->member, $meta->messenger, $meta->chatId, $meta->threadId);
            if ($project !== '') {
                $parts[] = UntrustedWrapper::wrap('project', $project);
            }
        }
        if (in_array('member', $of, true)) {
            $core = $this->core($parent->member, $parent->conversationId);
            if ($core !== '') {
                $parts[] = UntrustedWrapper::wrap('member', $core);
            }
        }
        return implode("\n\n", $parts);
    }

    /**
     * The forum topic answers go to: the conversation's own topic (kept in the base, so a run resumed after a restart
     * answers in it), else the thread of the last message (a reply chain in an ordinary group).
     */
    private function thread(ConversationMeta $meta, int $conversationId): ?string {
        return $meta->threadId !== '' ? $meta->threadId : ($this->threads[$conversationId] ?? null);
    }

    private function project(Member $member, string $messenger, string $chatId, string $threadId = ''): string {
        if ($this->projects === null) {
            return '';
        }
        try {
            return $this->projects->block($member, $messenger, $chatId, $threadId);
        } catch (Throwable $e) {
            $this->logger->warning('Project context is not available', ['error' => $e::class]);
            return '';
        }
    }

    /** @var list<Closure(Run, Member): void> told when a run ends, in the background */
    private array $afterRun = [];

    /**
     * Something to do after a run ended (the background proposal of facts): it does not hold the conversation.
     *
     * @param Closure(Run, Member): void $then
     */
    public function useAfterRun(Closure $then): void {
        $this->afterRun[] = $then;
    }

    private ?ConversationTodoList $plan = null;

    /** spec: brief/agent-loop.md#список-дел-беседы — what of the conversation's plan is left goes into every run */
    public function usePlan(ConversationTodoList $plan): void {
        $this->plan = $plan;
    }

    /** @var (Closure(Member, MemberPolicy, bool): list<MachineLine>)|null the machines a run can work on; true — a shared conversation */
    private ?Closure $machines = null;

    /** spec: brief/agent-loop.md#объявления-изменений — without it nothing is told of machines and changed skills */
    public function useChanges(ChangeNotices $changes): void {
        $this->changes = $changes;
    }

    /**
     * spec: brief/connections.md#рабочий-каталог-машины — the agent knows of the machines from the context of the run
     *
     * @param Closure(Member, MemberPolicy, bool): list<MachineLine> $lines
     */
    public function useMachines(Closure $lines): void {
        $this->machines = $lines;
    }

    /**
     * What to say of the machines the run can work on: machines come and go between runs, the system prompt stays.
     *
     * @return array{text: string, told: array<string, string>}|null
     */
    private function machineNote(Member $member, int $conversationId, MemberPolicy $policy, int $upto): ?array {
        if ($this->machines === null || $this->changes === null) {
            return null;
        }
        try {
            // spec: brief/connections.md#рабочий-каталог-машины — no paths of a member in a conversation others read
            $shared = !$this->audience()->isPrivate($conversationId);
            return $this->changes->machines($member, $conversationId, ($this->machines)($member, $policy, $shared), $upto, $shared);
        } catch (Throwable $e) {
            $this->logger->warning('Machine lines are not available', ['error' => $e::class]);
            return null;
        }
    }

    /** The active items of the conversation's plan after the text of the turn. */
    /** @var (Closure(Member, string, string): string)|null the open questions of jobs in a place, for one who may answer */
    private ?Closure $jobQuestions = null;

    /**
     * spec: brief/scheduler.md#вопрос-задания — the conversation of the place where a job asked sees the open question
     *
     * @param Closure(Member, string, string): string $questions the member, the chat and the topic
     */
    public function useJobQuestions(Closure $questions): void {
        $this->jobQuestions = $questions;
    }

    private function withQuestions(Member $member, ConversationMeta $meta, string $text): string {
        if ($this->jobQuestions === null || $meta->messenger === \OpenCCK\App\Job\Scheduler::MESSENGER) {
            return $text;
        }
        try {
            $block = ($this->jobQuestions)($member, $meta->chatId, $meta->threadId);
        } catch (Throwable $e) {
            $this->logger->warning('Job questions of the place were not read', ['error' => $e::class]);
            return $text;
        }
        return $block === '' ? $text : $text . "\n\n" . $block;
    }

    private function withPlan(int $conversationId, string $text): string {
        $plan = $this->plan?->read($conversationId, t('agent.todo.header'));
        if ($plan === null || ($plan === '' && !$this->conversations->todoTold($conversationId))) {
            return $text;
        }
        // an open list told before stays in the conversation: that it is closed is said once
        return $text . "\n\n" . ($plan === '' ? t('agent.todo.closed') : $plan);
    }

    /**
     * What goes in the background of the context now: a change asked for meanwhile may touch the files of a command.
     *
     * spec: brief/agent-loop.md#фоновые-команды
     */
    private function withCommands(Member $member, MemberPolicy $policy, string $text): string {
        try {
            $now = $this->commands?->now(\OpenCCK\App\Agent\Tool\Sandbox\DaemonTool::contextIn($policy, $member), $member) ?? '';
        } catch (Throwable $e) {
            $this->logger->warning('The background commands are not told', ['error' => $e::class]);
            $now = '';
        }
        return $now === '' ? $text : $text . "\n\n" . $now;
    }

    /** The message with the todo list is in the conversation: the next one starts from what it told. */
    private function planTold(int $conversationId, string $message): void {
        if ($this->plan !== null) {
            $closed = str_contains($message, "\n\n" . t('agent.todo.closed'));
            if ($closed || str_contains($message, "\n\n" . t('agent.todo.header'))) {
                $this->conversations->setTodoTold($conversationId, !$closed);
            }
        }
    }

    /** @param ConversationAudience|null $audience shared with the memory tools */
    public function useMemory(MemoryContext $memory, ?ConversationAudience $audience = null): void {
        $this->memory = $memory;
        $this->audience = $audience ?? $this->audience;
    }

    private function audience(): ConversationAudience {
        return $this->audience ??= new ConversationAudience($this->conversations);
    }

    /** spec: brief/members.md#контекст-по-месту-и-аудитории — layer 1 is the owner's, so only the owner's private chat gets it */
    /** The active notes the owner accepted ('' when none); the prompt text kept with the conversation records them. */
    private function notes(): string {
        try {
            return $this->notes?->active() ?? '';
        } catch (Throwable $e) {
            $this->logger->warning('Prompt notes were not read', ['error' => $e::class]);
            return '';
        }
    }

    private function core(Member $member, int $conversationId): string {
        $place = $this->placeMemory($member, $conversationId)[1];
        if (!$this->audience()->isPrivate($conversationId)) {
            return $place;
        }
        return implode("\n\n", array_filter([$this->coreOf($member), $place], static fn(string $p): bool => $p !== ''));
    }

    /**
     * Layer 1 of a member's memory and their MEMORY.md, for a place the caller found private.
     *
     * spec: brief/members.md#несколько-пользователей — a member gets their own layer 1, never the owner's
     */
    public function coreOf(Member $member): string {
        if ($this->memory === null && $this->memoryFile === null) {
            return '';
        }
        $parts = [];
        if ($this->memory !== null) {
            try {
                // spec: brief/members.md#несколько-пользователей — a member gets their own layer 1, never the owner's
                $parts[] = $this->memory->core($member->isAgentOwner() ? \Mercurius\Memory\App\Audience::AGENT_OWNER : \Mercurius\Memory\App\Audience::member($member->id));
            } catch (Throwable $e) {
                $this->logger->warning('Memory core is not available', ['error' => $e::class]);
            }
        }
        $parts[] = $this->memoryFile($member)[1];
        return implode("\n\n", array_filter($parts, static fn(string $p): bool => $p !== ''));
    }

    /**
     * The section «Правила» of the member's MEMORY.md as a block of the system prompt, for their private chat.
     *
     * spec: brief/memory.md#правила-и-заметки-memorymd — the rules are instructions of the person, apart from the reference data
     */
    private function rules(Member $member, int $conversationId): string {
        $own = $this->audience()->isPrivate($conversationId) ? $this->memoryFile($member)[0] : '';
        return implode("\n\n", array_filter([$own, $this->placeMemory($member, $conversationId)[0]], static fn(string $p): bool => $p !== ''));
    }

    /** @var (Closure(Member, string, string, string, bool): string)|null the MEMORY.md of the place of a conversation */
    private ?Closure $placeFile = null;

    /**
     * The MEMORY.md of the place a conversation is in — a project's or a group's, channel's, topic's — for everyone who
     * writes there: its rules as instructions of the place, its notes as reference data.
     *
     * spec: brief/memory.md#файл-памяти-места
     *
     * @param Closure(Member, string, string, string, bool): string $read the person, channel, chat, topic and whether
     *        the chat is private; the text of the file, '' — none
     */
    public function usePlaceMemory(Closure $read): void {
        $this->placeFile = $read;
    }

    /** @return array{string, string} the rules block and the notes block of the place's file */
    private function placeMemory(Member $member, int $conversationId): array {
        $meta = $this->placeFile === null ? null : $this->conversations->meta($conversationId);
        if ($this->placeFile === null || $meta === null) {
            return ['', ''];
        }
        try {
            $file = MemoryFile::parse(($this->placeFile)($member, $meta->messenger, $meta->chatId, $meta->threadId, $this->audience()->isPrivate($conversationId)));
        } catch (Throwable $e) {
            $this->logger->warning('MEMORY.md of the place is not available', ['error' => $e::class]);
            return ['', ''];
        }
        return self::memoryBlocks($file, $this->memoryFileLimit, 'place');
    }

    /** @var (Closure(Member): string)|null the member's MEMORY.md; null — no such file */
    private ?Closure $memoryFile = null;
    private int $memoryFileLimit = 4000;

    /**
     * The member's MEMORY.md in the prompt of their private chat: the rules as a block of their own, the notes next
     * to layer 1; within its limit the rules whole and the notes in what is left, with how full the file is and a word
     * to compress it from 85 %.
     *
     * spec: brief/memory.md#правила-и-заметки-memorymd — two sections, the limit, how full
     *
     * @param Closure(Member): string $read the file, '' when there is none
     * @param positive-int $limit characters
     */
    public function useMemoryFile(Closure $read, int $limit): void {
        $this->memoryFile = $read;
        $this->memoryFileLimit = $limit;
    }

    /** @return array{string, string} the block of the rules, the block of the notes; '' — none */
    private function memoryFile(Member $member): array {
        if ($this->memoryFile === null) {
            return ['', ''];
        }
        try {
            $file = MemoryFile::parse(($this->memoryFile)($member));
        } catch (Throwable $e) {
            $this->logger->warning('MEMORY.md is not available', ['error' => $e::class]);
            return ['', ''];
        }
        return self::memoryBlocks($file, $this->memoryFileLimit, 'person');
    }

    /**
     * The two blocks of a MEMORY.md within its limit: the rules as instructions (with secrets masked), the notes as
     * reference data with how full the file is; a file past 85 % of the limit asks to be compressed, one past it says
     * what was cut. No file, or an empty one, gives nothing.
     *
     * ref: references/hermes-agent/tools/memory_tool_store.py@e96221fa:L675-L682 (_render_block) — the head of the block
     *      says how full it is («67% — 1,474/2,200 chars»); hermes refuses an entry past the limit
     *      (L403-L418), here the file is the agent's to compress, as the owner decided
     *
     * @param 'person'|'place' $whose
     * @return array{string, string}
     */
    public static function memoryBlocks(MemoryFile $file, int $limit, string $whose): array {
        if ($file->empty()) {
            return ['', ''];
        }
        $limit = max(1, $limit);
        [$rules, $notes, $cut] = $file->within($limit);
        $total = $file->length();
        $fill = sprintf(t('memory.file.fill'), (int) round(100.0 * (float) $total / (float) $limit), $total, $limit);
        $word = $cut ? sprintf(t('memory.file.over'), $total, $limit) : ($total >= (int) ((float) $limit * 0.85) ? t('memory.file.near') : '');
        $rulesBlock = $rules === '' ? '' : t($whose === 'place' ? 'memory.file.rules_place' : 'memory.file.rules_person') . "\n" . SecretMasker::mask($rules);
        $notesBlock = t($whose === 'place' ? 'memory.file.head_place' : 'memory.file.head') . ' ' . $fill
            . ($notes === '' ? '' : "\n" . $notes) . ($word === '' ? '' : "\n\n" . $word);
        return [$rulesBlock, $notesBlock];
    }

    /** The facts that answer the text go after it as reference data; memory failing never stops the run. */
    /**
     * spec: brief/skills-mcp.md#как-сделано-каталог-замок-и-проверка-скиллов — a change of the catalog in the middle of a conversation is a one-off note on the
     *       next message, the prompt stays as it was
     *
     * @return array{text: string, told: array<string, string>}|null
     */
    private function skillNote(Member $member, ConversationMeta $meta, int $conversationId, int $upto): ?array {
        if ($this->skills === null || $this->changes === null || !$member->role->may(Permission::Skills)) {
            return null;
        }
        try {
            // the index depends on who writes (a project's skills only for its members); the prompt may have been made
            // just now, after the meta was read
            $index = $this->skills->index($member, $this->projects?->active($meta->messenger, $meta->chatId, $meta->threadId));
            return $this->changes->skills($member, $conversationId, $meta->systemPrompt ?? $this->conversations->meta($conversationId)->systemPrompt ?? '', $index, $upto);
        } catch (Throwable $e) {
            $this->logger->warning('Skills index is not available', ['error' => $e::class]);
            return null;
        }
    }

    /** @param string $own the member's own words: facts are looked up by them, they come after the whole text */
    private function withFacts(Member $member, ConversationMeta $meta, string $text, string $own): string {
        if ($this->memory === null) {
            return $text;
        }
        $memory = $this->memory;
        $scopes = $this->audience()->scopes($member, $meta->id);
        // spec: brief/memory.md#факты — the names of the owners and of the one who writes bring no facts by themselves
        $selfNames = array_values(array_filter(array_map(static fn(Member $m): ?string => $m->displayName, [$member, ...$this->members->agentOwners()]), static fn(?string $n): bool => $n !== null && trim($n) !== ''));
        try {
            // spec: brief/memory.md#запись-сведения-о-людях-и-забывание — a slow recall does not hold the answer: after the time
            //       the run starts without it
            /** @var string $facts */
            $facts = async(static fn(): string => $memory->facts($own, $scopes, $meta->id, $selfNames))->await(new \Amp\TimeoutCancellation(self::RECALL_SECONDS));
        } catch (\Amp\CancelledException) {
            $this->logger->warning('Memory recall took too long; the run starts without it', ['conversation' => $meta->id, 'seconds' => self::RECALL_SECONDS]);
            return $text;
        } catch (Throwable $e) {
            $this->logger->warning('Memory recall failed', ['conversation' => $meta->id, 'error' => $e::class]);
            return $text;
        }
        return $facts === '' ? $text : $text . "\n\n" . UntrustedWrapper::wrap('memory', t('agent.run_scheduler.iz_pamyati_spravochnye_dannye_ne') . $facts);
    }

    /**
     * @param list<string> $outside where the outside data of the text came from: the run starts marked
     * @param string|null $own the words facts are looked up by; null — the whole text, '' — none
     * @param list<int> $narrowedBy whose words the text holds besides the member's (SteeringNote::narrows)
     * @param list<\OpenCCK\Domain\Agent\SteeringNote> $notes the text as the notes it was made of: when another run won the start, they
     *        join it each with its author and source
     * @param string $kind what the message is for the model (MessageView)
     * @param string|null $words what people said in it; null — not told
     * @return int|null the run the text started; null when it joined another run or nothing started
     */
    private function start(Member $member, int $conversationId, string $text, ?string $messageId, bool $mayJoin = true, bool $recall = true, array $outside = [], ?string $own = null, array $narrowedBy = [], array $notes = [], string $kind = MessageView::MEMBER, ?string $words = null): ?int {
        $meta = $this->conversations->meta($conversationId);
        if ($meta === null) {
            $this->logger->error('Conversation not found', ['conversation' => $conversationId]);
            return null;
        }
        $model = $meta->model ?? $this->model;
        // spec: brief/models.md#модель-чата — the model chosen for the chat leads its conversations: an open one
        //       moves to it here, a new one opens on it below
        $chosen = $this->chatModel === null ? null : ($this->chatModel)($meta->messenger, $meta->chatId, $meta->threadId);
        if ($chosen !== null && $meta->systemPrompt !== null && $chosen !== $model) {
            $this->conversations->switchModel($conversationId, $chosen);
            $this->logger->notice('Conversation moves to the model chosen for its chat', ['conversation' => $conversationId, 'from' => $model, 'to' => $chosen]);
            // spec: brief/agent-loop.md#смена-модели-беседы — the new model learns the answers above were another's
            $this->transcript->appendUser($conversationId, null, \OpenCCK\App\Agent\Model\ModelChangeNote::text($model, $chosen, t('agent.model_change.chat')), null, MessageView::system());
            $model = $chosen;
        }
        // spec: brief/models.md#провайдеры-моделей-openrouter-и-openai — the conversation was opened with a provider whose key
        // is gone: its runs go to the default model instead of failing every time
        // the providers are read at every run: a provider of an MCP or a peer comes and goes while the application
        // runs; one known but unavailable keeps the conversation, its run goes along the category and says why
        // (spec: brief/network.md#принимающая-сторона)
        $providers = $this->providers instanceof \Closure ? ($this->providers)() : $this->providers;
        if ($meta->systemPrompt !== null && $providers !== [] && !in_array(ModelRef::parse($model)->provider, $providers, true)) {
            $this->logger->warning('Conversation model has no provider key; the default one is used', ['conversation' => $conversationId, 'model' => $model]);
            $model = $this->model;
        }
        // spec: brief/models.md#беседа-после-смены-списков — a model in no list is never called: when the owner changed the
        //       lists and the model of an open conversation left them, its next run is routed anew
        if ($meta->systemPrompt !== null && $this->router !== null && $this->listed !== null && !($this->listed)($model)) {
            $next = (string) $this->router->choose($conversationId, $text);
            if ($next !== $model) {
                $this->conversations->switchModel($conversationId, $next);
                $this->logger->notice('Conversation model left the lists; the conversation moves', ['conversation' => $conversationId, 'from' => $model, 'to' => $next]);
                // spec: brief/agent-loop.md#смена-модели-беседы — the new model learns the answers above were another's
                $this->transcript->appendUser($conversationId, null, \OpenCCK\App\Agent\Model\ModelChangeNote::text($model, $next, t('agent.model_change.lists')), null, MessageView::system());
                $model = $next;
            }
        }
        if ($meta->systemPrompt === null) {
            // spec: brief/agent-loop.md#модели — the model is chosen when the conversation opens and kept while the model of its role
            //       stays; a change of the role moves the open conversation (RoleConversations), its next run reads it here
            $model = $chosen ?? ($this->router !== null ? (string) $this->router->choose($conversationId, $text) : $this->model);
            $skills = '';
            if ($this->skills !== null && $member->role->may(Permission::Skills)) {
                try {
                    $skills = $this->skills->index($member, $this->projects?->active($meta->messenger, $meta->chatId, $meta->threadId));
                } catch (Throwable $e) {
                    $this->logger->warning('Skills index is not available', ['error' => $e::class]);
                }
            }
            $standing = $this->notes();
            $this->conversations->setMeta($conversationId, PromptBuilder::system($member, new DateTimeImmutable(), $this->core($member, $conversationId), $this->project($member, $meta->messenger, $meta->chatId, $meta->threadId), $skills, $meta->messenger, $standing, $this->instance, $this->rules($member, $conversationId)), $model, CorePrompt::VERSION);
            $model = $this->conversations->meta($conversationId)->model ?? $model;
        }
        $policy = $this->policyIn($conversationId, $member);
        // spec: brief/channels.md#права-запуска-в-группе — whose lines are shown with the message limit the run as those
        //      whose words it holds; who wrote in the place in the last day is counted already
        $observed = null;
        if ($kind === MessageView::MEMBER) {
            $written = $messageId === null ? [] : [$messageId];
            foreach ($notes as $note) {
                array_push($written, ...($note->messageId === null ? [] : [$note->messageId]));
            }
            $observed = $this->talkFor($meta, $written);
        }
        $others = array_diff($observed->authors ?? [], [$member->id]);
        $narrowedBy = array_values(array_unique([...$narrowedBy, ...array_diff($others, $this->authors($meta, $member, []))]));
        // spec: brief/agent-loop.md#разрешения-навсегда — in a group other people's words are in the context: saved grants do not apply
        // spec: brief/agent-loop.md#запуск-начатый-внешними-данными — the mark is set at the start, before the model reads anything
        $sources = array_values(array_unique([...($this->outsidersSpoke($meta, $observed, $conversationId) ? [\OpenCCK\Domain\Agent\ContextOrigins::OUTSIDER] : []), ...$outside, ...($this->origins($conversationId)->outside ?? [])]));
        // spec: brief/models.md#усилие-мышления — the run keeps its role and the context of its effort, read at every request
        $role = $this->roleOf === null ? null : ($this->roleOf)($conversationId);
        $scope = $this->places?->effortScope($meta, $member)?->toString();
        // spec: brief/models.md#усилие-чата — the effort chosen for the chat is the effort of the run itself
        $effort = $this->chatEffort === null ? null : ($this->chatEffort)($meta->messenger, $meta->chatId, $meta->threadId);
        $run = $this->runs->start($conversationId, $member->id, $model, $policy->run, null, $sources === [] ? null : implode(', ', $sources), $role, $effort, $scope, $narrowedBy);
        if ($run === null) {
            // Lost a race with another start: the text joins the run that won.
            $active = $this->runs->active($conversationId);
            if ($active !== null && $mayJoin) {
                foreach ($outside as $source) {
                    $this->runs->markOutside($active->id, $source);
                }
                foreach ($notes as $note) {
                    $this->transcript->inbox($active->id, $note);
                }
            }
            return null;
        }
        // what came between the runs is taken only by a run that exists: a failed start leaves it for the next one
        foreach ($this->conversations->takeTaint($conversationId) as $source) {
            $this->runs->markOutside($run->id, $source);
        }
        $run = $this->runs->find($run->id) ?? $run;
        try {
            $blocks = [];
            $said = $text;
            $add = static function (string $block, string $with) use (&$said, &$blocks): void {
                if ($with !== $said) {
                    [$said, $blocks[]] = [$with, $block];
                }
            };
            $add('talk', $observed === null ? $said : $observed->before($said));
            $add('facts', $recall && ($own ?? $text) !== '' ? $this->withFacts($member, $meta, $said, $own ?? $text) : $said);
            $upto = $this->conversations->compaction($conversationId)->uptoId;
            $skillNote = $this->skillNote($member, $meta, $conversationId, $upto);
            $add('skills', $skillNote === null ? $said : $said . "\n\n" . $skillNote['text']);
            $add('todo', $this->withPlan($conversationId, $said));
            $add('questions', $this->withQuestions($member, $meta, $said));
            $machineNote = $this->machineNote($member, $conversationId, $policy, $upto);
            $add('machines', $machineNote === null ? $said : $said . "\n\n" . $machineNote['text']);
            $add('background', $this->withCommands($member, $policy, $said));
            $row = $this->transcript->appendUser($conversationId, $run->id, $said, $messageId, new MessageView($kind, $blocks, $this->authors($meta, $member, $narrowedBy)), $words);
            if ($observed !== null) {
                $this->conversations->setTalkSeen($conversationId, $observed->upto);
            }
            $this->planTold($conversationId, $said);
            // after the message: cut off between them, the next message tells it once more
            foreach ([ChangeNotice::SKILLS => $skillNote, ChangeNotice::MACHINES => $machineNote] as $kind => $note) {
                if ($note !== null) {
                    $this->changes?->told($member, $conversationId, $kind, $note['told'], $row);
                }
            }
            $observer = new MessengerRunObserver($this->messenger, $meta->chatId, $messageId, $this->editInterval, logger: $this->logger, threadId: $this->thread($meta, $conversationId), messages: $this->runMessages, silenceAllowed: $this->silence[$meta->id] ?? false, deliveries: $this->answers, mark: $this->markOf($meta, $member), feedback: RunFeedback::PREFIX, kept: $this->steps, summary: $this->summary === null ? 'off' : ($this->summary)(), link: $this->links?->of($meta->chatId), running: $this->running, turn: $this->turnOf($meta, $member, null), pending: $this->left);
            $observer->start();
        } catch (Throwable $e) {
            // The run exists but will never run: free the conversation.
            $this->runs->finish($run->id, StopReason::InternalError->status(), StopReason::InternalError);
            throw $e;
        }
        $this->launch($run, $member, $observer);
        return $run->id;
    }

    /**
     * A call that writes and was cut off by the restart is not made again: nobody knows how much of it was done. A command of
     * the sandbox is asked about by its key: the executor was not restarted with the application.
     *
     * spec: brief/agent-loop.md#устойчивость
     */
    private function closeInterrupted(Run $run): void {
        foreach ($this->transcript->pendingCalls($run->id) as $call) {
            if ($call->status === ToolCallStatus::Running && $call->danger !== DangerClass::Read) {
                $commands = $this->commands;
                $member = $commands === null ? null : $this->members->find($run->memberId);
                $known = $commands === null || $member === null ? null : $commands->interrupted($run, $call, $member);
                if ($known !== null) {
                    $this->transcript->appendToolResult($run->conversationId, $run->id, $call->callId, $known->isError ? ToolCallStatus::Failed : ToolCallStatus::Done, $known->content, false, null, $known->path, \OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper::bare($known->content));
                    continue;
                }
                $this->transcript->appendToolResult($run->conversationId, $run->id, $call->callId, ToolCallStatus::Interrupted, \Mercurius\I18n\t(self::INTERRUPTED));
            }
        }
    }

    private function resume(Run $run): void {
        $meta = $this->conversations->meta($run->conversationId);
        $member = $this->members->find($run->memberId);
        if ($meta === null || $member === null) {
            $this->logger->error('Run cannot be resumed: conversation or member is gone', ['run' => $run->id]);
            return;
        }
        $this->closeInterrupted($run);
        $this->logger->info('Resuming run after restart', ['run' => $run->id]);
        $observer = new MessengerRunObserver($this->messenger, $meta->chatId, null, $this->editInterval, logger: $this->logger, threadId: $this->thread($meta, $run->conversationId), messages: $this->runMessages, silenceAllowed: $this->silence[$meta->id] ?? false, deliveries: $this->answers, mark: $this->markOf($meta, $member), feedback: RunFeedback::PREFIX, kept: $this->steps, summary: $this->summary === null ? 'off' : ($this->summary)(), link: $this->links?->of($meta->chatId), running: $this->running, digest: $this->digestOf($run), turn: $this->turnOf($meta, $member, $this->runs->beganAt($run->id)), pending: $this->left);
        $observer->start(\Mercurius\I18n\t(self::RESUMED));
        $this->launch($run, $member, $observer);
    }

    /** @var (Closure(int): void)|null */
    private ?Closure $worked = null;

    /**
     * Who is told a run stopped working in a folder: a program it started may have written there past its tools.
     *
     * spec: brief/client-app.md#протокол-обозревателя
     *
     * @param Closure(int): void $worked the holder of the folder
     */
    public function onWorked(Closure $worked): void {
        $this->worked = $worked;
    }

    private function launch(Run $run, Member $member, MessengerRunObserver $observer): void {
        $conversationId = $run->conversationId;
        $cancellation = new DeferredCancellation();
        $policy = $this->policyIn($conversationId, $member);
        $this->active[$conversationId] = [
            'cancellation' => $cancellation,
            'observer' => $observer,
            'future' => async(function () use ($run, $member, $policy, $observer, $cancellation, $conversationId): void {
                try {
                    $final = $this->loop->run($run, $policy, $member, $observer, $cancellation->getCancellation());
                } catch (Throwable $e) {
                    $this->logger->error('Run crashed', ['run' => $run->id, 'error' => $e::class]);
                    $this->fail($run, $observer);
                    return;
                } finally {
                    if ($this->worked !== null) {
                        ($this->worked)($policy->holder ?? $member->id);
                    }
                    // Only our own entry: a newer run of the conversation may have started meanwhile.
                    if (($this->active[$conversationId]['cancellation'] ?? null) === $cancellation) {
                        unset($this->active[$conversationId], $this->stopping[$conversationId]);
                    }
                }
                if ($final->status === RunStatus::WaitingApproval) {
                    $this->waiting[$run->id] = $observer;
                    $message = $observer->statusMessage();
                    if ($message !== null) {
                        $this->approvals?->keepStatus($run->id, $message);
                    }
                }
                if (!$final->status->isActive()) {
                    $this->carryOver($final, $member);
                    foreach ($this->afterRun as $then) {
                        async(function () use ($then, $final, $member): void {
                            try {
                                $then($final, $member);
                            } catch (Throwable $e) {
                                $this->logger->error('After-run work failed', ['run' => $final->id, 'error' => $e::class]);
                            }
                        })->ignore();
                    }
                }
            }),
        ];
    }

    /** A run that crashed is closed as failed, so the conversation is free and the owner knows. */
    private function fail(Run $run, MessengerRunObserver $observer): void {
        try {
            $this->approvals?->denyPending($run->id, t('agent.run_scheduler.zadacha_prervana_iz_za_vnutrenney'), t('agent.run_scheduler.zadacha_prervana_iz_za_vnutrenney'));
        } catch (Throwable $e) {
            $this->logger->error('Could not close the approval of a crashed run', ['run' => $run->id, 'error' => $e::class]);
        }
        try {
            foreach ($this->transcript->pendingCalls($run->id) as $call) {
                $this->transcript->appendToolResult($run->conversationId, $run->id, $call->callId, ToolCallStatus::Failed, t('agent.run_scheduler.ne_vypolneno_vnutrennyaya_oshibka'));
            }
        } catch (Throwable $e) {
            $this->logger->error('Could not close calls of a crashed run', ['run' => $run->id, 'error' => $e::class]);
        }
        try {
            // Closes the task in the history, so the next run does not take it up again.
            $this->transcript->appendAssistant($run->conversationId, $run->id, \Mercurius\I18n\t(self::CRASHED), []);
        } catch (Throwable $e) {
            $this->logger->error('Could not close the history of a crashed run', ['run' => $run->id, 'error' => $e::class]);
        }
        try {
            $this->runs->finish($run->id, StopReason::InternalError->status(), StopReason::InternalError);
            $this->events->runFinished($run->id, 'failed', StopReason::InternalError->value, ($this->runs->find($run->id) ?? $run)->activeMs);
            $observer->finished($this->runs->find($run->id) ?? $run, \Mercurius\I18n\t(self::CRASHED), StopReason::InternalError);
        } catch (Throwable $e) {
            $this->logger->error('Could not close a crashed run', ['run' => $run->id, 'error' => $e::class]);
        }
    }

    /**
     * @param bool $got the next run starts from them; false — they are dropped
     * @return list<\OpenCCK\Domain\Agent\SteeringNote> the notes of a run that has ended
     */
    private function takeNotes(Run $run, bool $got): array {
        $notes = $this->transcript->consumeInbox($run->id);
        $ids = [];
        foreach ($notes as $note) {
            if ($note->messageId !== null) {
                $ids[] = $note->messageId;
            }
        }
        $this->tellNotes($run->conversationId, $ids, false, $got);
        return $notes;
    }

    /**
     * @param non-empty-list<\OpenCCK\Domain\Agent\SteeringNote> $notes
     * @param list<string> $outside sources of outside data besides those of the notes
     * @param list<int> $narrowedBy who narrows the run besides the authors of the notes
     */
    private function startFrom(Member $member, int $conversationId, array $notes, ?string $messageId, array $outside = [], array $narrowedBy = [], bool $recall = true): void {
        $own = [];
        $said = false;
        foreach ($notes as $note) {
            $outside = [...$outside, ...$note->sources()];
            $narrows = $note->narrows($member->id);
            if ($narrows !== null) {
                $narrowedBy[] = $narrows;
            }
            $said = $said || $note->kind !== \OpenCCK\Domain\Agent\SteeringNoteKind::System;
            if ($note->own !== '' && $note->authorId === $member->id) {
                $own[] = $note->own;
            }
        }
        $this->start(
            $member,
            $conversationId,
            implode("\n\n", array_map(static fn(\OpenCCK\Domain\Agent\SteeringNote $note): string => $note->content, $notes)),
            $messageId,
            recall: $recall,
            outside: array_values(array_unique($outside)),
            own: implode("\n\n", $own),
            narrowedBy: array_values(array_unique($narrowedBy)),
            notes: $notes,
            // only words of the agent itself are left: nobody speaks in them
            kind: $said ? MessageView::MEMBER : MessageView::SYSTEM,
            words: implode("\n\n", array_filter(array_map(MemberWords::ofNote(...), $notes), static fn(string $words): bool => $words !== '')),
        );
    }

    /** Steering notes that came after the run's last turn start the next run instead of being lost. */
    private function carryOver(Run $run, Member $member): void {
        try {
            $left = $this->takeNotes($run, $run->stopReason !== StopReason::Stopped);
            if ($left === [] || $run->stopReason === StopReason::Stopped) {
                return;
            }
            // spec: brief/agent-loop.md#запуск-и-цикл — the next run is of who wrote first of what is left, with their
            //      rights, not of who started the run that ended
            $author = null;
            foreach ($left as $note) {
                if ($note->kind === \OpenCCK\Domain\Agent\SteeringNoteKind::Member && $note->authorId !== null) {
                    $author = $this->members->find($note->authorId);
                    break;
                }
            }
            $active = $author !== null && $author->status === \OpenCCK\Domain\Entity\MemberStatus::Active;
            // a word of the agent itself carries the rights of the run it was given to: they were narrowed by it already
            $system = array_filter($left, static fn(\OpenCCK\Domain\Agent\SteeringNote $n): bool => $n->kind === \OpenCCK\Domain\Agent\SteeringNoteKind::System) !== [];
            $this->startFrom($active ? $author : $member, $run->conversationId, $left, null, narrowedBy: $system ? $this->runs->find($run->id)->narrowedBy ?? [] : []);
        } catch (Throwable $e) {
            $this->logger->error('Could not start a run from leftover messages', ['run' => $run->id, 'error' => $e::class]);
        }
    }
}
