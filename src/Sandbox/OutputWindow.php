<?php

declare(strict_types=1);

namespace OpenCCK\Sandbox;

use function Mercurius\I18n\t;

/**
 * Keeps the beginning and the end of a stream while it is read, never more than head + tail bytes in memory.
 *
 * ref: references/hermes-agent/tools/environments/base.py@e96221fa:L726-L790 (execute, bounded_capture) — output is
 *      capped while the stream is read, not after it is collected
 */
final class OutputWindow {
    /** a shorter piece of a value says nothing of it */
    private const PIECE = 4;

    private string $head = '';
    private string $tail = '';
    private int $total = 0;

    /**
     * @param positive-int $headBytes
     * @param positive-int $tailBytes
     */
    public function __construct(
        private readonly int $headBytes = 25_000,
        private readonly int $tailBytes = 25_000,
    ) {}

    public function append(string $chunk): void {
        $this->total += strlen($chunk);
        $room = $this->headBytes - strlen($this->head);
        if ($room > 0) {
            $this->head .= substr($chunk, 0, $room);
            $chunk = substr($chunk, $room);
        }
        if ($chunk === '') {
            return;
        }
        $this->tail = substr($this->tail . $chunk, -$this->tailBytes);
    }

    /**
     * @param list<string> $sensitive values given to the command: what the cut left of one at either side is hidden, since the
     *                                mask of whole values does not know a half of it
     */
    public function text(array $sensitive = []): string {
        $skipped = $this->total - strlen($this->head) - strlen($this->tail);
        if ($skipped <= 0) {
            return $this->head . $this->tail;
        }
        [$head, $tail] = [$this->head, $this->tail];
        foreach ($sensitive as $value) {
            for ($n = min(strlen($value) - 1, strlen($head)); $n >= self::PIECE; $n--) {
                if (str_ends_with($head, substr($value, 0, $n))) {
                    $head = substr($head, 0, -$n) . '***';
                    break;
                }
            }
            for ($n = min(strlen($value) - 1, strlen($tail)); $n >= self::PIECE; $n--) {
                if (str_starts_with($tail, substr($value, -$n))) {
                    $tail = '***' . substr($tail, $n);
                    break;
                }
            }
        }
        return sprintf(t('sandbox.output_window.skipped'), $head, $skipped, $tail);
    }

    public function totalBytes(): int {
        return $this->total;
    }
}
