<?php

declare(strict_types=1);

namespace OpenCCK\CommandPolicy;

use function Mercurius\I18n\t;

/**
 * A command as the approval card shows it: runs of blanks are one space (padding cannot push the dangerous part out of
 * sight), control characters are visible marks (a carriage return or an escape cannot overwrite what is shown), and a
 * long command keeps its beginning and its end with the number of characters left out between them.
 *
 * spec: brief/agent-loop.md#приостановленный-вызов-и-исход
 */
final class CardText {
    private const HEAD = 1200;
    private const TAIL = 600;

    public static function command(string $command): string {
        $text = (string) preg_replace('~[ \t]+~', ' ', trim($command));
        $text = (string) preg_replace_callback('~[\x00-\x08\x0a-\x1f\x7f]~', static fn(array $m): string => sprintf('\\x%02x', ord($m[0])), $text);
        $length = mb_strlen($text);
        if ($length <= self::HEAD + self::TAIL) {
            return $text;
        }
        return mb_substr($text, 0, self::HEAD) . ' ' . sprintf(t('commandpolicy.card.skipped'), $length - self::HEAD - self::TAIL) . ' ' . mb_substr($text, -self::TAIL);
    }
}
