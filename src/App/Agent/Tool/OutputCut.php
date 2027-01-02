<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool;

use function Mercurius\I18n\t;

/**
 * The beginning and the end of a long output, cut at line breaks, with the numbers of the lines left out.
 *
 * ref: references/hermes-agent/tools/tool_output_truncate.py@e96221fa:L12-L22 (HEAD_RATIO, head_tail_split) — 40% of the
 *      beginning and 60% of the end: an error is in the end; the cut at line breaks is ours
 * spec: brief/agent-loop.md#файлы-результатов
 */
final class OutputCut {
    private const HEAD = 0.4;

    private function __construct(
        public readonly string $head,
        public readonly string $tail,
        /** characters left out */
        public readonly int $skipped,
        /** numbers of the lines left out, from one; a line cut in the middle is among them */
        public readonly int $from,
        public readonly int $to,
    ) {}

    /**
     * @param positive-int $keep characters kept at most
     * @return ?self null — the text is not longer than that
     */
    public static function of(string $text, int $keep): ?self {
        $length = mb_strlen($text);
        if ($length <= $keep) {
            return null;
        }
        $first = (int) ((float) $keep * self::HEAD);
        $head = mb_substr($text, 0, $first);
        $tail = mb_substr($text, $length - ($keep - $first));
        // a line is not cut unless it is most of the piece
        $break = strrpos($head, "\n");
        if ($break !== false && $break * 2 >= strlen($head)) {
            $head = substr($head, 0, $break + 1);
        }
        $break = strpos($tail, "\n");
        if ($break !== false && $break * 2 <= strlen($tail)) {
            $tail = substr($tail, $break + 1);
        }
        $from = substr_count($head, "\n") + 1;
        $lines = substr_count(rtrim($text, "\n"), "\n") + 1;
        $shown = $tail === '' ? 0 : substr_count(rtrim($tail, "\n"), "\n") + 1;
        $whole = str_ends_with(substr($text, 0, strlen($text) - strlen($tail)), "\n");
        return new self($head, $tail, $length - mb_strlen($head) - mb_strlen($tail), $from, max($from, $lines - $shown + ($whole ? 0 : 1)));
    }

    /** The two pieces with a word about what is left out between them. */
    public function joined(): string {
        return $this->head . sprintf(t('tool.tool_executor.window_gap'), $this->skipped) . $this->tail;
    }

    /**
     * The same by bytes, for a console with a limit of its own.
     *
     * @param positive-int $bytes
     */
    public static function bytes(string $text, int $bytes): ?self {
        $length = strlen($text);
        return $length <= $bytes ? null : self::of($text, max(1, (int) floor((float) mb_strlen($text) * (float) $bytes / (float) $length)));
    }
}
