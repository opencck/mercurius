<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Trace;

use Closure;
use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\MessageRole;
use Mercurius\Llm\Observation\RequestFingerprint;
use Mercurius\Llm\Usage;
use OpenCCK\Domain\Agent\CacheMissCause;
use OpenCCK\Domain\Agent\ModelRef;
use OpenCCK\Domain\Agent\ObservedRequest;
use OpenCCK\Domain\Agent\RequestKind;
use OpenCCK\Domain\Agent\RequestObservation;
use OpenCCK\Domain\Agent\RequestPart;
use OpenCCK\Domain\Agent\RequestsBefore;
use OpenCCK\Domain\Agent\RequestShape;
use OpenCCK\Domain\Repository\LlmCallRepository;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Looks at every request of the loop: how it differs from the request before, and why the prompt cache was missed. It
 * only watches: a failure here is a line of the log, never of the run.
 *
 * ref: references/kimi-code/packages/agent-core-v2/src/agent/loop/requestObservation.ts@a6ac07d:L67-L68, L535-L578, L674-L683
 *      (trackCacheBreak, historyPrefixMatches) — a snapshot of hashes, the thresholds of 95% and 2000 tokens, the head of
 *      the history compared by the number of messages; here the hashes are keyed, the request before is the last usual one
 *      of the same model, and the outcome goes to the record of the call instead of telemetry
 * ref: references/hermes-agent/hermes_cli/observability/relay_shared_metrics.py@e96221fa:L1053-L1076 (_announce_cold,
 *      _consume_cold, record_known_cache_break) — who breaks the cache says so, the first cause names the break, the next
 *      call takes it, at most 256 conversations are kept
 * ref: references/hermes-agent/hermes_cli/observability/shared_metrics_efficiency.py@e96221fa:L39-L40, L211-L226
 *      (CACHE_TTL_S, observe_cache) — nothing changed: a pause over five minutes is expiry, a shorter one the provider
 * spec: brief/operations.md#наблюдение-запроса-и-причина-промаха-кеша
 */
final class RequestObserver {
    private const CONVERSATIONS = 256;
    /** a longer request is compared by its parts only */
    private const MESSAGES = 4000;
    private const DIGEST = 16;
    private const KEEP_RATIO = 0.95;
    private const LEAST_LOSS = 2000;
    private const IDLE_MS = 300_000;
    private const MAX_INT = 2_147_483_647;

    /** @var array<int, array<string, ObservedRequest>> conversation => model => its last usual request, the oldest first */
    private array $before = [];
    /** @var array<int, CacheMissCause> conversation => what broke the cache of its next call */
    private array $announced = [];
    /** @var non-empty-string */
    private readonly string $key;
    /** whether the fingerprints mean the same after a restart and may be written */
    private readonly bool $lasting;
    /** @var Closure(): float */
    private readonly Closure $clock;

    /**
     * @param string|null $key the key of the fingerprints; null — there is no steady one: they stay in memory
     * @param (Closure(): float)|null $clock seconds, for tests
     */
    public function __construct(
        private readonly LlmCallRepository $calls,
        #[\SensitiveParameter]
        ?string $key,
        private readonly LoggerInterface $logger,
        ?Closure $clock = null,
    ) {
        $this->lasting = $key !== null && $key !== '';
        $this->key = $key !== null && $key !== '' ? $key : random_bytes(32);
        $this->clock = $clock ?? static fn(): float => microtime(true);
    }

    /** The loop itself broke the cache of the next call: it says why. */
    public function announce(int $conversationId, CacheMissCause $cause): void {
        $this->announced[$conversationId] ??= $cause;
        if (count($this->announced) > self::CONVERSATIONS) {
            unset($this->announced[array_key_first($this->announced)]);
        }
    }

    /**
     * What is to be kept of a call that has just ended.
     *
     * @param Usage|null $usage what the call took; null — it failed: it is measured and not judged
     * @param float $seconds how long it lasted
     */
    public function observe(int $conversationId, ChatRequest $request, RequestShape $shape, ?Usage $usage, float $seconds): ?RequestObservation {
        try {
            return $this->look($conversationId, $request, $shape, $usage, ($this->clock)(), $seconds);
        } catch (Throwable $e) {
            $this->logger->warning('A request was not observed', ['conversation' => $conversationId, 'error' => $e::class]);
            return null;
        }
    }

    private function look(int $conversationId, ChatRequest $request, RequestShape $shape, ?Usage $usage, float $now, float $seconds): RequestObservation {
        $model = (string) ModelRef::parse($request->model);
        $print = RequestFingerprint::of($request, $this->key, $shape->head, $shape->tail);
        $divergedAt = $diff = $miss = $idle = null;
        if ($usage !== null) {
            $known = $this->known($conversationId, $model);
            $last = $known->last;
            if ($last !== null) {
                $idle = $last->endedAt === null ? null : (int) min(self::MAX_INT, max(0.0, round(($now - $seconds - $last->endedAt) * 1000.0)));
                [$diff, $divergedAt] = self::compare($last, $print, $request->reasoningEffort);
            }
            if (self::missed($last, $usage)) {
                $miss = $this->cause($conversationId, $known, $shape, $diff ?? [], $divergedAt, $print->headMessages, $idle);
            }
            if ($shape->kind === RequestKind::Turn) {
                unset($this->announced[$conversationId]);
                $this->keep($conversationId, $model, new ObservedRequest(
                    $print->tools,
                    $print->system,
                    $print->head,
                    $print->all,
                    $print->messages,
                    $print->headMessages,
                    $request->reasoningEffort,
                    max(0, $usage->cacheReadTokens),
                    max(0, $usage->cacheWriteTokens),
                    max(0, $usage->promptTokens()),
                    $now,
                    $print->messages > self::MESSAGES ? '' : implode('', $print->digests),
                ));
            }
        }
        [$fixed, $texts] = self::sizes($request);
        return new RequestObservation(
            requestModel: $model,
            effort: $request->reasoningEffort,
            kind: $shape->kind,
            fpTools: $this->lasting ? $print->tools : null,
            fpSystem: $this->lasting ? $print->system : null,
            fpHead: $this->lasting ? $print->head : null,
            fpAll: $this->lasting ? $print->all : null,
            messages: $print->messages,
            headMessages: $print->headMessages,
            fixedAscii: $fixed['ascii'],
            fixedOther: $fixed['other'],
            msgAscii: $texts['ascii'],
            msgOther: $texts['other'],
            predicted: $shape->predicted,
            anchored: $shape->anchored,
            divergedAt: $divergedAt,
            diff: $diff,
            miss: $miss,
            idleMs: $idle,
        );
    }

    private function known(int $conversationId, string $model): RequestsBefore {
        $here = $this->before[$conversationId] ?? [];
        if (isset($here[$model])) {
            return new RequestsBefore($here[$model], true, count($here) > 1);
        }
        try {
            $stored = $this->calls->requestsBefore($conversationId, $model);
        } catch (Throwable $e) {
            $this->logger->warning('The request before is not known', ['conversation' => $conversationId, 'error' => $e::class]);
            $stored = new RequestsBefore(any: true);
        }
        return new RequestsBefore($stored->last, $stored->any || $here !== [], $stored->other || $here !== []);
    }

    private function keep(int $conversationId, string $model, ObservedRequest $request): void {
        $here = $this->before[$conversationId] ?? [];
        $here[$model] = $request;
        // the conversation goes to the end: the one unused for longest is forgotten first
        unset($this->before[$conversationId]);
        $this->before[$conversationId] = $here;
        if (count($this->before) > self::CONVERSATIONS) {
            unset($this->before[array_key_first($this->before)]);
        }
    }

    /**
     * Whether the cache gave noticeably less than the request before left in it. Without a request before — whether a
     * noticeable part of this one was not read.
     */
    private static function missed(?ObservedRequest $last, Usage $usage): bool {
        if ($last !== null && $last->read + $last->written === 0) {
            return false;
        }
        $expected = $last === null ? $usage->promptTokens() : $last->prompt;
        return $usage->cacheReadTokens < (float) $expected * self::KEEP_RATIO && $expected - $usage->cacheReadTokens > self::LEAST_LOSS;
    }

    /** @param list<RequestPart> $diff */
    private function cause(int $conversationId, RequestsBefore $known, RequestShape $shape, array $diff, ?int $divergedAt, int $head, ?int $idle): CacheMissCause {
        return match (true) {
            $shape->kind === RequestKind::Closing => CacheMissCause::Closing,
            $known->last === null => $known->other ? CacheMissCause::Model : ($known->any ? CacheMissCause::Unknown : CacheMissCause::First),
            isset($this->announced[$conversationId]) => $this->announced[$conversationId],
            in_array(RequestPart::Effort, $diff, true) => CacheMissCause::Effort,
            in_array(RequestPart::Tools, $diff, true) => CacheMissCause::Tools,
            in_array(RequestPart::System, $diff, true) => CacheMissCause::System,
            $divergedAt === 1 && $shape->summary => CacheMissCause::Summary,
            in_array(RequestPart::Head, $diff, true) => CacheMissCause::Window,
            in_array(RequestPart::Tail, $diff, true) => CacheMissCause::Tail,
            $idle !== null && $idle >= self::IDLE_MS => CacheMissCause::Expired,
            default => CacheMissCause::Provider,
        };
    }

    /**
     * The parts that differ and the first message that does: 0 — the system text, -1 — none.
     *
     * @return array{list<RequestPart>, int}
     */
    private static function compare(ObservedRequest $last, RequestFingerprint $print, ?string $effort): array {
        $diff = [];
        if ($last->effort !== $effort) {
            $diff[] = RequestPart::Effort;
        }
        if ($last->tools !== $print->tools) {
            $diff[] = RequestPart::Tools;
        }
        $at = -1;
        $system = $last->system !== $print->system;
        if ($system) {
            $diff[] = RequestPart::System;
            $at = 0;
        }
        if ($print->prefix($last->messages) !== $last->all) {
            // the head of the request before, not of this one: the history takes in the run that ended
            $head = $print->prefix($last->headMessages) !== $last->head;
            $diff[] = $head ? RequestPart::Head : RequestPart::Tail;
            if (!$system) {
                $at = self::firstDifference($last, $print) ?? ($head ? 1 : $last->headMessages + 1);
            }
        }
        return [$diff, $at];
    }

    /** The number of the first message that differs, from 1; null — the messages of the request before are not known. */
    private static function firstDifference(ObservedRequest $last, RequestFingerprint $print): ?int {
        if ($last->digests === '') {
            return null;
        }
        foreach (str_split($last->digests, self::DIGEST) as $i => $digest) {
            if (($print->digests[$i] ?? null) !== $digest) {
                return $i + 1;
            }
        }
        return null;
    }

    /**
     * Characters of what no compaction shortens (the system text and the tools) and of the messages.
     *
     * @return array{array{ascii: int, other: int}, array{ascii: int, other: int}}
     */
    private static function sizes(ChatRequest $request): array {
        $fixed = $texts = ['ascii' => 0, 'other' => 0];
        foreach ($request->tools as $tool) {
            $fixed = self::plus($fixed, $tool->name . $tool->description . RequestFingerprint::schema($tool));
        }
        foreach ($request->messages as $message) {
            if ($message->role === MessageRole::System) {
                $fixed = self::plus($fixed, $message->content);
                continue;
            }
            $texts = self::plus($texts, $message->content);
            foreach ($message->toolCalls as $call) {
                $texts = self::plus($texts, $call->name . $call->argumentsJson);
            }
        }
        return [$fixed, $texts];
    }

    /**
     * @param array{ascii: int, other: int} $sum
     * @return array{ascii: int, other: int}
     */
    private static function plus(array $sum, string $text): array {
        $chars = RequestFingerprint::chars($text);
        return ['ascii' => $sum['ascii'] + $chars['ascii'], 'other' => $sum['other'] + $chars['other']];
    }
}
