<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent;

/**
 * The marker of an answer with nothing to tell, read the same way by every place that decides whether to send it.
 *
 * A chat keeps the strict rule: the answer starts with the marker. A run nobody waits on at once (a job, the
 * initiative) takes the loose one: the marker opening or ending the answer, or alone on its first or last non-empty
 * line — models write "Nothing new. [SILENT]" — while a marker in the middle of a sentence stays text.
 *
 * spec: brief/scheduler.md#молчание-задания
 * ref: references/hermes-agent/gateway/response_filters.py@e96221fa:L151-L168 (is_autonomous_silence_response) — the
 *      loose rule for cron and webhooks: the bracketed marker opening the answer, or a marker alone on its first or last
 *      line; L79-L85 (is_intentional_silence_response) — the exact rule of a chat. Here only [SILENT] is a marker, a chat
 *      keeps its rule of the marker at the start, and a job also takes the marker that ends its answer: "Nothing new.
 *      [SILENT]" on one line went out as a report.
 */
final class Silence {
    public const MARKER = '[SILENT]';

    /** A chat: the answer starts with the marker. */
    public static function opens(string $text): bool {
        return str_starts_with(ltrim($text), self::MARKER);
    }

    /** A run nobody waits on: the answer starts or ends with the marker, or its first or last line is the marker alone. */
    public static function autonomous(string $text): bool {
        $text = trim($text);
        if ($text === '') {
            return false;
        }
        if (self::opens($text) || str_ends_with(rtrim($text, " \t*_`.!"), self::MARKER)) {
            return true;
        }
        $lines = array_values(array_filter(array_map('trim', preg_split('~\R~u', $text) ?: []), static fn(string $l): bool => $l !== ''));
        if ($lines === []) {
            return false;
        }
        return self::alone($lines[0]) || self::alone($lines[count($lines) - 1]);
    }

    /** The marker alone on a line, maybe with a dot or bold marks around it. */
    private static function alone(string $line): bool {
        return trim($line, " \t*_`.!。") === self::MARKER;
    }
}
