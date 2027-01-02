<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Context;

/**
 * Where a conversation is compacted, as it is set: a share of the model's window, tokens of the whole request, or "auto".
 * Three ways to write one value; what it comes to for a model is counted by ContextBudget::point().
 *
 * spec: brief/agent-loop.md#точка-сжатия
 * ref: references/hermes-agent/agent/context_compressor.py@e96221fa:L2754-L2803 (_compute_threshold_tokens) — hermes has one
 *      percent of the window in its config and a raised one for small windows; the three ways and the levels are ours
 */
final class CompactionPoint {
    public const SHARE = 'share';
    public const TOKENS = 'tokens';
    public const AUTO = 'auto';

    public const MIN_SHARE = 10;
    public const MAX_SHARE = 95;
    public const MIN_TOKENS = 8_000;
    public const MAX_TOKENS = 10_000_000;

    /** "auto" of a big window: its share at the beginning and how far the agent may move it */
    public const AUTO_START = 40;
    public const AUTO_MIN = 25;
    public const AUTO_MAX = 70;
    /** from this window on "auto" is a share; below it a share would leave no room beside the prompt and the tools */
    public const BIG_WINDOW = 512 * 1024;

    private function __construct(public readonly string $kind, public readonly int $value) {}

    public static function auto(): self {
        return new self(self::AUTO, 0);
    }

    /** What a person or a model wrote: `40%`, `400k`, `1.5m`, `400 000`, `auto`; null — not a value. */
    public static function parse(string $text): ?self {
        $text = strtolower(trim($text));
        if ($text === self::AUTO) {
            return self::auto();
        }
        if (strlen($text) > 16) {
            return null;
        }
        $text = (string) preg_replace('~(?<=\d)[ _](?=\d)~', '', $text);
        if (preg_match('~^([1-9]\d?)%$~', $text, $m) === 1) {
            $share = (int) $m[1];
            return $share < self::MIN_SHARE || $share > self::MAX_SHARE ? null : new self(self::SHARE, $share);
        }
        if (preg_match('~^(\d{1,8})(?:[.,](\d))?\s*([km]?)$~', $text, $m) !== 1 || ($m[2] !== '' && $m[3] === '')) {
            return null;
        }
        $unit = ['' => 1, 'k' => 1_000, 'm' => 1_000_000][$m[3]];
        $tokens = (int) $m[1] * $unit + ($m[2] === '' ? 0 : (int) $m[2] * intdiv($unit, 10));
        return $tokens < self::MIN_TOKENS || $tokens > self::MAX_TOKENS ? null : new self(self::TOKENS, $tokens);
    }

    /** As it is written in the database and in a setting. */
    public function __toString(): string {
        return match ($this->kind) {
            self::SHARE => $this->value . '%',
            self::TOKENS => (string) $this->value,
            default => self::AUTO,
        };
    }

    /** More tokens than this many for some model: what only who chooses models may set for others to spend. */
    public function above(int $tokens): bool {
        return $this->kind === self::SHARE || ($this->kind === self::TOKENS && $this->value > $tokens);
    }
}
