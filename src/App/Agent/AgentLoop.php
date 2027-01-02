<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\TimeoutCancellation;
use Closure;
use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\ChatResponse;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\FinishReason;
use Mercurius\Llm\LlmClient;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\Message;
use Mercurius\Llm\StreamEnd;
use Mercurius\Llm\TextDelta;
use Mercurius\Llm\ToolCall;
use Mercurius\Llm\Usage;
use OpenCCK\App\Agent\Context\ContextCompactor;
use OpenCCK\App\Agent\Context\ResponseLimit;
use OpenCCK\App\Agent\Context\ResponseShortage;
use OpenCCK\App\Agent\Model\FallbackModels;
use OpenCCK\App\Agent\Tool\ToolCallValidator;
use OpenCCK\App\Agent\Tool\ToolExecutor;
use OpenCCK\App\Agent\Tool\ToolRegistry;
use OpenCCK\App\Agent\Tool\ValidatedCall;
use OpenCCK\App\Agent\Trace\RunEvents;
use OpenCCK\App\Agent\Trace\NullRunEvents;
use OpenCCK\App\Service\CorePrompt;
use OpenCCK\Domain\Agent\CacheMissCause;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\EffortScope;
use OpenCCK\Domain\Agent\ModelRef;
use OpenCCK\Domain\Agent\ModelRole;
use OpenCCK\Domain\Agent\PromptCache;
use OpenCCK\Domain\Agent\ProviderProfile;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Agent\RequestKind;
use OpenCCK\Domain\Agent\RequestObservation;
use OpenCCK\Domain\Agent\RequestShape;
use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Agent\RunStatus;
use OpenCCK\Domain\Agent\StopReason;
use OpenCCK\Domain\Agent\StoredToolCall;
use OpenCCK\Domain\Agent\ToolCallStatus;
use OpenCCK\Domain\Agent\Compaction;
use OpenCCK\Domain\Agent\TranscriptEntry;
use OpenCCK\Domain\Entity\LlmCall;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\ApprovalRepository;
use OpenCCK\Domain\Repository\ConversationRepository;
use OpenCCK\Domain\Repository\LlmCallRepository;
use OpenCCK\Domain\Repository\RunRepository;
use OpenCCK\Domain\Repository\TranscriptRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;


use function Mercurius\I18n\t;

/**
 * The agent loop: model → tool calls → results → model, until an answer or a limit. One turn is a chain of
 * phases over one RunState; every stop has a named reason. State is saved after each step, so a run continues
 * after a restart.
 *
 * spec: brief/agent-loop.md#запуск-и-цикл, BRIEF.md#лимиты, BRIEF.md#устойчивость
 * ref: references/hermes-agent/agent/conversation_loop.py@e96221fa:L1648-L1807 (_run_conversation_turn) — a turn as
 *      phases with a verdict; we add a token budget reserved before each call and resume interrupted runs
 * ref: references/hermes-agent/agent/turn_tool_round.py@e96221fa:L49-L238 (run_tool_round) — validate, persist before
 *      execution, execute, guardrail
 */
final class AgentLoop {
    /** Output cap of the closing summary after a limit. */
    /** Seconds for the summary call after a limit: past the deadline it still gets its own short time. */
    /** Continuations of an answer cut off by the output limit. */
    private const MAX_CONTINUATIONS = 4;
    /** Retries of an empty answer. */
    private const MAX_EMPTY_RETRIES = 3;
    /** an empty answer whose input cost this much (USD) is retried once: each retry bills the whole input again */
    private const COSTLY_EMPTY_USD = 0.25;
    public const TEXT_ACTION_NOTE = 'agent.agent_loop.text_action';
    /** the browser: the pages it leaves open go into the note of the run */
    private const BROWSER = 'browser';
    /** the tool that wakes the agent later: a promise to come back stands on it */
    private const JOB_CREATE = 'job_create';
    /** a verb of the agent's own future action, Russian and English */
    private const LATER_ACT = '~(?<![\p{L}])(проверю|посмотрю|гляну|загляну|вернусь|напишу|отпишусь|сообщу|пришлю|скачаю|доделаю|продолжу|запущу|дам знать)(?![\p{L}])|\b(i\'ll|i will|i\'m going to|will)\s+(check|look|come back|get back|let you know|send|report|follow up)\b~u';
    /** a word of a later time */
    private const LATER_TIME = '~(?<![\p{L}])(позже|потом|через\s+(\d+|несколько|пару|минуту|полчаса|час)|когда\s+(будет|появится|закончится|заверш|придёт|придет)|как только|чуть позже)(?![\p{L}])|\b(later|in a (few|couple of) minutes|in \d+ minutes|once it|when it\b|shortly|soon)~u';
    /** how the system note of done actions begins (now and before), in every language */
    private const ACTION_MARKERS = ['[Сделано в этом запуске', '[Done in this run', '[Служебная заметка системы', '[System note', '[系统备注'];
    private const SELF_INFO = 'self_info';
    /**
     * Words of an answer that says the agent cannot do something; lower case. Wide on purpose: a false alarm costs one
     * look in self_info a run, a miss sends the owner a wrong "no" (seen live: "нет инструмента", "нельзя").
     */
    private const DENIAL_MARKERS = [
        'не вижу такой возможности', 'нет такой возможности', 'такой возможности нет', 'нет возможности',
        'нет такой функции', 'такой функции нет', 'нет инструмента', 'нет такого инструмента', 'не умею',
        'не поддерживаю', 'no such feature', "don't have the ability",
    ];
    /** an action of the agent's own, the beginning of its verb */
    private const OWN_ACTION = 'отправ|откры|запомн|созда|установ|запуст|подключ|прочита|прочесть|скача|загруз|удал|измен|настро|выполн|сдела|переда|напомн|позвон|написа|сохран|показа|включ|выключ|искать|зайти|войти|получить доступ'
        . '|send|open|remember|create|install|run|connect|read|download|upload|delete|change|set up|access|browse|search|call|write|save|show|generate|schedule|execute|transfer|remind';
    private const CANNOT = "не могу|не смогу|can't|cannot|can not|not able to|unable to";
    /**
     * «не могу» denies an ability only with an action of the agent's own: within three words after it, or before it at
     * the end of the sentence («передать права — не могу»). «Не могу сказать, подходит ли это вам» is a judgement about
     * the subject, and a look in self_info told the person nothing.
     */
    private const CANNOT_ACT = '~(?<![\p{L}])(?:' . self::CANNOT . ')\s+(?:[\p{L}\']+\s+){0,2}?(?:' . self::OWN_ACTION . ')'
        . '|(?<![\p{L}])(?:' . self::OWN_ACTION . ')[^.!?\n]*\s(?:' . self::CANNOT . ')\s*(?:[.!?\n]|$)~u';
    /** words that deny anything at all («так делать нельзя»): a denial of the agent's own ability only next to a word about itself */
    private const IMPERSONAL_MARKERS = ['нет возможности', 'нельзя', 'невозможно', 'not possible'];
    /**
     * words of an answer that does not know the thing it was asked about by name: a module, a provider of models or a
     * command of the agent's own may stand behind the name (seen live: «не знаю сервиса» about a module that was running)
     */
    private const UNKNOWN_MARKERS = [
        'не знаю сервис', 'не знаю такого', 'не знаю такой', 'не знаю, что такое', 'не знаю что такое', 'не встречал',
        'нет такого сервиса', "don't know what", 'not familiar with', 'never heard of',
    ];
    /** the same said with words in between: «не знаю конкретного сервиса или сайта» */
    private const UNKNOWN_NAME = '~не знаю[^.!?\n]{0,40}(?:сервис|сайт|названи|продукт)|do(?:n\'t| not) know[^.!?\n]{0,40}(?:service|product|site)~u';
    private const ABOUT_ITSELF = '~(?<![\p{L}])(?:я|мне|меня|мной|мо[йяеёию]|моей|моих|моим|i|me|my)(?![\p{L}])~iu';
    public const CONTINUE_NOTE = 'agent.agent_loop.continue_note';
    public const EMPTY_NOTE = 'agent.agent_loop.empty_note';
    private const SUMMARY_SECONDS = 60.0;
    /** the closing words with the reasoning before them; the request asks for 300 words */
    private const SUMMARY_TOKENS = 4000;
    /** times the model is told to split a call that fits into no response limit */
    private const SPLIT_HINTS = 2;
    /** Saved as the answer of a stopped run: the model sees the task as closed, not as waiting. */
    public const STOPPED_NOTE = 'agent.agent_loop.stopped_note';

    private readonly ToolCallValidator $validator;
    /** @var (Closure(int): ?MemberPolicy)|null a ceiling for a run's policy, read before every model call */
    private ?Closure $cap = null;
    /** @var (Closure(int, ?string=): ?string)|null the place of the card of a run in words */
    private ?Closure $cardWhere = null;
    /** which models get the rule to act through tools (AGENT_TOOL_USE_GUIDANCE) */
    private ToolUseGuidance $toolUse;
    private ?\OpenCCK\App\Agent\Tool\ToolSearch $toolSearch = null;
    private ?TurnTokens $turnTokens = null;
    private ?Trace\RequestObserver $requests = null;
    private ?NextMessage $nextMessage = null;

    /** spec: brief/client-app.md#подсказка-следующего-сообщения — it is told of answers and of turns that begin */
    public function useNextMessage(NextMessage $next): void {
        $this->nextMessage = $next;
    }

    /** @var (Closure(int, list<string>): void)|null */
    private ?Closure $notesTaken = null;

    /**
     * spec: brief/agent-loop.md#отзыв-дописки — a chat that shows waiting notes learns that the model got them
     *
     * @param Closure(int, list<string>): void $told the conversation and the messages
     */
    public function onNotesTaken(Closure $told): void {
        $this->notesTaken = $told;
    }

    /** spec: brief/client-app.md#токены-хода — what the model is writing is counted before its call ends */
    public function useRequestObserver(Trace\RequestObserver $observer): void {
        $this->requests = $observer;
    }

    private ?Model\CallCost $cost = null;

    /** What a call without an answer cost: nothing under a subscription, unknown where each call is paid. */
    public function useCost(Model\CallCost $cost): void {
        $this->cost = $cost;
    }

    public function useTurnTokens(TurnTokens $tokens): void {
        $this->turnTokens = $tokens;
    }

    /** spec: brief/agent-loop.md#список-дел-беседы — the plan next to the summary after compaction */
    /** @param Closure(int): string $running the running commands of a conversation, for the summary of a compaction */
    public function useRunningCommands(Closure $running): void {
        $this->compactor?->useRunningCommands($running);
    }

    public function usePlan(ConversationTodoList $plan): void {
        $this->compactor?->usePlan($plan);
    }

    /** spec: brief/memory.md#запись-сведения-о-людях-и-забывание */
    public function useForgotten(\OpenCCK\App\Memory\ForgottenTexts $forgotten): void {
        $this->compactor?->useForgotten($forgotten);
    }

    /** spec: brief/agent-loop.md#разрешение-на-папку-скриптов */
    public function useFolders(\OpenCCK\App\Agent\Grants\RepoFolders $folders): void {
        $this->round->useFolders($folders);
    }

    /** @var (\Closure(int): bool)|null */
    private ?\Closure $turnComes = null;

    /**
     * A run whose background command will give the agent a turn may promise to come back: it will.
     *
     * spec: brief/agent-loop.md#обещание-вернуться-позже
     *
     * @param \Closure(int): bool $comes by the number of the run
     */
    public function useTurns(\Closure $comes): void {
        $this->turnComes = $comes;
    }

    /** spec: brief/agent-loop.md#напоминание-о-списке-дел */
    public function useTodoReminders(TodoReminders $todo): void {
        $this->round->useTodoReminders($todo);
    }

    /** spec: brief/agent-loop.md#разрешения-навсегда — grants of a scope and runs with nobody to ask */
    public function useScopes(RunScopes $scopes): void {
        $this->round->useScopes($scopes);
        $this->scopes = $scopes;
    }

    private ?RunScopes $scopes = null;

    /**
     * Many MCP tools and the rare tools of the core go to the model through the bridge tool_search.
     *
     * spec: brief/skills-mcp.md#mcp-ресурсы-и-поиск-инструментов, brief/agent-loop.md#редкие-инструменты--за-мостом
     * @param (Closure(\OpenCCK\Domain\Agent\Run, MemberPolicy): list<string>)|null $inSight rare tools the run needs in sight
     */
    public function useToolSearch(\OpenCCK\App\Agent\Tool\ToolSearch $search, ?Closure $inSight = null): void {
        $this->toolSearch = $search;
        $this->inSight = $inSight;
    }

    /** @var (Closure(\OpenCCK\Domain\Agent\Run, MemberPolicy): list<string>)|null */
    private ?Closure $inSight = null;

    /**
     * The tool a saved call runs and its arguments: a call through tool_call is the call of the tool it names.
     *
     * @return array{string, string} name, arguments JSON
     */
    private static function target(string $name, string $argumentsJson): array {
        if ($name !== \OpenCCK\App\Agent\Tool\ToolSearch::CALL) {
            return [$name, $argumentsJson];
        }
        /** @var mixed $outer */
        $outer = json_decode($argumentsJson, true);
        $target = is_array($outer) ? \OpenCCK\App\Agent\Tool\ToolSearch::unwrap($outer) : null;
        if (!is_array($target)) {
            return [$name, $argumentsJson];
        }
        $json = json_encode($target['arguments'] === [] ? new \stdClass() : $target['arguments'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        return [$target['name'], $json === false ? '{}' : $json];
    }
    private readonly ToolRound $round;
    /** @var Closure(): float */
    private readonly Closure $clock;

    /**
     * @param positive-int|null $maxTokens output cap of one model call; null — a share of the model's own most
     * @param positive-int $historyLimit messages of earlier runs sent to the model
     * @param (Closure(): float)|null $clock seconds, for tests
     */
    public function __construct(
        private readonly LlmClient $llm,
        private readonly RunRepository $runs,
        private readonly TranscriptRepository $transcript,
        private readonly ConversationRepository $conversations,
        private readonly LlmCallRepository $calls,
        private readonly ToolRegistry $registry,
        private readonly ToolExecutor $executor,
        private readonly ?int $maxTokens,
        private readonly ?string $reasoningEffort,
        private readonly int $historyLimit,
        private readonly LoggerInterface $logger = new NullLogger(),
        ?Closure $clock = null,
        private readonly ?ApprovalRepository $approvals = null,
        private readonly ?ApprovalGate $gate = null,
        private readonly ?ContextCompactor $compactor = null,
        private readonly RunEvents $events = new NullRunEvents(),
        private readonly ?FallbackModels $fallback = null,
        private readonly ?SpendGuard $spend = null,
        /** how much of the window tool results may take; null — by the default window of 131072 tokens */
        ?\OpenCCK\App\Agent\Tool\ResultBudget $budget = null,
    ) {
        $this->budget = $budget ?? \OpenCCK\App\Agent\Tool\ResultBudget::forWindow(131_072);
        $this->toolUse = new ToolUseGuidance();
        $this->validator = new ToolCallValidator($registry);
        $this->clock = $clock ?? static fn(): float => microtime(true);
        $this->round = new ToolRound($runs, $transcript, $executor, $this->budget, $this->clock, $logger, $approvals, $gate, $events);
    }

    private readonly \OpenCCK\App\Agent\Tool\ResultBudget $budget;

    /** @var (Closure(Run): int)|null tokens of a run its background delegations hold */
    private ?Closure $heldReserve = null;

    /**
     * What a resumed run keeps reserved; without it nothing.
     *
     * spec: brief/agent-loop.md#лимиты
     * @param Closure(Run): int $held
     */
    public function useHeldReserve(Closure $held): void {
        $this->heldReserve = $held;
    }

    /** Runs until the run ends; on shutdown returns the run still running, to resume after restart. */
    public function run(Run $run, MemberPolicy $policy, Member $member, RunObserver $observer, Cancellation $cancellation): Run {
        \OpenCCK\Infrastructure\Logger\RunContext::set($run->id);
        $meta = $this->conversations->meta($run->conversationId);
        $state = new RunState(
            $run,
            $policy,
            $member,
            $observer,
            $cancellation,
            $meta->systemPrompt ?? CorePrompt::text(),
            [],
            ($this->clock)(),
        );
        // spec: brief/agent-loop.md#запасная-модель-и-ограничитель-зацикливания — a resumed run goes on with the model it switched to
        $state->model = $run->fallbackModel;
        $state->switched = $run->fallbackModel !== null;
        $state->fixed = $this->fixedBefore($state);
        // a call the process died in left its tokens reserved: nothing of this run is under way now but what it delegated
        $this->runs->capReserve($run->id, $this->heldReserve === null ? 0 : ($this->heldReserve)($run));
        $this->loadContext($state);
        $this->events->runStarted($run->id, (string) ModelRef::parse($run->model));
        $this->nextMessage?->began($run->conversationId);

        try {
            // finish() is inside: /stop during the closing summary call must stop the run, not escape.
            // spec: brief/channels.md#права-запуска-в-группе — who joined before the pause or the restart narrows it still
            $this->applyCap($state);
            $reason = $this->resumePending($state);
            if (!$state->paused) {
                $reason ??= $this->iterate($state);
            }
            if ($state->paused) {
                return $this->pause($state);
            }
            return $this->finish($state, $reason ?? StopReason::InternalError);
        } catch (CancelledException $e) {
            if (self::isShutdown($e)) {
                $this->flushTime($state);
                $this->logger->info('Run paused by shutdown', ['run' => $run->id]);
                return $this->runs->find($run->id) ?? $run;
            }
            return $this->stop($state);
        }
    }

    /** spec: brief/agent-loop.md#инструменты — AGENT_TOOL_USE_GUIDANCE */
    public function useToolUseGuidance(ToolUseGuidance $guidance): void {
        $this->toolUse = $guidance;
    }

    private ?\OpenCCK\App\Agent\Model\ReasoningEfforts $efforts = null;

    /** spec: brief/models.md#усилие-мышления — the effort of a request by the run, not one for all */
    /** @var (Closure(int): bool)|null whether the chat of a conversation has a model of its own chosen */
    private ?Closure $chosenModel = null;
    /** @var (Closure(string): ?positive-int)|null */
    private ?Closure $outputLimit = null;
    /** @var (Closure(string): positive-int)|null */
    private ?Closure $fullWindow = null;

    /**
     * A chat whose model a member chose is answered by that model only: its failure is not moved to another.
     *
     * spec: brief/models.md#переход-при-сбое-сети
     *
     * @param Closure(int): bool $chosen the conversation → whether its chat has a chosen model
     */
    public function useChosenModel(Closure $chosen): void {
        $this->chosenModel = $chosen;
    }

    /**
     * spec: brief/agent-loop.md#обрыв-ответа-по-пределу — without them the limit of a model is not known and its window bounds nothing
     *
     * @param Closure(string): ?positive-int $outputLimit what a model writes at most; null — not known
     * @param Closure(string): positive-int $fullWindow the whole window of a model
     */
    public function useResponseLimits(Closure $outputLimit, Closure $fullWindow): void {
        $this->outputLimit = $outputLimit;
        $this->fullWindow = $fullWindow;
    }

    public function useEfforts(\OpenCCK\App\Agent\Model\ReasoningEfforts $efforts): void {
        $this->efforts = $efforts;
    }

    /**
     * spec: brief/agent-loop.md#место-карточки — the person who waits and the model are told where the card is
     *
     * @param Closure(int, ?string=): ?string $where the place of the card of a run (and of one call) in words
     */
    public function useCardPlace(Closure $where): void {
        $this->cardWhere = $where;
        $this->round->useCardPlace($where);
    }

    /**
     * A ceiling for the policy of a run, read before every model call: someone with fewer rights may have joined the
     * conversation, and their words are delivered next.
     *
     * @param Closure(int): ?MemberPolicy $cap by run
     */
    public function useCap(Closure $cap): void {
        $this->cap = $cap;
    }

    /**
     * Turns until the run ends: each turn is prepared, the model is called, and its answer either ends the run or
     * leads to a round of tools. Every phase says whether the run goes on.
     *
     * @return StopReason|null null when the run paused for an approval
     */
    private function iterate(RunState $state): ?StopReason {
        while (true) {
            $step = $this->prepareTurn($state);
            if ($step === null) {
                $called = $this->callPhase($state);
                $step = $called instanceof PhaseVerdict ? $called : ($called->hasToolCalls() ? $this->toolPhase($state, $called) : $this->answerPhase($state, $called));
            }
            if (!$step->goesOn) {
                return $step->reason;
            }
        }
    }

    /** spec: brief/channels.md#права-запуска-в-группе — in a group the rights of the weakest active member */
    private function applyCap(RunState $state): void {
        $ceiling = $this->cap === null ? null : ($this->cap)($state->run->id);
        if ($ceiling !== null) {
            $state->policy = $state->policy->narrowedBy($ceiling, agentOwnersRun: $state->member->isAgentOwner());
        }
    }

    /** Steering messages, the ceiling of a group, limits, spend and compaction before the call; null — go on. */
    private function prepareTurn(RunState $state): ?PhaseVerdict {
        // the notes first: who wrote them narrows the run before the model reads their words
        $this->deliverInbox($state);
        $this->applyCap($state);
        $reason = $this->checkLimits($state);
        if ($reason !== null) {
            return PhaseVerdict::stop($reason);
        }
        // Before compaction: its summary call costs money too.
        $over = $this->spend?->exceeded($state->run->memberId, $state->policy->dailySpendUsd);
        if ($over !== null) {
            $this->logger->warning('Spend cap reached; the run stops', ['run' => $state->run->id, 'reason' => $over]);
            return PhaseVerdict::stop(StopReason::SpendCap);
        }
        $state->anchored = self::anchored($state->run);
        $state->predicted = $this->estimate($state);
        if ($this->compactor?->ensure($state->run, $state->systemPrompt, $this->historyLimit, $state->predicted, cancellation: $state->cancellation, began: $this->tellsOfCompaction($state), fixed: $this->fixed($state), full: $state->historyFull, wayBack: $this->registry->allows($state->policy, self::WAY_BACK), turn: fn(string $instruction, int $limit): ChatRequest => $this->request($state, $this->offered($state), max(1, $limit), $instruction)) === true) {
            $this->announceCompaction($state);
            $this->loadContext($state);
            // what was expected is compared with the request that goes out, not with the one before the compaction
            $state->anchored = self::anchored($state->run);
            $state->predicted = $this->estimate($state);
        }
        return null;
    }

    /** The model call with its budget; a failed call is repeated, compacted, switched to another model or stops the run. */
    private function callPhase(RunState $state): ChatResponse|PhaseVerdict {
        // counted once: the same number is reserved from the budget and sent to the model
        $limit = $this->limitFor($state);
        if ($limit === null) {
            if (ResponseLimit::short($this->windowOf($state), $this->inputOf($state), self::budgetLeft($state)) === ResponseShortage::Budget) {
                return PhaseVerdict::stop(StopReason::TokenBudget);
            }
            // spec: brief/agent-loop.md#сжатие-контекста — no room for an answer in the window: compact once, then let the provider judge
            if (!$state->overflowRetried && $this->compactor !== null) {
                return $this->compactForced($state);
            }
            $limit = min(ResponseLimit::FLOOR, $this->baseLimit($state));
        }
        $reserved = $this->reserve($state, $limit);
        if ($reserved === null) {
            return PhaseVerdict::stop(StopReason::TokenBudget);
        }
        $state->sentLimit = $limit;
        $left = ($state->run->limits->runTimeout * 1000 - $this->elapsedMs($state)) / 1000;
        $tools = $this->offered($state);
        $response = $this->callModel($state, $this->request($state, $tools, $limit, null, $this->tail($state)), $reserved, max(1.0, $left));
        if ($response === null) {
            if ($this->elapsedMs($state) >= $state->run->limits->runTimeout * 1000) {
                // The deadline cut the call off: a limit, with a summary, not a failure of the model.
                return PhaseVerdict::stop(StopReason::Deadline);
            }
            // ref: references/hermes-agent/agent/turn_truncation.py@e96221fa:L313-L345 — a stream that broke after
            //      it began is a stub, not a verdict: nothing was saved yet, so the call is made once more
            // Before the first event the client already retried: only a break after it is repeated here.
            if ($state->streamBegan && in_array($state->lastError, [ErrorKind::Server, ErrorKind::Network, ErrorKind::Timeout], true) && !$state->streamRetried) {
                $state->streamRetried = true;
                return PhaseVerdict::next();
            }
            // spec: brief/agent-loop.md#сжатие-контекста — the provider proved the context too long: compact once and ask again
            if ($state->lastError === ErrorKind::ContextLength && !$state->overflowRetried && $this->compactor !== null) {
                return $this->compactForced($state);
            }
            // spec: brief/agent-loop.md#обрыв-ответа-по-пределу — the credit holds a smaller answer: asked once more with that
            if ($state->affordable !== null && $state->creditLimit === null) {
                $state->creditLimit = $state->affordable;
                return PhaseVerdict::next();
            }
            // spec: brief/models.md#провайдеры-моделей-openrouter-и-openai — one switch per run to another model
            // spec: brief/agent-loop.md#запасная-модель-и-ограничитель-зацикливания — not for a content filter: it judged the request, the
            //       model works; another model would only be asked to say the same
            if ($state->lastError !== ErrorKind::ContentFilter && $this->switchModel($state)) {
                return PhaseVerdict::next();
            }
            return PhaseVerdict::stop(StopReason::ModelFailed);
        }
        $state->overflowRetried = false;
        $state->streamRetried = false;
        $state->splitCall = null;
        return $response;
    }

    private function compactForced(RunState $state): PhaseVerdict {
        $state->overflowRetried = true;
        if ($this->compactor?->ensure($state->run, $state->systemPrompt, $this->historyLimit, $this->estimate($state), force: true, cancellation: $state->cancellation, began: $this->tellsOfCompaction($state), fixed: $this->fixed($state), wayBack: $this->registry->allows($state->policy, self::WAY_BACK)) === true) {
            $this->announceCompaction($state);
        }
        $this->loadContext($state);
        return PhaseVerdict::next();
    }

    /** An answer without tools: continued when cut, asked again when empty or when it reports an action in words. */
    private function answerPhase(RunState $state, ChatResponse $response): PhaseVerdict {
        // ref: references/hermes-agent/agent/turn_truncation.py@e96221fa:L313-L379 (_continue_text) — an answer
        //      cut off by the output limit is continued and stitched, up to 4 times
        // spec: brief/agent-loop.md#обрыв-ответа-по-пределу — a cut answer with no text is asked again with a higher limit,
        //       also when the output went to reasoning: the thinking had no room. Nowhere to raise — asked to think less
        if ($response->finishReason === FinishReason::Length && trim($response->text) === '' && $state->partial === '' && $this->raiseLimit($state)) {
            return PhaseVerdict::next();
        }
        // A cut answer with no text is an empty one: the output went to reasoning, a continuation would repeat it.
        if ($response->finishReason === FinishReason::Length && trim($response->text) !== '' && $state->continuations < self::MAX_CONTINUATIONS) {
            $state->continuations++;
            $state->partial .= $response->text;
            return PhaseVerdict::next();
        }
        $text = $state->partial . $response->text;
        // spec: brief/agent-loop.md#обрыв-ответа-по-пределу — still cut after its continuations: what there is goes out and
        //       says that it is not whole. The checks below would ask for it again, and it would be cut again
        // ref: references/hermes-agent/agent/turn_truncation.py@e96221fa:L313-L379 (_continue_text) — the partial answer is
        //      kept there too; here the run stays answered, and the mark stands in the text for the person and for a caller
        if ($response->finishReason === FinishReason::Length && trim($text) !== '') {
            $this->logger->notice('An answer stayed cut after its continuations', ['run' => $state->run->id, 'continuations' => $state->continuations]);
            $state->partial = '';
            $state->finalText = rtrim($text) . "\n\n" . t('agent.agent_loop.cut_note');
            $this->saveAnswer($state, $state->finalText);
            return PhaseVerdict::stop(StopReason::Answered);
        }
        // ref: references/hermes-agent/agent/turn_empty_response.py@e96221fa:L105-L155 (_retry_empty) — an empty
        //      answer is asked again with a hint, up to 3 times
        if (trim($text) === '' && $this->retryEmpty($state, $response)) {
            return PhaseVerdict::next();
        }
        $state->emptyStreak = [];
        $state->lessReasoning = false;
        // spec: brief/agent-loop.md#инструменты — an action is done only by a tool call: an answer that reports one in
        //      words (it copies the system note of earlier runs) is shown back once with a reminder
        // ref: references/hermes-agent/agent/prompt_builder.py@e96221fa:L420-L440 — hermes warns models that "claim
        //      completion without tool calls" in the prompt; here the loop also catches the copied note
        // a run that did act may repeat its own system note: it is reminded only when it did nothing
        if (!$state->textActionRetried && self::reportsAnAction($text) && !ActionsNote::acted($this->callsOf($state->run->id))) {
            $state->textActionRetried = true;
            $state->textAction = $text;
            $this->retract($state);
            $this->logger->notice('An action was written as text, not called', ['run' => $state->run->id]);
            return PhaseVerdict::next();
        }
        $state->textAction = null;
        // spec: brief/channels.md#на-что-агент-отвечает-и-когда-молчит — [SILENT] is for a turn with nothing to say: a run that acted (a
        //      skill set up, a file written) tells what it did and what failed, once asked
        // spec: brief/scheduler.md#молчание-задания — a run nobody watches (a job) stays silent after any action: its log
        //      names what it did outside, written by code
        $alone = $this->scopes?->unattended($state->run) !== null;
        $silent = $alone ? Silence::autonomous($text) : Silence::opens($text);
        if (!$state->silenceRetried && !$alone && $silent && ActionsNote::acted($this->callsOf($state->run->id))) {
            $state->silenceRetried = true;
            $state->silenceAfterActions = true;
            $this->retract($state);
            $this->logger->notice('A silent answer after actions: asked to report', ['run' => $state->run->id]);
            return PhaseVerdict::next();
        }
        $state->silenceAfterActions = false;
        // spec: brief/agent-loop.md#знания-агента-о-себе — "no such ability" about itself only after self_info: a weak model
        //      answered "I cannot pass ownership" without looking, while /owner exists
        //      Only when the one who asks may call self_info: a reminder to call a tool that is not given ended the run
        //      in refused calls
        if (!$state->selfCheckRetried && self::deniesAbility($text) && $this->registry->allows($state->policy, self::SELF_INFO) && $this->registry->get(self::SELF_INFO) !== null && !$this->called($state->run->id, self::SELF_INFO)) {
            $state->selfCheckRetried = true;
            $state->selfCheck = $text;
            $this->retract($state);
            $this->logger->notice('An ability was denied without self_info: asked to check', ['run' => $state->run->id]);
            return PhaseVerdict::next();
        }
        $state->selfCheck = null;
        // spec: brief/agent-loop.md#обещание-вернуться-позже — after this answer the run ends and nothing wakes the agent:
        //       a promise to come back later stands only on a job set in this run
        // ref: references/hermes-agent/agent/prompt_builder.py@e96221fa:L344-L353 (TOOL_USE_ENFORCEMENT_GUIDANCE) — «never end
        //      your turn with a promise of future action»; hermes says it in the prompt, here the loop also catches it
        if (!$state->laterRetried && self::promisesLater($text) && !$this->called($state->run->id, self::JOB_CREATE) && !($this->turnComes !== null && ($this->turnComes)($state->run->id))) {
            $state->laterRetried = true;
            $state->laterPromise = $text;
            $this->retract($state);
            $this->logger->notice('A promise to come back later without a job: shown back', ['run' => $state->run->id]);
            return PhaseVerdict::next();
        }
        $state->laterPromise = null;
        $state->partial = '';
        $state->finalText = $text;
        $this->saveAnswer($state, $text);
        // an answer stitched from parts is not what the last request led to
        if ($state->lastRequest !== null && $state->lastUsage !== null && $text === $response->text && !$alone && !$silent) {
            $this->nextMessage?->answered($state->run, $state->lastRequest, $text, $state->policy->dailySpendUsd);
        }
        return PhaseVerdict::stop(StopReason::Answered);
    }

    /** What was written is asked anew: it is not continued, and the draft of the chat starts from nothing. */
    private function retract(RunState $state): void {
        $state->partial = '';
        $state->observer->retracted($state->run);
    }

    /**
     * An answer with calls that ended at its limit: none of them is checked, saved or run, however whole they look —
     * arguments cut in the middle may still parse, and a call cut right after its name has empty ones.
     *
     * spec: brief/agent-loop.md#обрыв-ответа-по-пределу
     * ref: references/hermes-agent/agent/turn_truncation.py@e96221fa:L533-L540 (recover_from_truncation), L408-L454
     *      (_retry_truncated_tool_call) — calls in a cut answer: asked again with more room, the broken answer not kept
     */
    private function cutCall(RunState $state, ChatResponse $response): PhaseVerdict {
        $name = $response->toolCalls[0]->name ?? '';
        $this->logger->notice('An answer with calls was cut; none of them is run', ['run' => $state->run->id, 'tool' => $this->registry->get($name) === null ? 'unknown' : $name, 'calls' => count($response->toolCalls)]);
        return $this->askAgainWithRoom($state, $name);
    }

    /** @param string $name the tool of the first call, as the model wrote it */
    private function askAgainWithRoom(RunState $state, string $name): PhaseVerdict {
        if (!$this->raiseLimit($state) && !$this->tellToSplit($state, $name)) {
            return PhaseVerdict::stop(StopReason::Truncated);
        }
        $this->retract($state);
        return PhaseVerdict::next();
    }

    /** An answer with tool calls: validated, saved, run as a round; three turns without one valid call stop the run. */
    private function toolPhase(RunState $state, ChatResponse $response): PhaseVerdict {
        // A step with tools ends whatever answer was being continued or retried: the next answer starts clean.
        if ($state->partial !== '' || $state->emptyRetries > 0) {
            $this->logger->info('Model turned to tools mid-answer; the fragment is dropped', ['run' => $state->run->id]);
        }
        $state->partial = '';
        $state->continuations = 0;
        $state->emptyRetries = 0;
        $state->emptyStreak = [];
        $state->lessReasoning = false;
        // a reminder (a denial without self_info, an action in text, silence after actions) is for the next call only:
        // the model acted on it, so it is not carried into every later call of the run (otherwise the model repeats «my
        // answer was wrong» after each step)
        $state->selfCheck = null;
        $state->textAction = null;
        $state->silenceAfterActions = false;
        $state->laterPromise = null;

        if ($response->finishReason === FinishReason::Length) {
            return $this->cutCall($state, $response);
        }
        $outcome = $this->validator->validate($response->toolCalls, $state->policy, $this->transcript->callIds($state->run->id));
        if ($outcome->truncated) {
            // spec: brief/agent-loop.md#обрыв-ответа-по-пределу — some providers cut an answer and call its end ordinary
            return $this->askAgainWithRoom($state, $response->toolCalls[0]->name ?? '');
        }
        // the raised limit holds until the run ends: a long file is often followed by another
        $state->limitRaises = 0;
        $state->splitHints = 0;

        $calls = $this->round->prepare($state, $outcome->calls);
        if (!$this->round->persist($state, $response->text, $calls, $response->reasoning)) {
            return PhaseVerdict::stop(StopReason::PersistFailed);
        }
        if (trim($response->text) !== '') {
            $state->observer->commentary($state->run, $response->text);
        }
        $reason = $this->round->execute($state, $calls);
        if ($reason !== null || $state->paused) {
            return PhaseVerdict::stop($reason);
        }

        $state->invalidTurns = $outcome->hasValid() || $outcome->onlyOff() ? 0 : $state->invalidTurns + 1;
        if ($state->invalidTurns >= 3) {
            return PhaseVerdict::stop(StopReason::InvalidCalls);
        }
        $this->flushTime($state);
        return PhaseVerdict::next();
    }

    /** Calls saved before a restart but never finished run first, so the transcript stays a valid sequence. */
    private function resumePending(RunState $state): ?StopReason {
        $pending = $this->transcript->pendingCalls($state->run->id);
        if ($pending === []) {
            return null;
        }
        $calls = array_map(function (StoredToolCall $stored) use ($state): ValidatedCall {
            $wire = new ToolCall($stored->callId, $stored->name, $stored->argumentsJson);
            [$name, $json] = self::target($stored->name, $stored->argumentsJson);
            $call = new ToolCall($stored->callId, $name, $json);
            $tool = $this->registry->allows($state->policy, $name) ? $this->registry->get($name, $state->policy) : null;
            $error = $tool === null || $stored->args === null ? t('agent.agent_loop.instrument_nedostupen_posle_perezapuska') : null;
            return new ValidatedCall($call, $tool, $stored->args, $error, $stored->danger, $name === $stored->name ? null : $wire);
        }, $pending);
        return $this->round->execute($state, $calls);
    }

    /** @var (\Closure(int, list<string>): ?\OpenCCK\App\Service\GroupTalkBlock)|null */
    private ?\Closure $groupTalk = null;

    /** @param \Closure(int, list<string>): ?\OpenCCK\App\Service\GroupTalkBlock $talk what a group said since the conversation was last shown it */
    public function useGroupTalk(\Closure $talk): void {
        $this->groupTalk = $talk;
    }

    /**
     * Steering messages go in only here, between turns, after the results of the last answer — so a
     * call and its result are never split.
     *
     * ref: references/hermes-agent/agent/turn_iteration_prep.py@e96221fa:L175-L181, L284-L295 — /steer delivered after the
     *      last tool result
     */
    private function deliverInbox(RunState $state): void {
        $taken = [];
        $notes = $this->transcript->consumeInbox($state->run->id);
        $written = [];
        foreach ($notes as $note) {
            if ($note->kind === \OpenCCK\Domain\Agent\SteeringNoteKind::Member) {
                $written[] = $note->messageId ?? '';
            }
        }
        $observed = $written === [] || $this->groupTalk === null ? null : ($this->groupTalk)($state->run->conversationId, array_values(array_diff($written, [''])));
        foreach ($notes as $note) {
            $narrows = $note->narrows($state->run->memberId);
            if ($narrows !== null) {
                $this->runs->narrow($state->run->id, $narrows);
            }
            foreach ($note->sources() as $source) {
                $this->runs->markOutside($state->run->id, $source);
            }
            // spec: brief/agent-loop.md#вид-сообщения-для-модели — a note is a message as the one the run began with
            $view = match (true) {
                $note->kind === \OpenCCK\Domain\Agent\SteeringNoteKind::System => \OpenCCK\Domain\Agent\MessageView::system(),
                $note->authorId === null => \OpenCCK\Domain\Agent\MessageView::assignment(),
                default => new \OpenCCK\Domain\Agent\MessageView(\OpenCCK\Domain\Agent\MessageView::MEMBER, [], $narrows === null ? [] : [$narrows]),
            };
            $content = $note->content;
            $shown = $note->kind === \OpenCCK\Domain\Agent\SteeringNoteKind::Member ? $observed : null;
            if ($shown !== null) {
                // spec: brief/channels.md#разговор-группы — with the first message only; its authors limit the run from here
                $observed = null;
                $content = $shown->before($content);
                $authors = array_values(array_diff($shown->authors, [$state->run->memberId]));
                foreach ($authors as $author) {
                    $this->runs->narrow($state->run->id, $author);
                }
                $view = new \OpenCCK\Domain\Agent\MessageView($view->kind, ['talk'], array_values(array_unique([...$view->authors, ...$authors])));
            }
            $this->transcript->appendUser($state->run->conversationId, $state->run->id, $content, null, $view, MemberWords::ofNote($note));
            if ($shown !== null) {
                $this->conversations->setTalkSeen($state->run->conversationId, $shown->upto);
            }
            if ($note->messageId !== null) {
                $taken[] = $note->messageId;
            }
        }
        if ($taken !== [] && $this->notesTaken !== null) {
            ($this->notesTaken)($state->run->conversationId, $taken);
        }
    }

    private function checkLimits(RunState $state): ?StopReason {
        $run = $state->run;
        if ($run->turns >= $run->limits->maxTurns) {
            return StopReason::TurnLimit;
        }
        if ($this->elapsedMs($state) >= $run->limits->runTimeout * 1000) {
            return StopReason::Deadline;
        }
        return null;
    }

    /**
     * spec: brief/agent-loop.md#лимиты — the worst case is reserved before the call, then replaced with the actual spend
     *
     * @return int|null tokens reserved, null when the budget is exhausted
     */
    private function reserve(RunState $state, int $limit): ?int {
        $reserved = $this->inputOf($state) + $limit;
        return $this->runs->reserve($state->run->id, $reserved) ? $reserved : null;
    }

    /** Tokens of the input of the next call with the fragment it continues. */
    private function inputOf(RunState $state): int {
        // counted when the turn was prepared: nothing was added to the run since
        return ($state->predicted ?? $this->estimate($state)) + intdiv(mb_strlen($state->partial), 4);
    }

    private function windowOf(RunState $state): int {
        return $this->fullWindow === null ? PHP_INT_MAX : ($this->fullWindow)($state->model ?? $state->run->model);
    }

    private static function budgetLeft(RunState $state): int {
        return $state->run->limits->tokenBudget - $state->run->tokensUsed - $state->run->tokensReserved;
    }

    /**
     * The response limit of the next call; null — the budget or the window has no room even for the smallest one.
     *
     * @param positive-int|null $wanted a raised limit to try; null — the one in force
     * @return positive-int|null
     */
    private function limitFor(RunState $state, ?int $wanted = null): ?int {
        $base = $this->baseLimit($state);
        $wanted ??= $state->responseLimit ?? $base;
        return ResponseLimit::fit($state->creditLimit === null ? $wanted : min($wanted, $state->creditLimit), $base, $this->modelLimit($state), $this->windowOf($state), $this->inputOf($state), self::budgetLeft($state));
    }

    /** @return positive-int */
    private function baseLimit(RunState $state): int {
        return ResponseLimit::base($this->maxTokens, $this->modelLimit($state));
    }

    /** @return positive-int|null */
    private function modelLimit(RunState $state): ?int {
        return $this->outputLimit === null ? null : ($this->outputLimit)($state->model ?? $state->run->model);
    }

    /** @return list<\Mercurius\Llm\ToolDefinition> the tools of the next call */
    private function offered(RunState $state): array {
        $tools = $this->registry->definitions($state->policy);
        $search = $this->toolSearch;
        if ($search === null) {
            return $tools;
        }
        $state->inSight ??= $this->inSight === null ? [] : ($this->inSight)($state->run, $state->policy);
        return $search->assemble($tools, $state->model ?? $state->run->model, $state->inSight, $this->registry->offDefinitions($state->policy));
    }

    /**
     * Tokens of the system prompt and the tools: as the last call measured them, else by characters.
     *
     * spec: brief/agent-loop.md#объём-беседы-и-порог-сжатия
     */
    private function fixed(RunState $state): int {
        return $state->fixed ?? self::fixedChars($state->systemPrompt, $this->offered($state));
    }

    /** What the last call of the conversation measured, when the same model made it. */
    private function fixedBefore(RunState $state): ?int {
        try {
            $last = $this->calls->lastPrompt($state->run->conversationId);
        } catch (Throwable $e) {
            $this->logger->warning('The last prompt of a conversation is not known', ['run' => $state->run->id, 'error' => $e::class]);
            return null;
        }
        return $last !== null && $last['model'] === (string) ModelRef::parse($state->model ?? $state->run->model) ? $last['fixed'] : null;
    }

    /** @param list<\Mercurius\Llm\ToolDefinition> $tools */
    private static function fixedChars(string $systemPrompt, array $tools): int {
        $chars = mb_strlen($systemPrompt);
        foreach ($tools as $tool) {
            $chars += mb_strlen($tool->name . $tool->description) + strlen((string) json_encode($tool->parameters, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
        }
        return intdiv($chars, 4);
    }

    /**
     * The share of the prompt and the tools in what a call took: four characters a token is a guess that is far off for
     * Russian and JSON, the provider's own count is not. Null — the provider told no count.
     */
    private static function measured(RunState $state, ChatRequest $request, Usage $usage): ?int {
        $prompt = $usage->promptTokens();
        $tools = self::fixedChars('', $request->tools);
        $whole = $tools + intdiv(self::chars($request->messages), 4);
        if ($prompt <= 0 || $whole <= 0) {
            return null;
        }
        return (int) round(($tools + intdiv(mb_strlen($state->systemPrompt), 4)) * $prompt / $whole);
    }

    /**
     * Whether the provider's count of the last prompt is known together with the messages it covers.
     *
     * spec: brief/agent-loop.md#опорный-замер
     * ref: references/hermes-agent/agent/usage_anchor.py@e96221fa:L1-L15, L67-L122 (capture_usage_anchor,
     *      anchored_context_tokens) — the anchor keeps how many messages it covers and outlives a restart; no fingerprint
     *      of the beginning here: the places that rewrite a request reset the anchor by name
     */
    private static function anchored(Run $run): bool {
        return $run->promptAnchor > 0 && $run->anchorMessages !== null;
    }

    /**
     * Input tokens of the next call: the prompt tokens of the last call plus what was added since, or, without that
     * anchor (first call, after a compaction), the prompt with its tools and characters of the texts / 4.
     */
    private function estimate(RunState $state): int {
        $messages = $this->transcript->runMessages($state->run->id);
        if (self::anchored($state->run)) {
            return $state->run->promptAnchor + intdiv(self::chars(array_slice($messages, $state->run->anchorMessages ?? 0)), 4);
        }
        return $this->fixed($state) + intdiv(mb_strlen(($state->summary ?? '') . ($state->inProgress ?? '')) + self::chars($state->history) + self::chars($this->contextMessages($state)), 4);
    }

    /** spec: brief/operations.md#наблюдение-запроса-и-причина-промаха-кеша — the next call reads little of the cache, and it is known why */
    private function announceCompaction(RunState $state): void {
        $this->requests?->announce($state->run->conversationId, $this->compactor?->lastChange() ?? CacheMissCause::Compaction);
    }

    /** @return \Closure(): void a summary takes up to minutes: the person sees what the turn is busy with */
    private function tellsOfCompaction(RunState $state): \Closure {
        return static function () use ($state): void {
            $state->observer->busy($state->run, t('agent.agent_loop.compacting'));
        };
    }

    /**
     * The first message of the history a request of the run shows: what is before it left the context.
     *
     * spec: brief/memory.md#ушедшее-из-контекста
     */
    public function visibleFrom(int $conversationId, int $runId): int {
        $compaction = $this->conversations->compaction($conversationId);
        $history = $this->transcript->historyEntries($conversationId, $runId, $compaction->limit($this->historyLimit), $compaction->after());
        return $history === [] ? $compaction->after() + 1 : $history[0]->id;
    }

    private const WAY_BACK = 'history_search';

    /** Summary and history as of now: after a compaction they change. */
    private function loadContext(RunState $state): void {
        $compaction = $this->conversations->compaction($state->run->conversationId);
        $state->summary = $this->compactor?->summaryMessage($state->run->conversationId);
        $state->inProgress = $this->compactor?->inProgress($state->run);
        $state->uptoId = $compaction->uptoId;
        $state->history = array_map(
            static fn(TranscriptEntry $e): Message => $e->message,
            $this->transcript->historyEntries($state->run->conversationId, $state->run->id, $compaction->limit($this->historyLimit), $compaction->after()),
        );
        // spec: brief/agent-loop.md#начало-истории — so many messages are a reason to compact, not a window over them
        $state->historyFull = $compaction->historyStart !== null && count($state->history) >= Compaction::HISTORY_CAP;
        // spec: brief/agent-loop.md#контекст-модели — a compaction cuts old results: «the same as above» would point at a text
        //       that is gone, and the call that gave it may be made again
        $state->seenResults = [];
        $state->withheld = [];
        $state->run = $this->runs->find($state->run->id) ?? $state->run;
    }

    /** @return list<Message> messages of the run the model gets: those after the summary */
    private function contextMessages(RunState $state): array {
        return array_map(static fn(TranscriptEntry $e): Message => $e->message, $this->transcript->runEntries($state->run->id, $state->uptoId));
    }

    /**
     * What this call adds after the history without saving it: the fragment of a cut-off answer with a request to go
     * on, or a hint after an empty answer.
     *
     * @return list<Message>
     */
    private function tail(RunState $state): array {
        if ($state->splitCall !== null) {
            return [Message::user($state->splitCall === '' ? t('agent.agent_loop.split_note_plain') : sprintf(t('agent.agent_loop.split_note'), $state->splitCall))];
        }
        if ($state->textAction !== null) {
            return [Message::assistant($state->textAction), Message::user(\Mercurius\I18n\t(self::TEXT_ACTION_NOTE))];
        }
        if ($state->selfCheck !== null) {
            return [Message::assistant($state->selfCheck), Message::user(\Mercurius\I18n\t('agent.agent_loop.self_check'))];
        }
        if ($state->silenceAfterActions) {
            return [Message::assistant(Silence::MARKER), Message::user(\Mercurius\I18n\t('agent.agent_loop.silent_after_actions'))];
        }
        if ($state->laterPromise !== null) {
            return [Message::assistant($state->laterPromise), Message::user(\Mercurius\I18n\t('agent.agent_loop.later_promise'))];
        }
        if ($state->partial !== '') {
            return [Message::assistant($state->partial), Message::user(\Mercurius\I18n\t(self::CONTINUE_NOTE))];
        }
        return $state->emptyRetries > 0 ? [Message::user(\Mercurius\I18n\t(self::EMPTY_NOTE))] : [];
    }

    /**
     * @param list<\Mercurius\Llm\ToolDefinition> $tools
     * @param positive-int $maxTokens
     * @param list<Message> $tail messages for this call only, not saved
     */
    private function request(RunState $state, array $tools, int $maxTokens, ?string $closingPrompt = null, array $tail = []): ChatRequest {
        $summary = $state->summary === null ? [] : [Message::user($state->summary)];
        $model = $state->model ?? $state->run->model;
        // spec: brief/agent-loop.md#инструменты — a model of a family that answers in prose is told to act through tools
        $system = $tools !== [] && $this->toolUse->applies($model) ? $state->systemPrompt . "\n\n" . \Mercurius\I18n\t('agent.tool_use_guidance') : $state->systemPrompt;
        // after the history and not before it: the beginning of the request stays the same in this run and in the next
        $asked = $state->inProgress === null ? [] : [Message::user($state->inProgress)];
        $messages = [Message::system($system), ...$summary, ...$state->history, ...$asked, ...$this->contextMessages($state), ...$tail];
        $state->sentMessages = count($this->transcript->runMessages($state->run->id));
        $closing = $closingPrompt !== null;
        $state->shape = new RequestShape(
            $closing ? RequestKind::Closing : ($tail !== [] || $state->lessReasoning ? RequestKind::Once : RequestKind::Turn),
            count($summary) + count($state->history),
            count($tail) + ($closing ? 1 : 0),
            $summary !== [],
            $closing ? null : $state->predicted,
            $closing ? null : $state->anchored,
        );
        if ($closingPrompt !== null) {
            $messages[] = Message::user($closingPrompt);
        }
        // spec: brief/models.md#усилие-мышления — the part's effort, then the role's in the context of the run, then the
        //       role's setting, then the common one; a retry of an empty answer thinks less
        $run = $state->run;
        $effort = $state->lessReasoning ? 'low' : ($this->efforts === null
            ? $this->reasoningEffort
            : $this->efforts->effective($run->reasoningEffort, $run->role ?? ModelRole::MAIN, EffortScope::parse($run->effortScope)));
        return new ChatRequest($model, $messages, $tools, $maxTokens, reasoningEffort: $effort, extra: self::cacheKey($model, $state->run->conversationId));
    }

    /**
     * Whether an empty answer is asked again. Each retry bills the whole input once more, so a costly one is retried
     * once, and two answers in a row with no output at all from the same model are not retried: the model switches if
     * it can. An answer that went to reasoning is asked again with less of it.
     *
     * ref: references/hermes-agent/agent/empty_response_guard.py@e96221fa:L1-L30, L157-L237 (deterministic_empty,
     *      empty_retry_budget) — the signature of model, provider and finish, zero output and reasoning proven by usage,
     *      a budget of 1 over $0.25; here the cost is the one the provider reported, and a reasoning-only empty answer
     *      lowers the effort of the retry instead of being left to the prefill path
     */
    private function retryEmpty(RunState $state, \Mercurius\Llm\ChatResponse $response): bool {
        $usage = $response->usage;
        $nothing = $usage->inputTokens > 0 && $usage->outputTokens + $usage->reasoningTokens === 0;
        $state->emptyStreak[] = $nothing ? $response->model . '|' . $response->finishReason->value : null;
        $state->lessReasoning = $usage->reasoningTokens > 0;
        $streak = $state->emptyStreak;
        if (count($streak) >= 2 && !in_array(null, $streak, true) && count(array_unique($streak)) === 1) {
            $this->logger->notice('The same empty answer twice: not asked again', ['run' => $state->run->id, 'model' => $response->model]);
            if ($this->switchModel($state)) {
                $state->emptyRetries = 0;
                $state->emptyStreak = [];
                return true;
            }
            return false;
        }
        $budget = ($usage->costUsd ?? 0.0) >= self::COSTLY_EMPTY_USD ? 1 : self::MAX_EMPTY_RETRIES;
        if ($state->emptyRetries >= $budget) {
            return false;
        }
        $state->emptyRetries++;
        return true;
    }

    /**
     * The next calls of the run get a higher response limit; false when there is nowhere to raise it, or the window and
     * the budget would cut the higher one down to what was sent already.
     *
     * spec: brief/agent-loop.md#обрыв-ответа-по-пределу
     * ref: references/hermes-agent/agent/turn_truncation.py@e96221fa:L396-L428 (_retry_truncated_tool_call) — up to 4 times
     */
    private function raiseLimit(RunState $state): bool {
        if ($state->limitRaises >= ResponseLimit::RAISES) {
            return false;
        }
        $state->limitRaises++;
        $base = $this->baseLimit($state);
        $next = ResponseLimit::raised($base, $state->responseLimit ?? $base, $state->limitRaises, $this->modelLimit($state));
        if ($next === null || ($this->limitFor($state, $next) ?? 0) <= $state->sentLimit) {
            return false;
        }
        $state->responseLimit = $next;
        try {
            $this->runs->keepResponseLimit($state->run->id, $next);
        } catch (Throwable $e) {
            $this->logger->warning('The raised response limit was not kept', ['run' => $state->run->id, 'error' => $e::class]);
        }
        $this->logger->notice('The answer was cut at its limit; asked again with a higher one', ['run' => $state->run->id, 'limit' => $next, 'try' => $state->limitRaises]);
        return true;
    }

    /**
     * No limit holds the call: the model is told to split it, twice at most; false — told already.
     *
     * ref: references/hermes-agent/agent/conversation_loop.py@e96221fa:L1008-L1020 (_get_continuation_prompt) — the hint to
     *      make several smaller calls, there for a broken stream
     */
    private function tellToSplit(RunState $state, string $name): bool {
        if ($state->splitHints >= self::SPLIT_HINTS) {
            return false;
        }
        $state->splitHints++;
        // the model wrote the name: only one the run knows goes back into the request
        $state->splitCall = mb_strlen($name) <= 64 && $this->registry->get($name) !== null && $this->registry->allows($state->policy, $name) ? $name : '';
        return true;
    }

    /** One switch per run to another model; false when there is none. */
    private function switchModel(RunState $state): bool {
        if ($this->fallback === null || $state->switched) {
            return false;
        }
        // spec: brief/models.md#переход-при-сбое-сети — a model chosen for the chat is the only one asked
        if ($this->chosenModel !== null && ($this->chosenModel)($state->run->conversationId)) {
            $this->logger->notice('The model chosen for the chat failed; no other is asked', ['run' => $state->run->id, 'model' => $state->model ?? $state->run->model]);
            return false;
        }
        // the same provider behind a broken connection is the same broken road
        $network = in_array($state->lastError, [ErrorKind::Network, ErrorKind::Timeout], true);
        $next = $this->fallback->next($state->model ?? $state->run->model, $state->run->conversationId, $state->run->id, $network);
        if ($next === null) {
            return false;
        }
        $state->switched = true;
        $state->creditLimit = null;
        $from = $state->model ?? $state->run->model;
        $state->model = $next;
        $this->runs->switchModel($state->run->id, $next);
        // another model counts tokens in its own way, those of the prompt and the tools too
        $this->runs->resetAnchor($state->run->id);
        $state->fixed = $this->fixedBefore($state);
        // spec: brief/agent-loop.md#смена-модели-беседы — the note belongs to the run: the stand-in reads who it is in the
        // very request it answers, and later runs learn this one answer came from another model
        try {
            $this->transcript->appendUser($state->run->conversationId, $state->run->id, \OpenCCK\App\Agent\Model\ModelChangeNote::forRun($from, $next), null, \OpenCCK\Domain\Agent\MessageView::system());
        } catch (Throwable $e) {
            $this->logger->warning('The note of a new model was not kept', ['run' => $state->run->id, 'error' => $e::class]);
        }
        $state->run = $this->runs->find($state->run->id) ?? $state->run;
        return true;
    }

    /**
     * OpenAI routes requests with the same key to the same cache: the conversation names its prefix.
     *
     * ref: references/hermes-agent/agent/auxiliary_client.py@e96221fa:L1481-L1497 — a key scoped by the conversation,
     *      only where the endpoint takes it; hermes also hashes the static prefix, here the conversation alone is the scope
     *
     * @return array<string, mixed>
     */
    private static function cacheKey(string $model, int $conversationId): array {
        return ProviderProfile::cacheFor(ModelRef::parse($model)) === PromptCache::Key ? ['prompt_cache_key' => 'conversation-' . $conversationId] : [];
    }

    /**
     * Streams one model call; null when the model failed or ran out of its seconds. Spend is settled and recorded
     * either way. The seconds bound the call itself: a provider that keeps the connection alive with keep-alive
     * comments but never answers would otherwise hold the run until the HTTP transfer timeout.
     */
    private function callModel(RunState $state, ChatRequest $request, int $reserved, float $seconds): ?ChatResponse {
        $started = ($this->clock)();
        $cancellation = new CompositeCancellation($state->cancellation, new TimeoutCancellation($seconds));
        $state->streamBegan = false;
        $state->streamed = '';
        try {
            $response = null;
            foreach ($this->llm->stream($request, $cancellation) as $event) {
                $state->streamBegan = true;
                if ($event instanceof TextDelta) {
                    $state->streamed .= $event->text;
                    $this->turnTokens?->wrote($state->run->id, $event->text);
                    $state->observer->textDelta($state->run, $event->text);
                } elseif ($event instanceof StreamEnd) {
                    $response = $event->response;
                }
            }
            if ($response === null) {
                throw new LlmException(ErrorKind::Network, 'Stream ended without a final event');
            }
        } catch (CancelledException $e) {
            if ($state->cancellation->isRequested()) {
                $this->runs->settle($state->run->id, $reserved, 0);
                $this->events->modelCalled($state->run->id, 'agent', $request, null, 'cancelled', ($this->clock)() - $started);
                // spec: brief/operations.md#расход-что-знает-агент — a provider may charge for a call broken off
                $this->record($state, $request->model, null, 'cancelled', $started, new Usage());
                throw $e;
            }
            $seen = $this->observe($state, $request, null, $started);
            $this->events->modelCalled($state->run->id, 'agent', $request, null, ErrorKind::Timeout->value, ($this->clock)() - $started);
            $state->lastError = ErrorKind::Timeout;
            $this->logger->warning('Model call ran out of time', ['run' => $state->run->id, 'seconds' => round($seconds, 1)]);
            $this->settle($state, $reserved, new Usage());
            $this->record($state, $request->model, null, ErrorKind::Timeout->value, $started, new Usage(), $seen);
            return null;
        } catch (LlmException $e) {
            $seen = $this->observe($state, $request, null, $started);
            $this->events->modelCalled($state->run->id, 'agent', $request, null, $e->kind->value, ($this->clock)() - $started);
            $state->lastError = $e->kind;
            $state->affordable = ResponseLimit::affordable($e->getMessage());
            // the words of the provider say what it refused: without them a rejected request cannot be told from another
            $this->logger->error('Model call failed', ['run' => $state->run->id, 'model' => $request->model, 'kind' => $e->kind->value, 'status' => $e->status, 'why' => mb_substr(\OpenCCK\App\Agent\Tool\Guard\SecretMasker::mask($e->getMessage()), 0, 500)]);
            $this->settle($state, $reserved, new Usage());
            $this->record($state, $request->model, null, $e->kind->value, $started, new Usage(), $seen);
            return null;
        } catch (Throwable $e) {
            $this->logger->error('Model call failed', ['run' => $state->run->id, 'error' => $e::class]);
            $this->events->modelCalled($state->run->id, 'agent', $request, null, 'unknown', ($this->clock)() - $started);
            $this->settle($state, $reserved, new Usage());
            $this->record($state, $request->model, null, 'unknown', $started, new Usage());
            return null;
        } finally {
            $this->turnTokens?->called($state->run->id);
        }
        $state->lastError = null;
        $state->affordable = null;
        $state->lastRequest = $request;
        $state->lastUsage = $response->usage;
        $state->fixed = self::measured($state, $request, $response->usage) ?? $state->fixed;
        $seen = $this->observe($state, $request, $response->usage, $started);
        $state->fixed = $this->segment($state, $response->usage, $seen) ?? $state->fixed;
        $this->events->modelCalled($state->run->id, 'agent', $request, $response, null, ($this->clock)() - $started, $seen?->notes() ?? []);
        $this->settle($state, $reserved, $response->usage);
        $this->record($state, $response->model !== '' ? $response->model : $request->model, $response->finishReason->value, null, $started, $response->usage, $seen);
        return $response;
    }

    private bool $fixedSegment = false;

    /** The size of the prompt and the tools as a segment and not as a share of the request. */
    public function useFixedSegment(): void {
        $this->fixedSegment = true;
    }

    /**
     * The segment of the prompt and the tools; null — it is not measured this way. Once measured by two requests it holds
     * until the tools, the prompt or the model change.
     *
     * spec: brief/agent-loop.md#постоянная-часть-отрезком
     */
    private function segment(RunState $state, Usage $usage, ?RequestObservation $seen): ?int {
        $tokens = $usage->promptTokens();
        if (!$this->fixedSegment || $tokens <= 0 || $seen === null || $seen->fpTools === null || $seen->fpSystem === null) {
            return null;
        }
        $of = $seen->requestModel . "\0" . $seen->fpTools . $seen->fpSystem;
        if ($state->segment !== null && $state->segmentOf === $of) {
            return $state->segment;
        }
        try {
            $before = $this->calls->sizes($state->run->conversationId, $seen->requestModel, $seen->fpTools, $seen->fpSystem);
        } catch (Throwable $e) {
            $this->logger->warning('The sizes of the requests before are not known', ['run' => $state->run->id, 'error' => $e::class]);
            return null;
        }
        $segment = FixedSegment::of([['tokens' => $tokens, 'chars' => $seen->msgAscii + $seen->msgOther], ...$before]);
        $state->segmentOf = $of;
        $state->segment = $segment->measured ? $segment->tokens : null;
        return $segment->tokens;
    }

    private function observe(RunState $state, ChatRequest $request, ?Usage $usage, float $started): ?RequestObservation {
        return $this->requests?->observe($state->run->conversationId, $request, $state->shape, $usage, ($this->clock)() - $started);
    }

    private function settle(RunState $state, int $reserved, Usage $usage): void {
        $prompt = $usage->promptTokens();
        // a call that failed told no size: what the last one counted stays true
        $this->runs->settle($state->run->id, $reserved, self::budgetTokens($usage), $prompt > 0 ? $prompt : null, $prompt > 0 ? $state->sentMessages : null);
        $state->run = $this->runs->find($state->run->id) ?? $state->run;
    }

    private const CACHE_WRITE_WEIGHT = 2;

    /**
     * What a call takes from the token budget of a run: input read from the cache weighs a tenth, input written to it twice
     * (providers charge a write above ordinary input, and a run that writes its history anew each turn is the one that must
     * stop), the rest in full. The references count no weight of a write.
     *
     * Each turn sends the whole history again; served from the cache it costs providers about a tenth, so counting it
     * in full would end a long run long before its turns.
     *
     * spec: brief/agent-loop.md#лимиты — tokens read from the cache count at a tenth
     */
    public static function budgetTokens(Usage $usage): int {
        $cached = max(0, $usage->cacheReadTokens);
        return max(0, $usage->inputTokens) + self::CACHE_WRITE_WEIGHT * max(0, $usage->cacheWriteTokens) + max(0, $usage->outputTokens) + intdiv($cached + 9, 10);
    }

    /** The run waits for the owner: saved as waiting, no final message — the decision resumes it. */
    private function pause(RunState $state): Run {
        $this->flushTime($state);
        $this->runs->setStatus($state->run->id, RunStatus::WaitingApproval);
        $paused = $this->runs->find($state->run->id) ?? $state->run;
        $where = $this->cardWhere === null ? null : ($this->cardWhere)($paused->id);
        $state->observer->waiting($paused, $where === null ? t('agent.agent_loop.zhdu_podtverzhdeniya_vladeltsa') : sprintf(t('agent.agent_loop.zhdu_podtverzhdeniya_mesto'), $where));
        $this->logger->info('Run waits for approval', ['run' => $state->run->id]);
        return $paused;
    }

    /** The answer says the agent has no such ability or does not know the thing by its name: worth a look in self_info first. */
    private static function deniesAbility(string $text): bool {
        $lower = mb_strtolower($text);
        foreach ([...array_diff(self::DENIAL_MARKERS, self::IMPERSONAL_MARKERS), ...self::UNKNOWN_MARKERS] as $marker) {
            if (str_contains($lower, $marker)) {
                return true;
            }
        }
        if (preg_match(self::UNKNOWN_NAME, $lower) === 1 || preg_match(self::CANNOT_ACT, str_replace('’', "'", $lower)) === 1) {
            return true;
        }
        // spec: brief/agent-loop.md#знания-агента-о-себе — «спирт туда лить нельзя» is an answer about the world, not a denial of
        //       an ability: an impersonal word counts only in a sentence where the agent speaks of itself
        foreach (preg_split('~[.!?\n]+~u', $lower) ?: [] as $sentence) {
            foreach (self::IMPERSONAL_MARKERS as $marker) {
                if (str_contains($sentence, $marker) && preg_match(self::ABOUT_ITSELF, $sentence) === 1) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Whether the run has called a tool of this name. */
    private function called(int $runId, string $name): bool {
        try {
            foreach ($this->transcript->runEntries($runId) as $entry) {
                foreach ($entry->message->toolCalls as $call) {
                    if ($call->name === $name) {
                        return true;
                    }
                }
            }
        } catch (Throwable) {
            return true;
        }
        return false;
    }

    /**
     * The answer promises that the agent itself will come back to the work later: in one sentence a verb of the agent's
     * own future action and a word of a later time («через несколько минут проверю», «напишу, когда будет готово»,
     * «I'll check back later»). Words about how long something takes are not a promise.
     */
    private static function promisesLater(string $text): bool {
        foreach (preg_split('~(?<=[.!?…])\s+|\n+~u', mb_strtolower($text)) ?: [] as $sentence) {
            if (preg_match(self::LATER_ACT, $sentence) === 1 && preg_match(self::LATER_TIME, $sentence) === 1) {
                return true;
            }
        }
        return false;
    }

    /** The answer reports a done action in the form of the system note instead of calling a tool. */
    private static function reportsAnAction(string $text): bool {
        foreach (self::ACTION_MARKERS as $marker) {
            if (str_contains($text, $marker)) {
                return true;
            }
        }
        return false;
    }

    private function saveAnswer(RunState $state, string $text): void {
        try {
            // the answer stays what the model wrote (jobs and reports read it); the note follows it as a system note, not
            // as words of the agent: a note in the agent's own voice was copied by the model instead of calling a tool
            $this->transcript->appendAssistant($state->run->conversationId, $state->run->id, $text, []);
            $note = $this->actionsNote($state->run->id, $state->policy);
            if ($note !== '') {
                $this->transcript->appendUser($state->run->conversationId, $state->run->id, $note, null, \OpenCCK\Domain\Agent\MessageView::system());
            }
            $pages = $this->pagesNote($state->run->id);
            if ($pages !== '') {
                $this->transcript->appendUser($state->run->conversationId, $state->run->id, $pages, null, \OpenCCK\Domain\Agent\MessageView::system());
            }
        } catch (Throwable $e) {
            $this->logger->error('Could not save the final answer', ['run' => $state->run->id, 'error' => $e::class]);
        }
    }

    /**
     * The pages the run left open in the browser, the last of each profile, kept with its answer: later runs see earlier
     * ones without their tool rounds and would not know where the work stopped. Secrets in an address are masked.
     *
     * spec: brief/agent-loop.md#страницы-браузера-в-истории
     */
    private function pagesNote(int $runId): string {
        $calls = [];
        $pages = [];
        try {
            foreach ($this->transcript->runEntries($runId) as $entry) {
                foreach ($entry->message->toolCalls as $call) {
                    $calls[$call->id] = $call;
                }
                $call = $entry->message->toolCallId === null ? null : ($calls[$entry->message->toolCallId] ?? null);
                if ($call === null || $call->name !== self::BROWSER || preg_match('~https?://[^\s<>"\']+~u', $entry->message->content, $found) !== 1) {
                    continue;
                }
                /** @var mixed $args */
                $args = json_decode($call->argumentsJson, true);
                /** @var mixed $profile */
                $profile = is_array($args) ? ($args['profile'] ?? null) : null;
                $profile = is_string($profile) && $profile !== '' ? mb_substr($profile, 0, 32) : 'main';
                unset($pages[$profile]);
                $pages[$profile] = mb_substr(\OpenCCK\App\Agent\Tool\Guard\SecretMasker::mask($found[0]), 0, 300);
            }
        } catch (Throwable $e) {
            $this->logger->warning('Pages of the run were not listed', ['run' => $runId, 'error' => $e::class]);
        }
        $lines = [];
        foreach (array_slice($pages, -3, null, true) as $profile => $url) {
            $lines[] = $profile . ' — ' . $url;
        }
        return $lines === [] ? '' : sprintf(t('agent.agent_loop.pages_note'), implode('; ', $lines));
    }

    /**
     * What the run did, kept with its answer. Later runs see earlier ones without their tool rounds, so without this note
     * the model doubts its own actions and repeats them (a message sent twice, a card shown twice). Reads are left out.
     *
     * spec: brief/agent-loop.md#заметка-о-действиях
     */
    private function actionsNote(int $runId, ?MemberPolicy $policy = null): string {
        // spec: brief/skills-mcp.md#процессы-и-реестр-инструментов-по-контекстам — a tool of the run's context counts too
        return ActionsNote::of($this->callsOf($runId), fn(string $name): ?Tool\Tool => $this->registry->get($name, $policy));
    }

    /** @return list<\OpenCCK\Domain\Agent\StoredToolCall> */
    private function callsOf(int $runId): array {
        try {
            return $this->transcript->calls($runId);
        } catch (Throwable $e) {
            $this->logger->warning('Actions of the run were not listed', ['run' => $runId, 'error' => $e::class]);
            return [];
        }
    }

    /**
     * After a limit the model gets one call to sum up; other stops get a short explanation.
     *
     * ref: references/hermes-agent/agent/turn_iteration_prep.py@e96221fa:L406-L416 — the grace call after the budget ends
     */
    private function finish(RunState $state, StopReason $reason): Run {
        $run = $state->run;
        if ($state->partial !== '' && $reason !== StopReason::Answered) {
            // The fragment was already on the owner's screen: a stop keeps it instead of a bare report.
            $this->saveAnswer($state, $state->partial);
            $text = $state->partial . $this->report($state, $reason);
        } elseif ($reason === StopReason::Answered) {
            $messages = $this->transcript->runMessages($run->id);
            $text = $state->finalText ?? ($messages === [] ? '' : $messages[array_key_last($messages)]->content);
            $text = trim($text) === '' ? t('agent.agent_loop.model_vernula_pustoy_otvet') : $text;
        } elseif ($reason->isLimit() || $reason === StopReason::LoopGuard) {
            // spec: brief/agent-loop.md#запасная-модель-и-ограничитель-зацикливания — a run stopped for repeating itself still tells what it found
            $summary = $this->closingSummary($state, $reason);
            if ($summary !== null) {
                $this->saveAnswer($state, $summary);
            }
            $text = $summary ?? t('agent.agent_loop.itog_podvesti_ne_udalos');
            $text .= $this->report($state, $reason);
        } else {
            $text = t('agent.agent_loop.ne_udalos_zavershit_zadachu') . $this->report($state, $reason);
            // Closes the task in the history: without an answer the next run would take it up again.
            $this->saveAnswer($state, $text);
        }

        $this->flushTime($state);
        $this->runs->finish($run->id, $reason->status(), $reason);
        $final = $this->runs->find($run->id) ?? $run;
        $this->events->runFinished($run->id, $reason->status()->value, $reason->value, $final->activeMs);
        $state->observer->finished($final, $text, $reason);
        $this->logger->info('Run finished', ['run' => $run->id, 'reason' => $reason->value, 'turns' => $final->turns, 'tokens' => $final->tokensUsed]);
        return $final;
    }

    /**
     * The closing words of the model; null — none came in two tries. The request describes the tools of the run, so that
     * it repeats the turns before it and is read from the prompt cache, but no call of the answer is run or saved.
     *
     * spec: brief/agent-loop.md#закрывающий-запрос
     * ref: references/hermes-agent/agent/chat_completion_helpers.py@e96221fa:L2193-L2203 (_summary_text), L2234-L2239,
     *      L2285-L2296 (_chat_summary_attempt) — the same tools, calls dropped, an empty summary asked once more; here the
     *      second request says that no tool runs, and the tools go on every path: in hermes the one of Anthropic has none
     */
    private function closingSummary(RunState $state, StopReason $reason): ?string {
        $prompt = sprintf(t('agent.agent_loop.limit_summary'), $reason->label());
        foreach ([$prompt, $prompt . ' ' . t('agent.agent_loop.closing_no_tools')] as $words) {
            $response = $this->callModel($state, $this->request($state, $this->offered($state), min(self::SUMMARY_TOKENS, $this->baseLimit($state)), $words), 0, self::SUMMARY_SECONDS);
            if ($response === null) {
                // the words that came before the time ran out are worth more than none
                return trim($state->streamed) === '' ? null : rtrim($state->streamed) . t('agent.agent_loop.summary_cut');
            }
            if ($response->toolCalls !== []) {
                $this->logger->notice('The closing answer called tools; not run', ['run' => $state->run->id, 'calls' => count($response->toolCalls)]);
            }
            if (trim($response->text) !== '') {
                return $response->finishReason === FinishReason::Length ? rtrim($response->text) . t('agent.agent_loop.summary_cut') : $response->text;
            }
        }
        return null;
    }

    /** /stop: calls without a result are closed as interrupted, the run is stopped. */
    private function stop(RunState $state): Run {
        foreach ($this->transcript->pendingCalls($state->run->id) as $call) {
            $this->transcript->appendToolResult($state->run->conversationId, $state->run->id, $call->callId, ToolCallStatus::Interrupted, t('agent.agent_loop.ostanovleno_vladeltsem'));
        }
        // Closes the task in the history, so the next run does not take a stopped task up again.
        $this->saveAnswer($state, \Mercurius\I18n\t(self::STOPPED_NOTE));
        $this->flushTime($state);
        $this->runs->finish($state->run->id, StopReason::Stopped->status(), StopReason::Stopped);
        $final = $this->runs->find($state->run->id) ?? $state->run;
        $this->events->runFinished($state->run->id, 'stopped', StopReason::Stopped->value, $final->activeMs);
        $state->observer->finished($final, t('agent.agent_loop.ostanovleno'), StopReason::Stopped);
        $this->logger->info('Run stopped', ['run' => $state->run->id]);
        return $final;
    }

    private function report(RunState $state, StopReason $reason): string {
        $run = $this->runs->find($state->run->id) ?? $state->run;
        return sprintf(
            t('agent.agent_loop.ostanovleno_hodov_tokenov_vremya_s'),
            $reason->label(),
            $run->turns,
            $run->limits->maxTurns,
            $run->tokensUsed,
            $run->limits->tokenBudget,
            (int) round($this->elapsedMs($state) / 1000),
            $run->limits->runTimeout,
        );
    }

    private function elapsedMs(RunState $state): int {
        return $state->run->activeMs + (int) round((($this->clock)() - $state->flushedAt) * 1000.0);
    }

    private function flushTime(RunState $state): void {
        $now = ($this->clock)();
        $ms = (int) round(($now - $state->flushedAt) * 1000.0);
        if ($ms > 0) {
            $this->runs->addActiveTime($state->run->id, $ms);
        }
        $state->flushedAt = $now;
        $state->run = $this->runs->find($state->run->id) ?? $state->run;
    }

    private function record(RunState $state, string $model, ?string $finishReason, ?string $errorKind, float $started, Usage $usage, ?RequestObservation $seen = null): void {
        try {
            $this->calls->record(new LlmCall(
                conversationId: $state->run->conversationId,
                runId: $state->run->id,
                purpose: 'agent',
                model: (string) ModelRef::parse($model),
                finishReason: $finishReason,
                errorKind: $errorKind,
                inputTokens: max(0, $usage->inputTokens),
                outputTokens: max(0, $usage->outputTokens),
                cacheReadTokens: max(0, $usage->cacheReadTokens),
                cacheWriteTokens: max(0, $usage->cacheWriteTokens),
                reasoningTokens: max(0, $usage->reasoningTokens),
                costUsd: $errorKind === null ? $usage->costUsd : $this->cost?->of($model, $usage),
                durationMs: max(0, (int) round((($this->clock)() - $started) * 1000.0)),
                // spec: brief/network.md#принимающая-сторона — the spend of a peer's model is the peer's
                remoteUsd: $usage->remoteUsd,
                remoteTokens: str_starts_with($model, 'peer-') ? $usage->totalTokens() : null,
                // spec: brief/agent-loop.md#объём-беседы-и-порог-сжатия
                fixedTokens: $errorKind === null ? $state->fixed : null,
                observation: $seen,
            ));
        } catch (Throwable $e) {
            $this->logger->error('Could not record model usage', ['error' => $e::class]);
        }
    }

    /** @param list<Message> $messages */
    private static function chars(array $messages): int {
        $chars = 0;
        foreach ($messages as $message) {
            $chars += mb_strlen($message->content);
            foreach ($message->toolCalls as $call) {
                $chars += mb_strlen($call->argumentsJson) + mb_strlen($call->name);
            }
        }
        return $chars;
    }

    private static function isShutdown(Throwable $e): bool {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof ShutdownException) {
                return true;
            }
        }
        return false;
    }
}
