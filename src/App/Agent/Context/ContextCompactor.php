<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Context;

use OpenCCK\App\Agent\MemberWords;
use OpenCCK\Domain\Agent\MessageView;
use OpenCCK\Domain\Agent\UserLine;
use Amp\Cancellation;
use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\DeferredCancellation;
use Amp\TimeoutCancellation;
use Closure;
use DateTimeImmutable;
use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\ChatResponse;
use Mercurius\Llm\LlmClient;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\FinishReason;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\Message;
use Mercurius\Llm\MessageRole;
use Mercurius\Llm\StreamEnd;
use Mercurius\Llm\Usage;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Agent\Trace\RunEvents;
use OpenCCK\App\Agent\Trace\NullRunEvents;
use OpenCCK\Domain\Agent\CacheMissCause;
use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Agent\Compaction;
use OpenCCK\Domain\Agent\TranscriptEntry;
use OpenCCK\Domain\Entity\LlmCall;
use OpenCCK\Domain\Repository\ConversationRepository;
use OpenCCK\Domain\Repository\LlmCallRepository;
use OpenCCK\Domain\Repository\RunRepository;
use OpenCCK\Domain\Repository\TranscriptRepository;
use Psr\Log\LoggerInterface;
use Revolt\EventLoop;
use Throwable;

use function Mercurius\I18n\t;

/**
 * Keeps the context of a run under the threshold of the model's window. First, without a model: old tool results
 * outside the protected tail are cut to 200 characters. If that is not enough, the middle is summarised by the cheap
 * model. Nothing is deleted: shortened texts and the summary live next to the originals.
 *
 * spec: brief/agent-loop.md#сжатие-контекста
 * ref: references/hermes-agent/agent/context_compressor.py@e96221fa:L3277 (_prune_old_tool_results) — prune long tool
 *      results outside the tail first, without a model; hermes drops the text, we keep 200 characters and the path
 *      of a spilled result
 * ref: references/hermes-agent/agent/context_compressor.py@e96221fa:L4422-L4430 (_align_boundary_backward) — the
 *      tail never starts with a tool result: the boundary moves back to the call that produced it
 */
final class ContextCompactor {
    private const PRUNE_ABOVE = 200;
    /** characters of one message the model of the summary gets: all of it, or its beginning and its end */
    private const MESSAGE_MAX = 6000;
    private const MESSAGE_HEAD = 4000;
    private const MESSAGE_TAIL = 1500;
    /**
     * characters of all messages a summary is written from: with many of them each is shown shorter. A model with a big
     * window reads more, up to INPUT_MOST: a conversation compacted at hundreds of thousands of tokens would be told by
     * a line of each message.
     *
     * ref: references/hermes-agent/agent/context_compressor.py@e96221fa:L835-L838 (_SUMMARY_INPUT_MAX_CHARS) — one number
     *      there; here it grows with the window of who writes
     */
    private const INPUT_MAX = 160_000;
    private const INPUT_MOST = 1_200_000;
    /** messages of earlier runs a summary reads at most: all there are after the boundary, not only those of a request */
    private const HISTORY_ALL = 2000;
    /** a message is never shown shorter than this, however many there are: HISTORY_ALL of them make INPUT_MAX */
    private const MESSAGE_LEAST = 80;
    /** characters of the request in progress repeated after a compaction; a small window gives it a quarter of itself */
    private const IN_PROGRESS_MAX = 16_000;
    /** a message of it is never shown shorter than this: with less room it is only counted */
    private const IN_PROGRESS_LEAST = 400;
    /** characters of what people said that stand next to a summary, of them for the earliest messages, and of one message */
    private const SAID_MAX = 24_000;
    private const SAID_EARLY = 4000;
    private const SAID_MESSAGE = 4000;
    /** a part smaller than this share of the protected tail is not worth a summary */
    private const WORTH = 4;
    /** Seconds to wait after the 1st, 2nd and 3rd failed summary in a row; after the 3rd the stub is used. */
    private const BACKOFF = [60, 300, 900];
    /**
     * The summary is read as a stream: seconds without a word of it after which the model is taken for a dead one, and
     * seconds a model that does write may take. An answer asked for whole looked like silence to the connection, which
     * broke off a long summary at its ninety seconds and began it anew.
     *
     * ref: references/hermes-agent/agent/auxiliary_client.py@e96221fa:L403-L405 (_AUX_STREAM_NO_PROGRESS_TIMEOUT_SECONDS),
     *      L1115-L1153 (_CodexStreamGuard) — the same 60 s between the words; the ceiling there is ten minutes, here half
     *      of it, since the person waits for the turn meanwhile
     */
    private const SILENCE_SECONDS = 60.0;
    private const TOTAL_SECONDS = 300.0;

    /** how long a cheap model that gave no summary is not asked for another: each time the person waits for it */
    private const REST = '+15 minutes';

    /** before the name of a model in $resting: asked over the request of the turn */
    private const TURN = 'turn:';

    /** what the last ensure() did */
    private ?CacheMissCause $change = null;

    /** @var array<string, DateTimeImmutable> cheap model, or the one of the turn => not asked before */
    private array $resting = [];

    /** @var Closure(): DateTimeImmutable */
    private readonly Closure $clock;

    /**
     * @param positive-int $window tokens of the model's window when $windowOf is not given or does not know the model
     * @param non-empty-string $cheapModel model of the summary when $cheapModelOf is not given
     * @param (Closure(): DateTimeImmutable)|null $clock
     * @param (Closure(string): int)|null $windowOf window of a model, from the model catalog
     * @param (Closure(): string)|null $cheapModelOf the model of the cheap role as of now
     * @param (Closure(int): PointInForce)|null $pointOf the compaction point a conversation goes by; null — the default
     * @param string|null $instructions instructions of the summary from the built-in skill `context-compact`; null —
     *        the built-in text
     * @param (Closure(): ?string)|null $effortOf the thinking effort of the cheap role as of now: left to the model, a
     *        thinking one spent most of its time on it
     * @param float $silenceSeconds seconds without a word of the summary after which its model is given up
     * @param float $totalSeconds seconds one model may take for a summary with all its repeats
     * @param (Closure(string): int)|null $fullWindowOf the real window of a model, where $windowOf gives the volume a
     *        conversation may hold; null — the same
     */
    public function __construct(
        private readonly LlmClient $llm,
        private readonly TranscriptRepository $transcript,
        private readonly ConversationRepository $conversations,
        private readonly RunRepository $runs,
        private readonly LlmCallRepository $calls,
        private readonly int $window,
        private readonly string $cheapModel,
        private readonly LoggerInterface $logger,
        ?Closure $clock = null,
        private readonly ?Closure $windowOf = null,
        private readonly ?Closure $cheapModelOf = null,
        private readonly RunEvents $events = new NullRunEvents(),
        private readonly ?Closure $pointOf = null,
        private readonly ?string $instructions = null,
        private readonly float $silenceSeconds = self::SILENCE_SECONDS,
        private readonly float $totalSeconds = self::TOTAL_SECONDS,
        private readonly ?Closure $effortOf = null,
        private readonly ?Closure $fullWindowOf = null,
    ) {
        $this->clock = $clock ?? static fn(): DateTimeImmutable => new DateTimeImmutable();
    }

    /**
     * Compacts the context of the run if its estimate reached the threshold, or always with $force (the provider
     * said the context is too long). True when what the model gets has changed; the run's anchor is reset then.
     *
     * @param positive-int $historyLimit
     * @param (Closure(): void)|null $began called when a model is about to be asked for a summary: that takes time
     * @param int $fixed tokens of the system prompt and the tools: they are in the estimate, and nothing here shortens them
     * @param bool $full the history holds as many messages as are read at once: a summary is due whatever their size,
     *        but no more often than a failed one may be tried again (spec: brief/agent-loop.md#начало-истории)
     * @param (Closure(string, positive-int): ChatRequest)|null $turn the request of the turn with an instruction as its last
     *        message and a limit of the answer (spec: brief/agent-loop.md#резюме-поверх-запроса-хода)
     * @param bool $wayBack the run can read what leaves the context: the summary and a cut result say how
     */
    public function ensure(Run $run, string $systemPrompt, int $historyLimit, int $estimate, bool $force = false, ?Cancellation $cancellation = null, ?Closure $began = null, int $fixed = 0, bool $full = false, ?Closure $turn = null, bool $wayBack = false): bool {
        // no other run can come between this line and the caller: the change is read right after the answer
        $this->change = $this->compact($run, $systemPrompt, $historyLimit, $estimate, $force, $cancellation, $began, $fixed, $full, $turn, $wayBack);
        return $this->change !== null;
    }

    /**
     * What the last ensure() that answered true did to the request: old tool results were cut, or a summary took the
     * place of the history.
     *
     * spec: brief/operations.md#наблюдение-запроса-и-причина-промаха-кеша
     */
    public function lastChange(): ?CacheMissCause {
        return $this->change;
    }

    /**
     * @param positive-int $historyLimit
     * @param (Closure(): void)|null $began
     * @param (Closure(string, positive-int): ChatRequest)|null $turn
     */
    private function compact(Run $run, string $systemPrompt, int $historyLimit, int $estimate, bool $force, ?Cancellation $cancellation, ?Closure $began, int $fixed, bool $full, ?Closure $turn, bool $wayBack): ?CacheMissCause {
        $in = $this->pointOf($run);
        $real = $this->fullWindowFor(self::modelOf($run));
        $former = $this->windowFor(self::modelOf($run));
        $window = ContextBudget::roomOf($in, $real, $former, $fixed);
        // spec: brief/agent-loop.md#точка-сжатия
        $threshold = ContextBudget::point($in, $real, $former, $fixed, $run->limits->tokenBudget);
        $critical = $in->value === null ? $fixed + ContextBudget::critical($window) : ContextBudget::critical($real);
        if (!$force && !$full && $estimate < $threshold) {
            return null;
        }
        $compaction = $this->conversations->compaction($run->conversationId);
        $now = ($this->clock)();
        $cooling = $compaction->cooldownUntil !== null && $now < $compaction->cooldownUntil;
        $full = $full && !$cooling && $compaction->failures < count(self::BACKOFF);
        if (!$force && !$full && $estimate < $threshold) {
            return null;
        }
        $entries = $this->entries($run, $historyLimit, $compaction);
        $tailStart = self::boundary($entries, ContextBudget::tail($window));
        $middle = array_slice($entries, 0, $tailStart);
        if ($middle === []) {
            return null;
        }
        if (!$force && !$full && self::sizes($middle) < intdiv(ContextBudget::tail($window), self::WORTH)) {
            // Over the threshold is the prompt with its tools or the tail, not this part: a summary of a few lines at
            // each step would free nothing and break the prompt cache.
            // ref: references/hermes-agent/agent/context_compressor.py@e96221fa:L3019-L3025 (_tripped) — hermes stops after
            //      two compactions that freed nothing; here such a compaction is not begun
            return null;
        }
        $uptoId = $middle[count($middle) - 1]->id;
        $read = $this->unsummarised($run, $compaction->uptoId, $uptoId);
        $given = $compaction->failures >= count(self::BACKOFF);
        if ($force) {
            // the request did not fit: whatever becomes of the summary, the old results go
            $this->cutOld($run, $middle, null, $wayBack);
        }
        if (!$cooling && !$given) {
            $body = $turn === null || $force ? null
                : $this->overTheTurn($run, $compaction->summary, $middle, $read, count($entries) - $tailStart, $estimate, $turn, $began, $cancellation);
            if ($body === null) {
                if ($began !== null) {
                    $began();
                }
                $body = $this->summarise($run, $compaction->summary, $this->originals($read), $window, $cancellation);
            }
            if ($body !== null) {
                return $this->keep($run, $compaction, $body, $uptoId, count($read), false, $wayBack);
            }
            $failures = $this->conversations->compactionFailed(
                $run->conversationId,
                $now->modify(sprintf('+%d seconds', self::BACKOFF[max(0, min($compaction->failures, 2))])),
            );
            $this->logger->warning('Context summary failed', ['run' => $run->id, 'failures' => $failures]);
        }
        if (!$force) {
            // No summary: old results are cut instead. Before a summary a cut only wrote the prompt cache anew for a
            // request that lived until the next line. Down to a quarter of the volume under the threshold and no further:
            // what the agent read last stays whole, and the next steps have room before the cache is broken again.
            // ref: references/hermes-agent/agent/context_compressor.py@e96221fa:L3277 (_prune_old_tool_results) — in hermes the
            //      cut is only the first phase of a compaction, there is none without a summary; here it is the way out
            $before = self::sizes($entries);
            $pruned = $this->cutOld($run, $middle, $estimate - $threshold + intdiv($window, 4), $wayBack);
            if ($pruned) {
                $entries = $this->entries($run, $historyLimit, $compaction);
                // The estimate of the caller counts the whole request, the tools offered too; the texts alone say less.
                $estimate = max($this->estimate($systemPrompt, ($this->summaryMessage($run->conversationId) ?? '') . ($this->inProgress($run) ?? ''), $entries), $estimate - max(0, $before - self::sizes($entries)));
            }
            // a stub is only for a request that does not fit without it
            if ($estimate < ($given ? $threshold : $critical)) {
                return $pruned ? CacheMissCause::Prune : null;
            }
        }
        return $this->keep($run, $compaction, $this->stub($compaction->summary, $read), $uptoId, count($read), true, $wayBack);
    }

    /** @param list<TranscriptEntry> $middle */
    private function cutOld(Run $run, array $middle, ?int $need, bool $wayBack): bool {
        if ($this->prune($middle, $need, $wayBack ? $run->conversationId : null) === 0) {
            return false;
        }
        $this->logger->info('Old tool results pruned', ['run' => $run->id]);
        // The anchor counted the old texts: from now on the estimate goes by characters until the next call.
        $this->runs->resetAnchor($run->id);
        return true;
    }

    /** Saves the summary with the message the model gets instead of everything up to $uptoId. */
    private function keep(Run $run, Compaction $compaction, string $body, int $uptoId, int $messages, bool $stubbed, bool $wayBack): CacheMissCause {
        $todo = $this->plan?->snapshot($run->conversationId);
        $body = $this->clean(trim($body));
        $message = $this->clean($this->compose($run->conversationId, $body, max($uptoId, $compaction->uptoId), $todo, $wayBack, $this->running === null ? '' : ($this->running)($run->conversationId)));
        $this->conversations->saveSummary($run->conversationId, $body, $uptoId, $message);
        if ($this->clean($message) !== $message || $this->clean($body) !== $body) {
            // a fact forgotten while the summary was being saved: the store was cleaned before it got there
            $this->conversations->saveSummary($run->conversationId, $this->clean($body), $uptoId, $this->clean($message));
        }
        if ($todo !== null) {
            $this->conversations->setTodoTold($run->conversationId, true);
        }
        $this->runs->resetAnchor($run->id);
        $this->logger->info('Context compacted', ['run' => $run->id, 'messages' => $messages, 'upto' => $uptoId, 'stub' => $stubbed]);
        return CacheMissCause::Compaction;
    }

    private ?\OpenCCK\App\Agent\ConversationTodoList $plan = null;
    private ?\OpenCCK\App\Memory\ForgottenTexts $forgotten = null;
    /** @var (\Closure(int): string)|null */
    private ?\Closure $running = null;

    /**
     * spec: brief/agent-loop.md#фоновые-команды — what goes in the background is told next to the summary
     *
     * @param \Closure(int): string $running the running commands of a conversation
     */
    public function useRunningCommands(\Closure $running): void {
        $this->running = $running;
    }

    /** spec: brief/memory.md#запись-сведения-о-людях-и-забывание — what was forgotten while a summary was written */
    public function useForgotten(\OpenCCK\App\Memory\ForgottenTexts $forgotten): void {
        $this->forgotten = $forgotten;
    }

    private function clean(string $text): string {
        return $this->forgotten?->apply($text) ?? $text;
    }

    /** spec: brief/agent-loop.md#список-дел-беседы — the plan as it is at the compaction goes next to the summary */
    public function usePlan(\OpenCCK\App\Agent\ConversationTodoList $plan): void {
        $this->plan = $plan;
    }

    /**
     * The message the model gets in place of the compacted part; null when nothing was compacted. It is written once,
     * with the summary, and sent as it is until the next compaction: built anew it followed the todo list and the
     * window of the model, and each change of theirs threw away the cache of the whole request.
     *
     * spec: brief/agent-loop.md#готовое-сообщение-резюме
     * ref: references/hermes-agent/agent/turn_context.py@e96221fa:L1429-L1435 — what was sent is repeated byte for byte
     */
    public function summaryMessage(int $conversationId): ?string {
        $compaction = $this->conversations->compaction($conversationId);
        if ($compaction->summary === null || $compaction->message !== null) {
            return $compaction->message;
        }
        // a summary written before its message was kept
        $message = $this->clean($this->compose($conversationId, $compaction->summary, $compaction->uptoId, $this->plan?->snapshot($conversationId)));
        if ($this->conversations->keepSummaryMessage($conversationId, $compaction->uptoId, $message)) {
            return $message;
        }
        return $this->conversations->compaction($conversationId)->message ?? $message;
    }

    /**
     * The reference-only header, the summary, then what people said in that part, word for word, in order — and the todo
     * list of that moment.
     *
     * ref: references/hermes-agent/agent/conversation_compression.py@e96221fa:L2974-L3000 (_fold_todo_snapshot) — the
     *      list is folded into the summary at the boundary of a compaction; here it says that it is of that moment,
     *      since the live list goes with the last message
     * ref: references/hermes-agent/agent/context_compressor.py@e96221fa:L997-L1003 — the way back to what was compacted is
     *      written by the code, not by the model
     */
    private function compose(int $conversationId, string $summary, int $uptoId, ?string $todo, bool $wayBack = false, string $running = ''): string {
        $room = min(self::SAID_MAX, intdiv($this->windowFor($this->conversations->meta($conversationId)?->model) * 4, 8));
        $said = self::said(array_values(array_filter(array_map(self::wordsOf(...), $this->transcript->userMessages($conversationId, 0, $uptoId)), static fn(string $words): bool => $words !== '')), $room);
        return \Mercurius\I18n\t(CompactionSummary::HEADER) . "\n\n" . $summary
            . ($said === '' ? '' : "\n\n" . \Mercurius\I18n\t(CompactionSummary::USERS) . "\n" . $said) . ($todo === null ? '' : "\n\n" . $todo) . ($running === '' ? '' : "\n\n" . $running)
            . ($wayBack ? "\n\n" . sprintf(\Mercurius\I18n\t('context.summary_prompt.way_back'), $conversationId, $uptoId) : '');
    }

    /**
     * What a message of the user's role gives to the list of what people said: their words, an assignment whole, nothing
     * for a note of the application. A row without its kind is read by its text.
     *
     * spec: brief/agent-loop.md#сжатие-контекста
     * ref: references/hermes-agent/agent/context_compressor.py@e96221fa:L958-L985 (_build_verbatim_user_section) — the
     *      lines of the application are left out; hermes knows them by their beginning, here by the kind of the message
     * ref: references/kimi-code/packages/agent-core-v2/src/agent/contextMemory/compactionHandoff.ts@a6ac07d:L190-L216
     *      (compactionUserMessageDisposition) — kept by where it came from; an assignment stays here
     */
    private static function wordsOf(UserLine $line): string {
        return trim(match ($line->kind) {
            MessageView::SYSTEM => '',
            MessageView::ASSIGNMENT => $line->content,
            default => $line->words ?? MemberWords::of($line->content),
        });
    }

    /**
     * The texts in order, within $room characters: the newest first, and a share for the earliest — what the work began
     * with is asked about as often as its end. A long one is shown by its beginning and its end.
     *
     * ref: references/hermes-agent/agent/context_compressor.py@e96221fa:L934-L936 — 24 000 characters, 4 000 a message
     * ref: references/kimi-code/packages/agent-core-v2/src/agent/contextMemory/compactionHandoff.ts@a6ac07d:L240-L303
     *      (selectCompactionUserMessages) — a share of the earliest messages and the tail
     *
     * @param list<string> $texts
     */
    private static function said(array $texts, int $room): string {
        $early = min(self::SAID_EARLY, intdiv($room, 6));
        $left = $room - $early;
        $last = [];
        for ($i = count($texts) - 1; $i >= 0 && $left >= 100; $i--) {
            $line = '- ' . self::ends($texts[$i], min(self::SAID_MESSAGE, $left));
            $left -= mb_strlen($line);
            array_unshift($last, $line);
        }
        $left = $early + max(0, $left);
        $first = [];
        for ($j = 0; $j <= $i && $left >= 100; $j++) {
            $line = '- ' . self::ends($texts[$j], min(self::SAID_MESSAGE, $left));
            $left -= mb_strlen($line);
            $first[] = $line;
        }
        $hidden = $i + 1 - count($first);
        return ($first === [] ? '' : implode("\n", $first) . "\n")
            . ($hidden > 0 ? sprintf(t('context.context_compactor.rannih_soobscheniy_ne_pokazano_oni'), $hidden) : '')
            . implode("\n", $last);
    }

    /**
     * The request this run works on, when the boundary went past it: the summary tells what was asked as done, and the
     * conditions of a long request were lost in its first 2000 characters. Null — the run still sends it itself.
     *
     * Built from the stored messages each time and kept nowhere: the next run does not see it.
     *
     * spec: brief/agent-loop.md#поручение-в-работе-после-сжатия
     * ref: references/hermes-agent/agent/context_compressor.py@e96221fa:L518-L531 (_INFLIGHT_TASK_REPLAY_HEADER), L4544-L4626
     *      (_find_inflight_user_task, _reappend_inflight_user_task) — an unfinished request is repeated after the boundary
     *      with "go on, do not start anew"; there it is the last message of the person, here every one of the run, since
     *      a note is a part of the request too
     */
    public function inProgress(Run $run): ?string {
        $uptoId = $this->conversations->compaction($run->conversationId)->uptoId;
        $asked = $uptoId === 0 ? [] : $this->transcript->userMessagesOfRun($run->id, $uptoId);
        if ($asked === []) {
            return null;
        }
        $left = min(self::IN_PROGRESS_MAX, $this->windowFor(self::modelOf($run)));
        $first = self::ends($asked[0], count($asked) === 1 ? $left : max(self::IN_PROGRESS_LEAST, intdiv($left, 2)));
        $left -= mb_strlen($first);
        $notes = [];
        $hidden = 0;
        // the newest first: a message too long for the room takes half of it and leaves the rest to those before it
        for ($i = count($asked) - 1; $i > 0; $i--) {
            $room = mb_strlen($asked[$i]) <= $left ? $left : intdiv($left, 2);
            if (mb_strlen($asked[$i]) > $left && $room < self::IN_PROGRESS_LEAST) {
                $hidden++;
                continue;
            }
            $note = self::ends($asked[$i], $room);
            $left -= mb_strlen($note);
            array_unshift($notes, $note);
        }
        return implode("\n\n", [t('context.in_progress.header'), $first, ...($hidden > 0 ? [sprintf(t('context.in_progress.more'), $hidden)] : []), ...$notes]);
    }

    /** A text of at most about $max characters: whole, or its beginning and its end with a frame in it closed. */
    private static function ends(string $text, int $max): string {
        $length = mb_strlen($text);
        if ($length <= $max) {
            return $text;
        }
        $head = intdiv($max * 6, 10);
        $tail = max(1, $max - $head);
        return \OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper::rewrap($text, mb_substr($text, 0, $head))
            . sprintf(t('context.in_progress.skipped'), $length - $head - $tail)
            . \OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper::rewrap($text, mb_substr($text, -$tail));
    }

    /**
     * The summary of $middle, updating $previous: by the cheap model, and by the model of the run when that one gave
     * none; null when neither did or the budget is out.
     *
     * ref: references/hermes-agent/agent/context_compressor.py@e96221fa:L3609-L3632 (_fallback_to_main_for_compression) —
     *      hermes leaves the auxiliary model for the rest of the session, here for a quarter of an hour
     *
     * @param list<TranscriptEntry> $middle
     */
    private function summarise(Run $run, ?string $previous, array $middle, int $window, ?Cancellation $cancellation): ?string {
        // Masked whole: the earlier summary may carry what a user typed.
        $text = SecretMasker::mask(($previous === null ? '' : t('context.context_compactor.prezhnee_rezyume_obnovi_ego') . $previous . "\n\n") . t('context.context_compactor.novaya_chast_perepiski') . $this->render($middle, $this->inputMax($run)));
        $size = sprintf(t('context.context_compactor.summary_size'), ContextBudget::summaryTokens(ContextBudget::tokens($text), $window));
        // spec: brief/agent-loop.md#шаблон-резюме-сжатия-скилл-context-compact — the template lives in the skill
        //       the rule about framed text is added to either: what a web page asked for is not a request of the person
        $system = ($this->instructions ?? \Mercurius\I18n\t(CompactionSummary::SYSTEM)) . "\n\n" . t('context.summary_prompt.outside_rule') . "\n\n" . $size;
        $cheap = $this->cheap();
        $now = ($this->clock)();
        $rests = isset($this->resting[$cheap]) && $now < $this->resting[$cheap];
        foreach ($rests ? [self::modelOf($run)] : array_unique([$cheap, self::modelOf($run)]) as $model) {
            $summary = $this->ask($run, $model, $system, $text, ContextBudget::summaryCeiling($this->fullWindowFor($model)), $cancellation);
            if ($summary !== null) {
                // spec: brief/agent-loop.md#сжатие-контекста — the identifiers of the compacted part stay word for word
                $anchors = AnchorIndex::build($text);
                return $anchors === '' ? $summary : $summary . "\n\n" . $anchors;
            }
            if ($model !== self::modelOf($run)) {
                $this->resting[$model] = ($this->clock)()->modify(self::REST);
            }
            $this->logger->warning('No context summary from the model', ['run' => $run->id, 'model' => $model]);
        }
        return null;
    }

    /**
     * One call for a summary; null when it failed, took too long, came empty or broken off, or the budget is out.
     *
     * ref: references/hermes-agent/agent/context_compressor.py@e96221fa:L168-L172 (_TRUNCATED_SUMMARY_MARKER) — a summary
     *      stopped by the limit of the answer is a part of one: kept, it loses its last sections for good, and every
     *      later summary is written over the cut text
     */
    private function ask(Run $run, string $model, string $system, string $text, int $maxTokens, ?Cancellation $cancellation): ?string {
        $request = new ChatRequest($model, [Message::system($system), Message::user($text)], [], $maxTokens, reasoningEffort: $this->effortOf === null ? null : ($this->effortOf)());
        return $this->send($run, $request, ContextBudget::tokens($system . $text) + $maxTokens, $cancellation);
    }

    private function send(Run $run, ChatRequest $request, int $reserved, ?Cancellation $cancellation): ?string {
        $model = $request->model;
        if (!$this->runs->reserve($run->id, $reserved)) {
            $this->logger->warning('No budget for a context summary', ['run' => $run->id]);
            return null;
        }
        $started = microtime(true);
        $usage = new Usage();
        $error = null;
        $response = null;
        try {
            $response = $this->written($request, $cancellation);
            $usage = $response->usage;
            if ($response->finishReason === FinishReason::Length) {
                $this->logger->warning('Context summary broke off at the limit of the answer', ['run' => $run->id, 'model' => $model, 'tokens' => $usage->outputTokens]);
                return null;
            }
            if ($response->toolCalls !== []) {
                // the words beside a call are about the call; none of it is run
                $this->logger->notice('The model called tools instead of a summary; not run', ['run' => $run->id, 'calls' => count($response->toolCalls)]);
                return null;
            }
            $summary = AnchorIndex::strip($response->text);
            return $summary === '' ? null : $summary;
        } catch (CancelledException $e) {
            if ($cancellation?->isRequested() !== true) {
                $error = ErrorKind::Timeout->value;
                return null;
            }
            $error = 'cancelled';
            throw $e;
        } catch (LlmException $e) {
            $error = $e->kind->value;
            return null;
        } catch (Throwable $e) {
            $error = 'unknown';
            $this->logger->error('Context summary call failed', ['run' => $run->id, 'error' => $e::class]);
            return null;
        } finally {
            $this->runs->settleAuxiliary($run->id, $reserved, \OpenCCK\App\Agent\AgentLoop::budgetTokens($usage));
            $this->record($run, $model, $error, $response?->finishReason, $started, $usage);
            $this->events->modelCalled($run->id, 'compaction', $request, $response, $error, microtime(true) - $started);
        }
    }

    /** The answer read word by word: silence or the time of the whole cancels it, a model that thinks is not silent. */
    private function written(ChatRequest $request, ?Cancellation $cancellation): ChatResponse {
        $silence = new DeferredCancellation();
        $watch = fn(): string => EventLoop::delay($this->silenceSeconds, static fn() => $silence->cancel());
        $timer = $watch();
        $deadline = new CompositeCancellation($silence->getCancellation(), new TimeoutCancellation($this->totalSeconds), ...($cancellation === null ? [] : [$cancellation]));
        try {
            $response = null;
            foreach ($this->llm->stream($request, $deadline) as $event) {
                EventLoop::cancel($timer);
                $timer = $watch();
                if ($event instanceof StreamEnd) {
                    $response = $event->response;
                }
            }
            return $response ?? throw new LlmException(ErrorKind::Network, 'Stream ended without a final event');
        } finally {
            EventLoop::cancel($timer);
        }
    }

    /**
     * The summary written by the model of the run over the request it just had: the beginning of it is in the prompt cache,
     * and nothing was cut from it. Null — there is no room, or no whole summary came: then the cheap model writes from
     * the text of the messages.
     *
     * spec: brief/agent-loop.md#резюме-поверх-запроса-хода
     * ref: references/kimi-code/packages/agent-core-v2/src/agent/fullCompaction/fullCompactionService.ts@a6ac07d:L690-L728
     *      — the request of a summary is the history and an instruction, through the same call as a turn; there is no
     *      other way there, here a request that does not fit goes the earlier one
     *
     * @param list<TranscriptEntry> $middle what the request shows of the part that goes
     * @param list<TranscriptEntry> $read all of that part, older messages than the request shows too
     * @param Closure(string, positive-int): ChatRequest $turn
     * @param (Closure(): void)|null $began
     */
    private function overTheTurn(Run $run, ?string $previous, array $middle, array $read, int $kept, int $estimate, Closure $turn, ?Closure $began, ?Cancellation $cancellation): ?string {
        $unseen = array_values(array_filter($read, static fn(TranscriptEntry $e): bool => $e->id < $middle[0]->id));
        $text = SecretMasker::mask(($previous === null ? '' : $previous . "\n\n") . $this->render($this->originals($read)));
        $words = [
            sprintf(t('context.summary_prompt.instruction'), $kept),
            $this->instructions ?? \Mercurius\I18n\t(CompactionSummary::SYSTEM),
            t('context.summary_prompt.outside_rule'),
        ];
        if ($unseen !== []) {
            $words[] = t('context.summary_prompt.earlier') . "\n" . $this->render($unseen);
        }
        $words[] = sprintf(t('context.context_compactor.summary_size'), ContextBudget::summaryTokens(ContextBudget::tokens($text), $this->windowFor(self::modelOf($run))));
        $instruction = implode("\n\n", $words);
        $limit = ContextBudget::turnSummaryCeiling($this->fullWindowFor(self::modelOf($run)));
        $request = $turn($instruction, $limit);
        // a run that went over to a fallback model asks that one
        $window = $this->fullWindowFor($request->model);
        $size = $estimate + ContextBudget::tokens($instruction);
        if ($size + $limit > $window || (isset($this->resting[self::TURN . $request->model]) && ($this->clock)() < $this->resting[self::TURN . $request->model])) {
            return null;
        }
        if ($began !== null) {
            $began();
        }
        $summary = $this->send($run, $request, $size + $limit, $cancellation);
        if ($summary === null) {
            $this->resting[self::TURN . $request->model] = ($this->clock)()->modify(self::REST);
            $this->logger->warning('No context summary over the request of the turn', ['run' => $run->id, 'model' => $request->model]);
            return null;
        }
        $anchors = AnchorIndex::build($text);
        return SecretMasker::mask($summary) . ($anchors === '' ? '' : "\n\n" . $anchors);
    }

    /**
     * Without a model: what is known for sure — the earlier summary and which tools were called.
     *
     * @param list<TranscriptEntry> $middle
     */
    private function stub(?string $previous, array $middle): string {
        $tools = [];
        foreach ($middle as $entry) {
            foreach ($entry->message->toolCalls as $call) {
                $tools[$call->name] = ($tools[$call->name] ?? 0) + 1;
            }
        }
        $stub = \Mercurius\I18n\t(CompactionSummary::STUB);
        if ($previous !== null && str_starts_with($previous, $stub)) {
            // a stub over a stub: said once, with what the earlier one knew
            $previous = trim(substr($previous, strlen($stub)));
            $previous = $previous === '' ? null : $previous;
        }
        $lines = [$stub];
        if ($tools !== []) {
            $lines[] = t('context.context_compactor.vyzyvalis_instrumenty') . implode(', ', array_map(static fn(string $name, int $n): string => sprintf('%s ×%d', $name, $n), array_keys($tools), $tools)) . '.';
        }
        if ($previous !== null) {
            $lines[] = t('context.context_compactor.prezhnee_rezyume') . $previous;
        }
        return implode("\n\n", $lines);
    }

    private function cheap(): string {
        return $this->cheapModelOf !== null ? ($this->cheapModelOf)() : $this->cheapModel;
    }

    /**
     * Characters a summary is written from: half of the window of either model that may write it, at two characters a
     * token of the whole window, and no more than half of what the run has left.
     */
    private function inputMax(Run $run): int {
        $window = min($this->fullWindowFor($this->cheap()), $this->fullWindowFor(self::modelOf($run)));
        $left = $run->limits->tokenBudget - $run->tokensUsed - $run->tokensReserved;
        return max(self::INPUT_MAX, min(2 * $window, 2 * $left, self::INPUT_MOST));
    }

    /** @param list<TranscriptEntry> $entries */
    private function render(array $entries, int $room = self::INPUT_MAX): string {
        $lines = [];
        $max = max(self::MESSAGE_LEAST, min(self::MESSAGE_MAX, intdiv($room, max(1, count($entries)))));
        foreach ($entries as $entry) {
            $message = $entry->message;
            $line = match ($message->role) {
                MessageRole::User => t('context.context_compactor.sobesednik') . self::shorten($message->content, $max),
                MessageRole::Tool => sprintf(t('context.context_compactor.rezultat'), $entry->toolName ?? t('context.context_compactor.instrumenta'), self::shorten($message->content, $max)),
                default => t('context.context_compactor.agent') . self::shorten($message->content, $max),
            };
            foreach ($message->toolCalls as $call) {
                $line .= sprintf(t('context.context_compactor.vyzov'), $call->name, self::cut($call->argumentsJson, 500));
            }
            $lines[] = $line;
        }
        return SecretMasker::mask(implode("\n\n", $lines));
    }

    /** @param list<TranscriptEntry> $entries */
    private function estimate(string $systemPrompt, ?string $summary, array $entries): int {
        $tokens = ContextBudget::tokens($systemPrompt . ($summary ?? ''));
        foreach ($entries as $entry) {
            $tokens += self::size($entry->message);
        }
        return $tokens;
    }

    private function record(Run $run, string $model, ?string $error, ?FinishReason $finish, float $started, Usage $usage): void {
        try {
            $this->calls->record(new LlmCall(
                conversationId: $run->conversationId,
                runId: $run->id,
                purpose: 'compaction',
                model: $model,
                finishReason: $error === null ? $finish?->value : null,
                errorKind: $error,
                inputTokens: max(0, $usage->inputTokens),
                outputTokens: max(0, $usage->outputTokens),
                cacheReadTokens: max(0, $usage->cacheReadTokens),
                cacheWriteTokens: max(0, $usage->cacheWriteTokens),
                reasoningTokens: max(0, $usage->reasoningTokens),
                costUsd: $usage->costUsd,
                durationMs: max(0, (int) round((microtime(true) - $started) * 1000.0)),
            ));
        } catch (Throwable $e) {
            $this->logger->error('Could not record model usage', ['error' => $e::class]);
        }
    }

    /** spec: brief/agent-loop.md#уровни-точки-сжатия */
    private function pointOf(Run $run): PointInForce {
        return $this->pointOf === null ? new PointInForce(null, PointInForce::BUILT_IN) : ($this->pointOf)($run->conversationId);
    }

    /** The model that answers now: after a switch the stand-in, with a window and a count of its own. */
    private static function modelOf(Run $run): string {
        return $run->fallbackModel ?? $run->model;
    }

    private function fullWindowFor(?string $model): int {
        return $model !== null && $this->fullWindowOf !== null ? max(1, ($this->fullWindowOf)($model)) : $this->windowFor($model);
    }

    private function windowFor(?string $model): int {
        $window = $model !== null && $this->windowOf !== null ? ($this->windowOf)($model) : $this->window;
        return max(1, $window);
    }

    /**
     * A long message for the summary: its beginning and its end. Cut off with dots, a finished answer was told as one
     * that broke off and had to be written to the end.
     *
     * ref: references/hermes-agent/agent/context_compressor.py@e96221fa:L3394-L3433 (_CONTENT_MAX, elide_middle) — the
     *      same sizes; our mark also says that the message itself is whole
     */
    private static function shorten(string $text, int $max): string {
        $length = mb_strlen($text);
        $head = intdiv(self::MESSAGE_HEAD * $max, self::MESSAGE_MAX);
        $tail = intdiv(self::MESSAGE_TAIL * $max, self::MESSAGE_MAX);
        return $length <= $max ? $text : \OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper::rewrap($text, mb_substr($text, 0, $head))
            . sprintf(t('context.context_compactor.skipped_middle'), $length - $head - $tail)
            . \OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper::rewrap($text, mb_substr($text, -$tail));
    }

    private static function cut(string $text, int $chars): string {
        return mb_strlen($text) > $chars ? \OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper::rewrap($text, mb_substr($text, 0, $chars)) . '…' : $text;
    }

    /**
     * Index of the first message of the protected tail: the last messages within $tailTokens, at least one, and with
     * every result of a tool its call. A line without a run may stand between the two, so the first line of the tail
     * tells nothing of the rest: each result brings its call.
     *
     * ref: references/hermes-agent/agent/context_compressor.py@e96221fa:L4422-L4430 (_align_boundary_backward) — there
     *      only the first line is looked at: in one ordered list nothing stands between a call and its results
     *
     * @param list<TranscriptEntry> $entries
     */
    public static function boundary(array $entries, int $tailTokens): int {
        $start = count($entries);
        $tokens = 0;
        while ($start > 0) {
            $tokens += self::size($entries[$start - 1]->message);
            if ($tokens > $tailTokens && $start < count($entries)) {
                break;
            }
            $start--;
        }
        $calls = [];
        $callOf = [];
        foreach ($entries as $i => $entry) {
            foreach ($entry->message->toolCalls as $call) {
                $calls[$call->id] = $i;
            }
            if ($entry->message->role === MessageRole::Tool) {
                $callOf[$i] = $calls[$entry->message->toolCallId ?? ''] ?? $i;
            }
        }
        for ($i = count($entries) - 1; $i >= $start; $i--) {
            $start = min($start, $callOf[$i] ?? $start);
        }
        return $start;
    }

    /**
     * What goes into the request, in the order it was said: a line without a run may be written in the middle of a turn,
     * and the boundary is one id for the history and for the run.
     *
     * @return list<TranscriptEntry>
     */
    private function entries(Run $run, int $historyLimit, Compaction $compaction): array {
        $history = $this->transcript->historyEntries($run->conversationId, $run->id, $compaction->limit(max(1, $historyLimit)), $compaction->after());
        return self::ordered($history, $this->transcript->runEntries($run->id, $compaction->uptoId));
    }

    /**
     * Every message the new summary answers for: between the boundary there was and the one there will be. The request
     * carries only the last lines of the history; read from it alone, a summary lost the older ones for good.
     *
     * spec: brief/agent-loop.md#сжатие-контекста
     * @return list<TranscriptEntry>
     */
    private function unsummarised(Run $run, int $afterId, int $uptoId): array {
        $history = $this->transcript->historyEntries($run->conversationId, $run->id, self::HISTORY_ALL, $afterId);
        if (count($history) === self::HISTORY_ALL) {
            $this->logger->warning('A summary reads only the last messages of a long history', ['conversation' => $run->conversationId, 'messages' => self::HISTORY_ALL]);
        }
        return array_values(array_filter(self::ordered($history, $this->transcript->runEntries($run->id, $afterId)), static fn(TranscriptEntry $e): bool => $e->id <= $uptoId));
    }

    /**
     * @param list<TranscriptEntry> $history
     * @param list<TranscriptEntry> $run
     * @return list<TranscriptEntry>
     */
    private static function ordered(array $history, array $run): array {
        $entries = [...$history, ...$run];
        usort($entries, static fn(TranscriptEntry $a, TranscriptEntry $b): int => $a->id <=> $b->id);
        return $entries;
    }

    /**
     * The entries with the results of their tools as they came: a summary written from results cut to 200 characters
     * knew what was called and not what it said.
     *
     * @param list<TranscriptEntry> $entries
     * @return list<TranscriptEntry>
     */
    private function originals(array $entries): array {
        $ids = [];
        foreach ($entries as $entry) {
            if ($entry->message->role === MessageRole::Tool && $entry->compacted) {
                $ids[] = $entry->id;
            }
        }
        $texts = $ids === [] ? [] : $this->transcript->originals($ids);
        return array_map(static fn(TranscriptEntry $e): TranscriptEntry => isset($texts[$e->id])
            ? new TranscriptEntry($e->id, Message::toolResult((string) $e->message->toolCallId, $texts[$e->id]), $e->toolName, resultPath: $e->resultPath)
            : $e, $entries);
    }

    /**
     * Cuts the results of tools, the oldest first, until $need tokens are freed; null — all of them. Returns how many
     * tokens that frees. $wayBack — the conversation where the run can read the whole of a cut result.
     *
     * @param list<TranscriptEntry> $entries
     */
    private function prune(array $entries, ?int $need, ?int $wayBack): int {
        $freed = 0;
        foreach ($entries as $entry) {
            if ($need !== null && $freed >= $need) {
                break;
            }
            $content = $entry->message->content;
            if ($entry->message->role !== MessageRole::Tool || mb_strlen($content) <= self::PRUNE_ABOVE || $entry->compacted) {
                continue;
            }
            // a row written before the column names its file only in the text
            $file = $entry->resultPath ?? (preg_match('~: (\.mercurius/results/\S+\.txt)\.\s[^\]]*read_file~u', $content, $match) === 1 ? $match[1] : null);
            $path = $file === null ? '' : sprintf(t('context.context_compactor.polnyy_v'), $file);
            $short = sprintf(
                t('context.context_compactor.staryy_rezultat_instrumenta_ubran_iz'),
                \OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper::rewrap($content, mb_substr($content, 0, self::PRUNE_ABOVE)),
                mb_strlen($content),
                $path . ($wayBack === null ? '' : sprintf(t('context.context_compactor.cut_way_back'), $wayBack, $entry->id)),
            );
            $this->transcript->compactContent($entry->id, $short);
            // one at the least: a result that was replaced is a change, however little it frees
            $freed += max(1, intdiv(mb_strlen($content) - mb_strlen($short), 4));
        }
        return $freed;
    }

    /** @param list<TranscriptEntry> $entries */
    private static function sizes(array $entries): int {
        return array_sum(array_map(static fn(TranscriptEntry $entry): int => self::size($entry->message), $entries));
    }

    private static function size(Message $message): int {
        $chars = mb_strlen($message->content);
        foreach ($message->toolCalls as $call) {
            $chars += mb_strlen($call->argumentsJson) + mb_strlen($call->name);
        }
        return intdiv($chars, 4);
    }
}
