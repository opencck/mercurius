<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Context;

/**
 * The response limit of one model call: how many tokens the answer with its reasoning may take. The setting, else a share
 * of the model's own most, is what is wanted; the model, its window and the budget of the run cut it down, a cut answer
 * raises it.
 *
 * spec: brief/agent-loop.md#обрыв-ответа-по-пределу
 * ref: references/hermes-agent/agent/turn_truncation.py@e96221fa:L390-L406 (boosted_output_cap) — the formula of a raise;
 *      «a ceiling past the model limit only buys a provider 400»
 * ref: references/hermes-agent/agent/anthropic_adapter.py@e96221fa:L122-L143 (_ANTHROPIC_OUTPUT_LIMITS) — hermes asks for
 *      the whole limit of the model; here the limit is reserved from the budget of the run, so the base is a share of it
 */
final class ResponseLimit {
    public const FLOOR = 4_096;
    /** percent of the model's own most that is asked when the setting names no number */
    public const SHARE = 80;
    /** tokens below what the provider says the credit holds: it counts the input a little differently */
    private const CREDIT_MARGIN = 64;
    /** tokens kept free in the window beside the input and the answer: the input is an estimate */
    public const WINDOW_MARGIN = 2_048;
    /** a model whose output limit is not known is never raised above this */
    public const UNKNOWN_MAX = 32_768;
    /** times a cut answer is asked again with a higher limit */
    public const RAISES = 4;

    /**
     * The limit a call begins with: the setting, else a share of the model's most, else what an unknown model gets.
     *
     * @param positive-int|null $setting
     * @param positive-int|null $modelMax
     * @return positive-int
     */
    public static function base(?int $setting, ?int $modelMax): int {
        if ($setting !== null) {
            return max(1, min($setting, $modelMax ?? $setting));
        }
        return $modelMax === null ? self::UNKNOWN_MAX : max(1, intdiv($modelMax * self::SHARE, 100));
    }

    /**
     * What the credit of a prepaid provider still holds, by the words of its refusal; null — it names no number or one too
     * small to answer with.
     *
     * ref: references/hermes-agent/agent/auxiliary_client.py@e96221fa:L6835-L6855 (_affordable_max_tokens_from_error) — «can
     *      only afford 7117»: there is credit, the limit was too large; there for auxiliary calls and from 512 tokens on
     *
     * @return positive-int|null
     */
    public static function affordable(string $refusal): ?int {
        if (preg_match('~can only afford\s+([0-9][0-9,]{0,11})~i', $refusal, $m) !== 1) {
            return null;
        }
        $left = (int) str_replace(',', '', $m[1]) - self::CREDIT_MARGIN;
        return $left >= self::FLOOR ? $left : null;
    }

    /**
     * The wanted limit when it fits, else a step of the base (its half, quarter, …): a few values instead of a new one
     * with every call, since a service may start a process for each. Null — not even the floor fits, see short().
     *
     * @param positive-int $wanted the setting or the raised limit of the run
     * @param positive-int $base the setting
     * @return positive-int|null
     */
    public static function fit(int $wanted, int $base, ?int $modelMax, int $window, int $input, int $budgetLeft): ?int {
        $wanted = max(1, min($wanted, $modelMax ?? $wanted));
        $room = min($window - $input - self::WINDOW_MARGIN, $budgetLeft - $input);
        if ($room >= $wanted) {
            return $wanted;
        }
        $floor = min(self::FLOOR, $base, $wanted);
        for ($step = $base; $step >= $floor; $step = intdiv($step, 2)) {
            if ($step <= $room && $step <= $wanted) {
                return max(1, $step);
            }
        }
        return $floor <= $room ? max(1, $floor) : null;
    }

    /** Which of the two was short when fit() gave null. */
    public static function short(int $window, int $input, int $budgetLeft): ResponseShortage {
        return $budgetLeft - $input <= $window - $input - self::WINDOW_MARGIN ? ResponseShortage::Budget : ResponseShortage::Window;
    }

    /**
     * The limit after an answer was cut at $cut, from try $n on; null — nowhere to raise it.
     *
     * @param positive-int $base
     * @param positive-int $cut
     * @param positive-int $n
     * @return positive-int|null
     */
    public static function raised(int $base, int $cut, int $n, ?int $modelMax): ?int {
        for (; $n <= self::RAISES; $n++) {
            $next = min(self::boosted($base, $cut, $n), $modelMax ?? self::UNKNOWN_MAX);
            if ($next > $cut) {
                return max(1, $next);
            }
        }
        return null;
    }

    /**
     * base * 2^n, never below the one that was cut, at most max(32768, 2 x it).
     *
     * @param positive-int $base
     * @param positive-int $cut
     * @param positive-int $n
     * @return positive-int
     */
    public static function boosted(int $base, int $cut, int $n): int {
        return max(1, min(max($base * (2 ** $n), $cut), max(32768, $cut * 2)));
    }
}
