<?php

declare(strict_types=1);

namespace OpenCCK\CommandPolicy;

/**
 * The longest command of a shell on a machine, in bytes: what the client puts into the command line of its process whole
 * (clients/connect, shell.MaxCommandOf). Bytes are never fewer than the characters Windows counts.
 *
 * spec: brief/connections.md#предел-команды
 */
final class CommandLimit {
    /** of any shell, for a client that does not name `exec.long` */
    public const OLD = 5000;
    /** a longer text is not read at all: no tool takes one */
    public const SCAN_MAX = 65_536;

    public static function of(string $shell, bool $long = true, bool $windows = false): int {
        return match (true) {
            !$long => self::OLD,
            // MSYS cuts a longer argument without a word
            $shell === 'cmd', $shell === 'bash' && $windows => 8000,
            $shell === 'powershell' => 12000,
            default => 16000,
        };
    }
}
