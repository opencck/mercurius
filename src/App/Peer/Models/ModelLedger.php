<?php

declare(strict_types=1);

namespace OpenCCK\App\Peer\Models;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Mercurius\Peer\A2a;
use Mercurius\Peer\Models\ModelCallError;
use OpenCCK\Domain\Agent\SharedModel;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\PeerModelShareRepository;

use function Mercurius\I18n\t;

/**
 * The limit of a participant over everything given to it: before a call the worst case is reserved in the counter of
 * its period by one conditional update, so two calls at the edge do not both pass; after the call the reserve is
 * replaced by the fact, in the period the reserve was made in. A call that hung or outlived a restart gives its
 * reserve back to the sweeper.
 *
 * spec: brief/network.md#отдающая-сторона
 * ref: docs/backendbytes-multi-agent-orchestrator-backend.md:L324-L344 (fetched 2026-11-16) — the worst case reserved and settled by the fact; here a conditional update in the base instead of a compare-and-swap
 */
final class ModelLedger {
    /** the answer reserved for a model that names no ceiling of its own */
    public const OUTPUT_DEFAULT = 8192;
    /** a call open longer than this has hung: the whole call is at most 15 minutes */
    public const STALE = 1200;

    /**
     * @param Closure(): int $clock
     * @param ?Closure(Member, int): void $told tells the owner that the limit of a participant is used up until a time;
     *        once a period (spec: brief/network.md#расход-и-стоимость-моделей-соседа)
     */
    public function __construct(
        private readonly PeerModelShareRepository $store,
        private readonly ModelShares $shares,
        private readonly ?Closure $clock = null,
        private readonly ?Closure $told = null,
    ) {}

    /**
     * The most a call of a model of media may cost, in dollars: such a model has no price per token, and a dollar limit
     * must hold for it too. A call settles at what it cost.
     *
     * spec: brief/network.md#предоставление-и-пределы
     */
    public const MEDIA_RESERVE = ['image' => 0.5, 'voice' => 0.2, 'film' => 6.0, 'vision' => 0.1, 'speech' => 0.2, 'video' => 0.5];

    /**
     * Reserves the worst case of a call: the input and the answer at most ($maxTokens, else the ceiling of the model);
     * the sum by the price of the model, 0 when nobody pays or the price is unknown; a call of media reserves at least
     * MEDIA_RESERVE of its kind, but no more than what is left of a dollar limit.
     *
     * @throws ModelCallError reason limit, resetsAt — the start of the next period
     */
    public function reserve(Member $agent, SharedModel $model, int $inputTokens, ?int $maxTokens, string $callKey): void {
        $ceiling = $model->about->maxOutput !== null && $model->about->maxOutput > 0 ? $model->about->maxOutput : self::OUTPUT_DEFAULT;
        $output = $maxTokens !== null && $maxTokens >= 1 ? min($maxTokens, $ceiling) : $ceiling;
        $input = max(0, $inputTokens);
        $limit = $this->shares->limitOf($agent);
        [$start, $next] = self::bounds($limit['period'] ?? 'day', $this->now());
        $usd = $model->about->paid === 'none' ? 0.0 : self::price($model->about->price, $input, $output);
        $floor = $model->about->paid === 'none' ? 0.0 : (self::MEDIA_RESERVE[$model->kind] ?? 0.0);
        if ($floor > $usd) {
            // under a small limit a call of media goes ahead while some of it is left, and settles at what it cost
            $cap = $limit['usd'] ?? null;
            if ($cap !== null) {
                $used = $this->store->usageOf($agent->id, $start);
                $floor = min($floor, max(1e-6, $cap - $used['usd'] - $used['reservedUsd']));
            }
            $usd = $floor;
        }
        $reserved = $this->store->reserve($agent->id, $start, $callKey, $model->ref, $model->name, $model->kind, $model->about->paid, $input + $output, $usd, $limit['tokens'] ?? null, $limit['usd'] ?? null);
        if (!$reserved) {
            if ($this->told !== null && $this->store->markTold($agent->id, $start)) {
                try {
                    ($this->told)($agent, $next);
                } catch (\Throwable) {
                    // the refusal goes on whether the owner was told or not
                }
            }
            throw new ModelCallError('insufficient_credits', 'limit', null, $next, t('peer.model_ledger.limit'), A2a::ERR_LIMIT);
        }
    }

    /**
     * Replaces the reserve of a call by what it cost; a call settled once is not settled again. Nobody pays for a
     * model paid "none": only its tokens count.
     */
    public function settle(Member $agent, string $callKey, int $inputTokens, int $outputTokens, float $usd, string $paid, string $state, ?string $errorKind = null): void {
        $usd = $paid === 'none' || !is_finite($usd) ? 0.0 : max(0.0, $usd);
        $this->store->settle($agent->id, $callKey, max(0, $inputTokens), max(0, $outputTokens), $usd, $paid, $state, $errorKind);
    }

    /**
     * The limit of the participant and what it used in the current period.
     *
     * @return array{usd: ?float, tokens: ?int, period: string, usedUsd: float, usedTokens: int, resetsAt: ?int}
     */
    public function state(Member $agent): array {
        $limit = $this->shares->limitOf($agent);
        $period = $limit['period'] ?? 'day';
        [$start, $next] = self::bounds($period, $this->now());
        $used = $this->store->usageOf($agent->id, $start);
        return [
            'usd' => $limit['usd'] ?? null,
            'tokens' => $limit['tokens'] ?? null,
            'period' => $period,
            'usedUsd' => $used['usd'],
            'usedTokens' => $used['tokens'],
            'resetsAt' => $limit === null ? null : $next,
        ];
    }

    /**
     * Gives back the reserves of calls open longer than $olderThan seconds; 0 — every open call, after a restart.
     *
     * @return int how many calls were found lost
     */
    public function sweep(int $olderThan = self::STALE): int {
        return $this->store->sweep($this->now() - max(0, $olderThan) + ($olderThan === 0 ? 1 : 0));
    }

    /**
     * What the participant called in the current period of $period, by the names it called them.
     *
     * @return list<array{model: string, calls: int, tokens: int, usd: float}>
     */
    public function usage(Member $agent, string $period): array {
        [$start] = self::bounds(in_array($period, ModelShares::PERIODS, true) ? $period : 'day', $this->now());
        return $this->store->callUsage($agent->id, $start);
    }

    /**
     * What every participant called since a time.
     *
     * spec: brief/network.md#расход-и-стоимость-моделей-соседа
     * @return list<array{principal: int, model: string, calls: int, tokens: int, usd: float}>
     */
    public function given(int $since): array {
        return $this->store->givenUsage($since);
    }

    /**
     * The start of the period that holds $at and the start of the next one, by the time of the instance (UTC, as the
     * daily cap of spend): a week from Monday, a month from its first day.
     *
     * @return array{int, int}
     */
    public static function bounds(string $period, int $at): array {
        $day = (new DateTimeImmutable('@' . $at))->setTimezone(new DateTimeZone('UTC'))->setTime(0, 0);
        return match ($period) {
            'week' => [
                ($monday = $day->modify('-' . ((int) $day->format('N') - 1) . ' days'))->getTimestamp(),
                $monday->modify('+7 days')->getTimestamp(),
            ],
            'month' => [
                ($first = $day->modify('first day of this month'))->getTimestamp(),
                $first->modify('first day of next month')->getTimestamp(),
            ],
            default => [$day->getTimestamp(), $day->modify('+1 day')->getTimestamp()],
        };
    }

    /**
     * What a call cost by this agent's count, when the provider did not say: a call broken off mid-answer.
     *
     * spec: brief/network.md#пограничные-случаи-провайдер-и-отдающий
     */
    public static function costOf(SharedModel $model, int $input, int $output): float {
        return $model->about->paid === 'none' ? 0.0 : self::price($model->about->price, max(0, $input), max(0, $output));
    }

    /** @param array<string, float> $price */
    private static function price(array $price, int $input, int $output): float {
        $usd = ($price['mtok_in'] ?? 0.0) * (float) $input / 1_000_000.0 + ($price['mtok_out'] ?? 0.0) * (float) $output / 1_000_000.0 + ($price['call'] ?? 0.0);
        return is_finite($usd) && $usd > 0.0 ? $usd : 0.0;
    }

    private function now(): int {
        return $this->clock === null ? time() : ($this->clock)();
    }
}
