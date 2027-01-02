<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Context;

/**
 * Token sizes of compaction, all derived from the model's window.
 *
 * spec: brief/agent-loop.md#сжатие-контекста — threshold 75% of the window, 50% from 512K
 * spec: brief/agent-loop.md#объём-беседы-и-порог-сжатия — a place may hold less than the window and compact at its own percent
 * ref: references/hermes-agent/agent/context_compressor.py@e96221fa:L828-L829, L3390-L3391 — summary budget: 20% of
 *      what is compacted, at least 2000 tokens, at most the configured maximum (min(5% of the window, 12000))
 * ref: docs/notes/hermes-agent.md#сжатие-контекста — lean tail: 2.5% of the window, 10–25K tokens; here also at most a
 *      quarter of the window, so small windows still have a middle to compact
 */
final class ContextBudget {
    /** Rough tokens of a text: characters / 4, the same estimate the loop uses. */
    public static function tokens(string $text): int {
        return intdiv(mb_strlen($text), 4);
    }

    /** @param int|null $percent the place's own percent of the window; null — 75%, 50% from 512K */
    public static function threshold(int $window, ?int $percent = null): int {
        return intdiv($window * ($percent ?? ($window >= 512 * 1024 ? 50 : 75)), 100);
    }

    /**
     * What a conversation may hold: the model's window, or less when the place set a limit.
     *
     * ref: references/hermes-agent/agent/context_compressor.py@e96221fa:L2179-L2189 (_resolve_context_length) — a
     *      configured context length over the model's own; here it only lowers the window, never raises it
     */
    public static function window(int $modelWindow, ?int $limit): int {
        return $limit !== null && $limit > 0 ? max(1, min($modelWindow, $limit)) : $modelWindow;
    }

    /**
     * The tokens left for the conversation itself. The system prompt and the tools go with every call and no compaction
     * shortens them, so they stand beside the volume and not inside it: with fifty thousand of them a volume of 131072
     * was over its threshold again right after each compaction.
     *
     * ref: references/hermes-agent/agent/context_compressor.py@e96221fa:L2761-L2766 (_effective_input_window) — hermes
     *      takes the reservation of the answer out of the window; the prompt and the tools it leaves in, and stops after
     *      two compactions that freed nothing (L3018)
     *
     * @param int $full the real window of the model
     * @param int $volume what a conversation may hold (`window()`)
     * @param int $fixed tokens of the system prompt and the tools; 0 — not known
     * @return positive-int
     */
    public static function room(int $full, int $volume, int $fixed): int {
        return max(1, min($volume, max(intdiv($full, 4), $full - $fixed)));
    }

    /** The tokens of a whole request at which its conversation is compacted; never more than 95% of the real window. */
    public static function compactsAt(int $full, int $volume, ?int $percent, int $fixed): int {
        return min($fixed + self::threshold(self::room($full, $volume, $fixed), $percent), self::critical($full));
    }

    /** tokens a compaction leaves beside the protected tail: the summary, what people said, the request in progress */
    private const LEFT_AFTER = 22_000;

    /**
     * The tokens of a whole request at which its conversation is compacted, by the value in force. The prompt and the tools
     * are inside a share and inside a number of tokens; without a value the former count stands.
     *
     * spec: brief/agent-loop.md#точка-сжатия
     *
     * @param int $full the real window of the model
     * @param int $former the window the former count goes by (LLM_CONTEXT_WINDOW at most)
     * @param int $fixed tokens of the system prompt and the tools; 0 — not known
     * @param int|null $budget the tokens of the run: a point past half of them would end it before the first compaction
     */
    public static function point(PointInForce $in, int $full, int $former, int $fixed, ?int $budget = null): int {
        if ($in->value === null) {
            return self::compactsAt($full, self::window($former, $in->tokens), $in->percent, $fixed);
        }
        $least = self::least($full, $fixed);
        $point = max(self::asked($in, $full, $fixed), $least);
        if ($in->ceiling !== null) {
            $point = min($point, max($least, $in->ceiling));
        }
        if ($budget !== null) {
            $point = min($point, max($least, intdiv($budget, 2)));
        }
        return max(1, min($point, self::critical($full)));
    }

    /** What the value says before the room of the prompt, the ceiling and the window have their word. */
    private static function asked(PointInForce $in, int $full, int $fixed): int {
        $value = $in->value;
        return match (true) {
            $value === null => 0,
            $value->kind === CompactionPoint::TOKENS => $value->value,
            $value->kind === CompactionPoint::SHARE => intdiv($full * $value->value, 100),
            // a small window: three quarters of what the prompt and the tools leave, as before
            $full < CompactionPoint::BIG_WINDOW => $fixed + self::threshold(self::room($full, $full, $fixed), 75),
            default => intdiv($full * min(CompactionPoint::AUTO_MAX, max(CompactionPoint::AUTO_MIN, $in->moved ?? CompactionPoint::AUTO_START)), 100),
        };
    }

    /**
     * The lowest point that still frees something: the prompt with the tools and twice the tail with what a compaction
     * leaves. Below it each step would begin another compaction.
     */
    public static function least(int $full, int $fixed): int {
        $room = self::room($full, $full, $fixed);
        return $fixed + min(2 * self::tail($room) + self::LEFT_AFTER, intdiv($room, 2));
    }

    /**
     * What keeps the point from being what the value says; null — nothing does.
     *
     * @return PointNow::FLOOR|PointNow::CEILING|null
     */
    public static function held(PointInForce $in, int $full, int $fixed): ?string {
        if ($in->value === null) {
            return null;
        }
        $asked = self::asked($in, $full, $fixed);
        return match (true) {
            $asked < self::least($full, $fixed) => PointNow::FLOOR,
            $in->ceiling !== null && $asked > $in->ceiling => PointNow::CEILING,
            default => null,
        };
    }

    /** What a conversation may hold beside the prompt and the tools: the tail is a part of it. */
    public static function roomOf(PointInForce $in, int $full, int $former, int $fixed): int {
        return $in->value === null ? self::room($full, self::window($former, $in->tokens), $fixed) : self::room($full, $full, $fixed);
    }

    /** The context is nearly full: no waiting out a pause after failed summaries. */
    public static function critical(int $window): int {
        return intdiv($window * 95, 100);
    }

    public static function tail(int $window): int {
        return min(max(intdiv($window * 25, 1000), 10_000), 25_000, intdiv($window, 4));
    }

    /**
     * The size a summary is asked to keep to.
     *
     * @return positive-int
     */
    public static function summaryTokens(int $compactedTokens, int $window): int {
        $max = max(1, min(intdiv($window, 20), 12_000));
        return max(1, min(max(2000, intdiv($compactedTokens, 5)), $max));
    }

    /**
     * The most a model may write for a summary, its thinking included. Well above the size it is asked to keep to: the
     * limit is there against an answer without end, and a summary cut by it is no summary.
     *
     * ref: references/hermes-agent/agent/context_compressor.py@e96221fa:L835-L837 — "NEVER add a max_tokens wire cap on
     *      the summary call"; a cap stays here, since the budget of the run is reserved by it
     *
     * @param int $full the real window of the model that writes
     * @return positive-int
     */
    public static function summaryCeiling(int $full): int {
        return max(1, min(12_000, intdiv($full, 4)));
    }

    /**
     * The same for the summary written by the model of the turn with the effort of the turn: its thinking is in the
     * answer, and there is more of it than the cheap role has.
     *
     * @return positive-int
     */
    public static function turnSummaryCeiling(int $full): int {
        return max(1, min(24_000, intdiv($full, 4)));
    }
}
