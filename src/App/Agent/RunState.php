<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent;

use Amp\Cancellation;
use Mercurius\Llm\Message;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Entity\Member;

/**
 * Everything one run's turns share. Phases read and update it instead of passing locals around.
 *
 * ref: references/hermes-agent/agent/conversation_loop.py@e96221fa:L1463-L1543 (_LoopState) — one state object for all phases
 */
final class RunState {
    public readonly LoopGuard $guard;
    /** turns in a row whose calls were all invalid */
    public int $invalidTurns = 0;
    /** @var int<0, max> times the response limit was raised since the last round of tools; spec: brief/agent-loop.md#обрыв-ответа-по-пределу */
    public int $limitRaises = 0;
    /** @var positive-int|null the response limit a cut answer raised for the rest of the run; null — the usual one */
    public ?int $responseLimit;
    /** @var positive-int|null what the credit of a prepaid provider held, as its refusal of the last call said */
    public ?int $affordable = null;
    /** @var positive-int|null the limit held down to that credit for the rest of the run */
    public ?int $creditLimit = null;
    /** the response limit of the last call, as it was sent */
    public int $sentLimit = 0;
    /** times the model was told to split a call that fits into no limit */
    public int $splitHints = 0;
    /** the tool whose call is to be split, told with the next call only; empty — a name the run does not know */
    public ?string $splitCall = null;
    /** the text of the call that goes on or went last, as it came */
    public string $streamed = '';
    /** what this run was asked, once a compaction took it out of the messages; spec: brief/agent-loop.md#поручение-в-работе-после-сжатия */
    public ?string $inProgress = null;
    /** messages of the run there were when the last request was built: what its anchor covers */
    public int $sentMessages = 0;
    /** an irreversible call is waiting for the owner: the loop stops without finishing the run */
    public bool $paused = false;
    /** the provider said the context is too long once in this turn; the next time the run fails */
    public bool $overflowRetried = false;
    /** Text of an answer cut off by the output limit, continued by the next call. */
    public string $partial = '';
    public int $continuations = 0;
    public int $emptyRetries = 0;
    /** @var list<string|null> per empty answer of the streak: "model|finish" when usage proves no output at all, else null */
    public array $emptyStreak = [];
    /** the last empty answer went to reasoning: the retry asks for less of it */
    public bool $lessReasoning = false;
    /** an answer that reported an action in words without calling a tool, shown back once with a reminder */
    public ?string $textAction = null;
    public bool $textActionRetried = false;
    /** a [SILENT] answer after actions: the model is asked once to report them instead */
    public bool $silenceAfterActions = false;
    public bool $silenceRetried = false;
    /** spec: brief/agent-loop.md#напоминание-о-списке-дел — when the list of the run was last recalled, and the rounds so far */
    public ?\Mercurius\Todo\Reminder $todo = null;
    public int $todoTurn = 0;
    /** an answer that denied an ability without self_info, shown back once with a reminder to look */
    public ?string $selfCheck = null;
    public bool $selfCheckRetried = false;
    /** an answer that promised to come back later with nothing set to wake the agent, shown back once */
    public ?string $laterPromise = null;
    public bool $laterRetried = false;
    /** A call that broke mid-stream was repeated once. */
    public bool $streamRetried = false;
    /** The last call delivered at least one stream event before it failed. */
    public bool $streamBegan = false;
    /** The answer as delivered, when it was stitched from parts. */
    public ?string $finalText = null;
    /** The model after a switch on failure; null — the run's own. */
    public ?string $model = null;
    public bool $switched = false;
    /** @var array<string, string> the hash of a long result => the call that gave it first in this run */
    public array $seenResults = [];
    /**
     * Calls the model keeps repeating for the same answer: LoopGuard::call() => true, the next one does not run.
     *
     * @var array<string, true>
     */
    public array $withheld = [];
    /** @var list<string>|null rare tools this run has in sight, decided once: a change breaks the prompt cache */
    public ?array $inSight = null;
    /** @var array<string, int> milliseconds each call of the turn took by itself: the results are saved together */
    public array $callMs = [];
    /** the request of the last call that went through and what it took */
    public ?\Mercurius\Llm\ChatRequest $lastRequest = null;
    public ?\Mercurius\Llm\Usage $lastUsage = null;
    /** how the last request was put together */
    public \OpenCCK\Domain\Agent\RequestShape $shape;
    /** tokens the next call is expected to take; whether that was counted from what the last call took */
    public ?int $predicted = null;
    public ?bool $anchored = null;
    /** tokens of the system prompt and the tools, measured by the last call of the model that went through */
    public ?int $fixed = null;
    /** the prompt and the tools measured by two requests, and what of: the model, the tools, the prompt */
    public ?int $segment = null;
    public string $segmentOf = '';
    /** the last model call failed with this kind */
    public ?\Mercurius\Llm\ErrorKind $lastError = null;
    /** clock value up to which active time is saved */
    public float $flushedAt;

    /**
     * @param list<Message> $history earlier runs after the summary
     */
    public function __construct(
        public Run $run,
        /** a tool the owner grants during the run joins it (request_tool) */
        public MemberPolicy $policy,
        public readonly Member $member,
        public readonly RunObserver $observer,
        public readonly Cancellation $cancellation,
        public readonly string $systemPrompt,
        public array $history,
        float $now,
        /** summary of the compacted early part, sent right after the system prompt */
        public ?string $summary = null,
        /** id of the last compacted message: only later ones go to the model */
        public int $uptoId = 0,
        /** the history holds as many messages as are read at once; spec: brief/agent-loop.md#начало-истории */
        public bool $historyFull = false,
    ) {
        $this->responseLimit = $run->responseLimit;
        $this->guard = new LoopGuard($run->loopHistory);
        $this->flushedAt = $now;
        $this->shape = new \OpenCCK\Domain\Agent\RequestShape();
    }
}
