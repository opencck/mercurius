<?php

declare(strict_types=1);

namespace OpenCCK\App\Peer\Models;

use Amp\Cancellation;
use Amp\DeferredCancellation;
use Amp\DeferredFuture;
use Amp\Future;
use Closure;
use Mercurius\Peer\A2a;
use Mercurius\Peer\Models\ModelCallError;

use function Mercurius\I18n\t;

/**
 * The calls of models the participants of A2A run here, in the memory of the process: a repeat of a running call
 * joins it, a repeat of a finished one gets its outcome while it is kept (10 minutes); at most 8 at once and 300 a
 * minute per participant. Each call has its own cancellation: CancelModelCall, a closed connection, a revoked grant or
 * key stop it at the provider.
 *
 * spec: brief/network.md#отдающая-сторона
 * ref: references/hermes-agent/gateway/platforms/api_server.py@e96221fa:L763 (_admit_api_agent_request) — the place is taken before the first wait and given back exactly once
 * ref: references/hermes-agent/gateway/platforms/api_server.py@e96221fa:L820 (_IdempotencyCache) — a running request is shared between repeats; the area of a key here is the participant
 */
final class ModelCalls {
    public const RATE = 300;
    public const CONCURRENT = 8;
    /** seconds an outcome is kept for a repeat */
    public const KEEP = 600.0;
    private const MINUTE = 60.0;
    /** outcomes kept at most, the oldest go first */
    private const KEPT_MAX = 10_000;

    /** @var array<string, array{deferred: DeferredFuture<array<string, mixed>>, cancel: DeferredCancellation, why: ?string, ref: string, kind: string}> by "principal|key" */
    private array $running = [];
    /** @var array<string, array{at: float, outcome: array<string, mixed>|ModelCallError}> */
    private array $kept = [];
    /** @var array<int, list<float>> when each participant started its calls of the last minute */
    private array $started = [];
    /** @var Closure(): float */
    private readonly Closure $clock;

    /** @param (Closure(): float)|null $clock */
    public function __construct(?Closure $clock = null) {
        $this->clock = $clock ?? static fn(): float => microtime(true);
    }

    /**
     * Lets a call in: null — it is new and runs now (finish() must follow, exactly once); a Future — the outcome of the
     * running or kept call with this key.
     *
     * @param string $ref the model the call runs, as this agent names it: a grant taken mid-call stops it
     * @return Future<array<string, mixed>>|null
     * @throws ModelCallError reason busy with retryAfter
     */
    public function admit(int $principalId, string $callKey, string $ref = '', string $kind = ''): ?Future {
        $key = $principalId . '|' . $callKey;
        $now = ($this->clock)();
        $this->forget($now);
        if (isset($this->running[$key])) {
            return $this->running[$key]['deferred']->getFuture();
        }
        if (isset($this->kept[$key])) {
            $outcome = $this->kept[$key]['outcome'];
            return $outcome instanceof ModelCallError ? Future::error($outcome) : Future::complete($outcome);
        }
        $mine = array_values(array_filter($this->started[$principalId] ?? [], static fn(float $at): bool => $at > $now - self::MINUTE));
        $this->started[$principalId] = $mine;
        $open = count(array_filter(array_keys($this->running), static fn(string $k): bool => str_starts_with($k, $principalId . '|')));
        if ($open >= self::CONCURRENT) {
            throw new ModelCallError('rate_limited', 'busy', 1.0, null, t('peer.models.busy'), A2a::ERR_BUSY);
        }
        if (count($mine) >= self::RATE) {
            throw new ModelCallError('rate_limited', 'busy', max(1.0, ceil($mine[0] + self::MINUTE - $now)), null, t('peer.models.busy'), A2a::ERR_BUSY);
        }
        $this->started[$principalId][] = $now;
        /** @var DeferredFuture<array<string, mixed>> $deferred */
        $deferred = new DeferredFuture();
        $deferred->getFuture()->ignore();
        $this->running[$key] = ['deferred' => $deferred, 'cancel' => new DeferredCancellation(), 'why' => null, 'ref' => $ref, 'kind' => $kind];
        return null;
    }

    /** The cancellation of a running call: it fires when the call is stopped from outside. */
    public function cancellation(int $principalId, string $callKey): Cancellation {
        return ($this->running[$principalId . '|' . $callKey]['cancel'] ?? new DeferredCancellation())->getCancellation();
    }

    /** Why the running call was stopped: a reason of ModelCallError (revoked) or null. */
    public function whyStopped(int $principalId, string $callKey): ?string {
        return $this->running[$principalId . '|' . $callKey]['why'] ?? null;
    }

    public function running(int $principalId, string $callKey): bool {
        return isset($this->running[$principalId . '|' . $callKey]);
    }

    /** @return array<string, mixed>|ModelCallError|null the kept outcome */
    public function kept(int $principalId, string $callKey): array|ModelCallError|null {
        $this->forget(($this->clock)());
        return $this->kept[$principalId . '|' . $callKey]['outcome'] ?? null;
    }

    /**
     * Ends a running call: the repeats that joined it get the outcome, and it is kept for later ones.
     *
     * @param array<string, mixed>|ModelCallError $outcome
     */
    public function finish(int $principalId, string $callKey, array|ModelCallError $outcome): void {
        $key = $principalId . '|' . $callKey;
        $call = $this->running[$key] ?? null;
        if ($call === null) {
            return;
        }
        unset($this->running[$key]);
        if (count($this->kept) >= self::KEPT_MAX) {
            array_shift($this->kept);
        }
        $this->kept[$key] = ['at' => ($this->clock)(), 'outcome' => $outcome];
        $outcome instanceof ModelCallError ? $call['deferred']->error($outcome) : $call['deferred']->complete($outcome);
    }

    public function cancel(int $principalId, string $callKey, ?string $why = null): bool {
        $key = $principalId . '|' . $callKey;
        if (!isset($this->running[$key])) {
            return false;
        }
        $this->running[$key]['why'] ??= $why;
        $this->running[$key]['cancel']->cancel();
        return true;
    }

    /** @return array<string, array{ref: string, kind: string}> the running calls of a participant by their keys */
    public function runningOf(int $principalId): array {
        $calls = [];
        foreach ($this->running as $key => $call) {
            if (str_starts_with($key, $principalId . '|')) {
                $calls[substr($key, strlen($principalId . '|'))] = ['ref' => $call['ref'], 'kind' => $call['kind']];
            }
        }
        return $calls;
    }

    /** Stops every running call of a participant: its key, admission or grant was taken back. */
    public function cancelAllOf(int $principalId, string $why = 'revoked'): int {
        $stopped = 0;
        foreach (array_keys($this->running) as $key) {
            if (str_starts_with($key, $principalId . '|')) {
                $this->cancel($principalId, substr($key, strlen($principalId . '|')), $why);
                $stopped++;
            }
        }
        return $stopped;
    }

    private function forget(float $now): void {
        foreach ($this->kept as $key => $kept) {
            if ($kept['at'] > $now - self::KEEP) {
                break;
            }
            unset($this->kept[$key]);
        }
    }
}
