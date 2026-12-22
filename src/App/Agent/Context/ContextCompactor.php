<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Context;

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
use Mercurius\Llm\LlmException;
use Mercurius\Llm\Message;
use Mercurius\Llm\MessageRole;
use Mercurius\Llm\StreamEnd;
use Mercurius\Llm\Usage;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Agent\Trace\RunEvents;
use OpenCCK\App\Agent\Trace\NullRunEvents;
use OpenCCK\Domain\Agent\Run;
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

    /** @var array<string, DateTimeImmutable> cheap model => not asked before */
    private array $resting = [];

    /** @var Closure(): DateTimeImmutable */
    private readonly Closure $clock;

    /**
     * @param positive-int $window tokens of the model's window when $windowOf is not given or does not know the model
     * @param non-empty-string $cheapModel model of the summary when $cheapModelOf is not given
     * @param (Closure(): DateTimeImmutable)|null $clock
     * @param (Closure(string): int)|null $windowOf window of a model, from the model catalog
     * @param (Closure(): string)|null $cheapModelOf the model of the cheap role as of now
     * @param (Closure(int): array{?int, ?int})|null $limitsOf the conversation's own limit of tokens and percent of
     *        compaction (its project's, its member's or the agent's); null in either — the default
     * @param string|null $instructions instructions of the summary from the built-in skill `context-compact`; null —
     *        the built-in text
     * @param (Closure(): ?string)|null $effortOf the thinking effort of the cheap role as of now: left to the model, a
     *        thinking one spent most of its time on it
     * @param float $silenceSeconds seconds without a word of the summary after which its model is given up
     * @param float $totalSeconds seconds one model may take for a summary with all its repeats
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
        private readonly ?Closure $limitsOf = null,
        private readonly ?string $instructions = null,
        private readonly float $silenceSeconds = self::SILENCE_SECONDS,
        private readonly float $totalSeconds = self::TOTAL_SECONDS,
        private readonly ?Closure $effortOf = null,
    ) {
        $this->clock = $clock ?? static fn(): DateTimeImmutable => new DateTimeImmutable();
    }

    /**
     * Compacts the context of the run if its estimate reached the threshold, or always with $force (the provider
     * said the context is too long). True when what the model gets has changed; the run's anchor is reset then.
     *
     * @param positive-int $historyLimit
     * @param (Closure(): void)|null $began called when a model is about to be asked for a summary: that takes time
     */
    public function ensure(Run $run, string $systemPrompt, int $historyLimit, int $estimate, bool $force = false, ?Cancellation $cancellation = null, ?Closure $began = null): bool {
        if (!$force && $estimate < $this->threshold($run)) {
            return false;
        }
        $compaction = $this->conversations->compaction($run->conversationId);
        $entries = $this->entries($run, $historyLimit, $compaction->uptoId);
        $tailStart = self::boundary($entries, ContextBudget::tail($this->windowOfRun($run)));
        $before = self::sizes($entries);
        $pruned = $this->prune(array_slice($entries, 0, $tailStart));
        if ($pruned) {
            $this->logger->info('Old tool results pruned', ['run' => $run->id]);
            // The anchor counted the old texts: from now on the estimate goes by characters until the next call.
            $this->runs->settleAuxiliary($run->id, 0, 0);
            $entries = $this->entries($run, $historyLimit, $compaction->uptoId);
            // The estimate of the caller counts the whole request, the tools offered too; the texts alone say less.
            $estimate = max($this->estimate($systemPrompt, $this->summaryMessage($run->conversationId), $entries), $estimate - max(0, $before - self::sizes($entries)));
            if (!$force && $estimate < $this->threshold($run)) {
                return true;
            }
        }
        $middle = array_slice($entries, 0, $tailStart);
        if ($middle === []) {
            return $pruned;
        }
        if (!$force && self::sizes($middle) < intdiv(ContextBudget::tail($this->windowOfRun($run)), self::WORTH)) {
            // Over the threshold is the prompt with its tools or the tail, not this part: a summary of a few lines at
            // each step would free nothing and break the prompt cache.
            // ref: references/hermes-agent/agent/context_compressor.py@e96221fa:L3019-L3025 (_tripped) — hermes stops after
            //      two compactions that freed nothing; here such a compaction is not begun
            return $pruned;
        }

        $now = ($this->clock)();
        $cooling = $compaction->cooldownUntil !== null && $now < $compaction->cooldownUntil;
        if ($cooling && !$force && $estimate < ContextBudget::critical($this->windowOfRun($run))) {
            return $pruned;
        }
        $body = null;
        if (!$cooling && $compaction->failures < count(self::BACKOFF)) {
            if ($began !== null) {
                $began();
            }
            $body = $this->summarise($run, $compaction->summary, $middle, $cancellation);
            if ($body === null) {
                $failures = $this->conversations->compactionFailed(
                    $run->conversationId,
                    $now->modify(sprintf('+%d seconds', self::BACKOFF[max(0, min($compaction->failures, 2))])),
                );
                $this->logger->warning('Context summary failed', ['run' => $run->id, 'failures' => $failures]);
                if (!$force && $estimate < ContextBudget::critical($this->windowOfRun($run))) {
                    return $pruned;
                }
            }
        }
        $stubbed = $body === null;
        $body ??= $this->stub($compaction->summary, $middle);

        $uptoId = $middle[count($middle) - 1]->id;
        // Only the body is stored; the header and the user messages are added when the context is built.
        $this->conversations->saveSummary($run->conversationId, trim($body), $uptoId);
        $this->runs->settleAuxiliary($run->id, 0, 0);
        $this->logger->info('Context compacted', ['run' => $run->id, 'messages' => count($middle), 'upto' => $uptoId, 'stub' => $stubbed]);
        return true;
    }

    /**
     * The message the model gets in place of the compacted part: the reference-only header, the summary, then the
     * user messages of that part verbatim — the newest first to fit, each at most 2000 characters, all of them at
     * most a tenth of the window; null when nothing was compacted.
     */
    private ?\OpenCCK\App\Agent\ConversationTodoList $plan = null;

    /** spec: brief/agent-loop.md#список-дел-беседы — the plan as it is now goes next to the summary */
    public function usePlan(\OpenCCK\App\Agent\ConversationTodoList $plan): void {
        $this->plan = $plan;
    }

    public function summaryMessage(int $conversationId): ?string {
        $compaction = $this->conversations->compaction($conversationId);
        if ($compaction->summary === null) {
            return null;
        }
        $plan = $this->plan?->active($conversationId);
        $budget = intdiv($this->windowFor($this->conversations->meta($conversationId)?->model) * 4, 10);
        $shown = [];
        $users = $this->transcript->userMessages($conversationId, 0, $compaction->uptoId);
        for ($i = count($users) - 1; $i >= 0; $i--) {
            if ($budget < 100) {
                break;
            }
            // The newest message that does not fit whole is cut to what is left.
            $line = '- ' . self::cut($users[$i], min(2000, $budget - 3));
            $budget -= mb_strlen($line);
            array_unshift($shown, $line);
        }
        $hidden = count($users) - count($shown);
        $list = $shown === [] && $hidden === 0 ? '' : "\n\n" . \Mercurius\I18n\t(CompactionSummary::USERS) . "\n"
            . ($hidden > 0 ? sprintf(t('context.context_compactor.rannih_soobscheniy_ne_pokazano_oni'), $hidden) : '')
            . implode("\n", $shown);
        return \Mercurius\I18n\t(CompactionSummary::HEADER) . "\n\n" . $compaction->summary . $list . ($plan === null ? '' : "\n\n" . $plan);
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
    private function summarise(Run $run, ?string $previous, array $middle, ?Cancellation $cancellation): ?string {
        // Masked whole: the earlier summary may carry what a user typed.
        $text = SecretMasker::mask(($previous === null ? '' : t('context.context_compactor.prezhnee_rezyume_obnovi_ego') . $previous . "\n\n") . t('context.context_compactor.novaya_chast_perepiski') . $this->render($middle));
        $maxTokens = ContextBudget::summaryTokens(ContextBudget::tokens($text), $this->windowOfRun($run));
        // spec: brief/agent-loop.md#шаблон-пересказа-скилл-context-compact — the template lives in the skill
        $system = $this->instructions ?? \Mercurius\I18n\t(CompactionSummary::SYSTEM);
        $cheap = $this->cheapModelOf !== null ? ($this->cheapModelOf)() : $this->cheapModel;
        $now = ($this->clock)();
        $rests = isset($this->resting[$cheap]) && $now < $this->resting[$cheap];
        foreach ($rests ? [$run->model] : array_unique([$cheap, $run->model]) as $model) {
            $summary = $this->ask($run, $model, $system, $text, $maxTokens, $cancellation);
            if ($summary !== null) {
                // spec: brief/agent-loop.md#сжатие-контекста — the identifiers of the compacted part stay word for word
                $anchors = AnchorIndex::build($text);
                return $anchors === '' ? $summary : $summary . "\n\n" . $anchors;
            }
            if ($model !== $run->model) {
                $this->resting[$model] = ($this->clock)()->modify(self::REST);
            }
            $this->logger->warning('No context summary from the model', ['run' => $run->id, 'model' => $model]);
        }
        return null;
    }

    /** One call for a summary; null when it failed, took too long, came empty or the budget is out. */
    private function ask(Run $run, string $model, string $system, string $text, int $maxTokens, ?Cancellation $cancellation): ?string {
        $reserved = ContextBudget::tokens($system . $text) + $maxTokens;
        if (!$this->runs->reserve($run->id, $reserved)) {
            $this->logger->warning('No budget for a context summary', ['run' => $run->id]);
            return null;
        }
        $request = new ChatRequest($model, [Message::system($system), Message::user($text)], [], $maxTokens, reasoningEffort: $this->effortOf === null ? null : ($this->effortOf)());
        $started = microtime(true);
        $usage = new Usage();
        $error = null;
        $response = null;
        try {
            $response = $this->written($request, $cancellation);
            $usage = $response->usage;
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
            $this->record($run, $model, $error, $started, $usage);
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

    /** @param list<TranscriptEntry> $entries */
    private function render(array $entries): string {
        $lines = [];
        foreach ($entries as $entry) {
            $message = $entry->message;
            $line = match ($message->role) {
                MessageRole::User => t('context.context_compactor.sobesednik') . self::shorten($message->content),
                MessageRole::Tool => sprintf(t('context.context_compactor.rezultat'), $entry->toolName ?? t('context.context_compactor.instrumenta'), self::cut($message->content, 2000)),
                default => t('context.context_compactor.agent') . self::shorten($message->content),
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

    private function record(Run $run, string $model, ?string $error, float $started, Usage $usage): void {
        try {
            $this->calls->record(new LlmCall(
                conversationId: $run->conversationId,
                runId: $run->id,
                purpose: 'compaction',
                model: $model,
                finishReason: $error === null ? 'stop' : null,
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

    /** @return positive-int */
    /** @return array{?int, ?int} */
    private function limits(Run $run): array {
        return $this->limitsOf === null ? [null, null] : ($this->limitsOf)($run->conversationId);
    }

    /** spec: brief/agent-loop.md#объём-беседы-и-порог-сжатия */
    private function windowOfRun(Run $run): int {
        return ContextBudget::window($this->windowFor($run->model), $this->limits($run)[0]);
    }

    private function threshold(Run $run): int {
        return ContextBudget::threshold($this->windowOfRun($run), $this->limits($run)[1]);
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
    private static function shorten(string $text): string {
        $length = mb_strlen($text);
        return $length <= self::MESSAGE_MAX ? $text : mb_substr($text, 0, self::MESSAGE_HEAD)
            . sprintf(t('context.context_compactor.skipped_middle'), $length - self::MESSAGE_HEAD - self::MESSAGE_TAIL)
            . mb_substr($text, -self::MESSAGE_TAIL);
    }

    private static function cut(string $text, int $chars): string {
        return mb_strlen($text) > $chars ? mb_substr($text, 0, $chars) . '…' : $text;
    }

    /**
     * Index of the first message of the protected tail: the last messages within $tailTokens, at least one, never
     * starting with a tool result.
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
        while ($start > 0 && $start < count($entries) && $entries[$start]->message->role === MessageRole::Tool) {
            $start--;
        }
        return $start;
    }

    /** @return list<TranscriptEntry> */
    private function entries(Run $run, int $historyLimit, int $uptoId): array {
        /** @var positive-int $limit */
        $limit = max(1, $historyLimit);
        return [
            ...$this->transcript->historyEntries($run->conversationId, $run->id, $limit, $uptoId),
            ...$this->transcript->runEntries($run->id, $uptoId),
        ];
    }

    /** A result already cut by an earlier compaction, in whichever language it was cut. */
    private static function pruned(string $content): bool {
        $mark = explode(' (%d', explode("\n", t('context.context_compactor.staryy_rezultat_instrumenta_ubran_iz'), 2)[1] ?? '')[0];
        return str_contains($content, '[Старый результат инструмента убран') || ($mark !== '' && str_contains($content, $mark));
    }

    /** @param list<TranscriptEntry> $entries */
    private function prune(array $entries): bool {
        $changed = false;
        foreach ($entries as $entry) {
            $content = $entry->message->content;
            if ($entry->message->role !== MessageRole::Tool || mb_strlen($content) <= self::PRUNE_ABOVE || self::pruned($content)) {
                continue;
            }
            $path = preg_match('/: (\S+?)\.\s[^\]]*read_file/u', $content, $match) === 1 ? sprintf(t('context.context_compactor.polnyy_v'), $match[1]) : '';
            $this->transcript->compactContent($entry->id, sprintf(
                t('context.context_compactor.staryy_rezultat_instrumenta_ubran_iz'),
                mb_substr($content, 0, self::PRUNE_ABOVE),
                mb_strlen($content),
                $path,
            ));
            $changed = true;
        }
        return $changed;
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
