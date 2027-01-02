<?php

declare(strict_types=1);

namespace OpenCCK\Sandbox;

/**
 * Where a command ended: its shell writes the folder into a file of its own, which the executor names and reads once. Not
 * through the output: whatever a command prints, it cannot name a folder there.
 *
 * The file lies in a folder of root that nobody else can list or change, and only its contents belong to the member.
 *
 * spec: brief/connections.md#текущий-каталог-оболочки
 * ref: references/hermes-agent/tools/environments/base_session_env.py@e96221fa:L163-L210 (_wrap_command_script) — hermes
 *      prints a marker into the output after the command; an `exit` loses it and the command can print one itself
 */
final class FolderReport {
    private const PLACE = '/mercurius-folders';
    private const LONGEST = 4096;
    /** what the wrapper writes when the folder the command was to start in is not there */
    public const GONE = '!';

    /** A new empty file the member may write; null — the executor cannot make one, the command runs without a report. */
    public static function open(int $uid): ?string {
        $place = sys_get_temp_dir() . self::PLACE;
        if (!is_dir($place) && !@mkdir($place, 0711) && !is_dir($place)) {
            return null;
        }
        if (is_link($place) || @fileowner($place) !== (function_exists('posix_geteuid') ? posix_geteuid() : @fileowner($place))) {
            return null;
        }
        @chmod($place, 0711);
        $file = $place . '/' . bin2hex(random_bytes(16));
        if (@file_put_contents($file, '') === false) {
            return null;
        }
        if (!@chown($file, $uid) || !@chmod($file, 0600)) {
            @unlink($file);
            return null;
        }
        return $file;
    }

    /** What the shell wrote; the file is gone after it. '' — nothing: cut off, replaced by exec, a trap of its own. */
    public static function take(string $file): string {
        $text = is_link($file) ? false : @file_get_contents($file, false, null, 0, self::LONGEST + 2);
        @unlink($file);
        return $text === false || strlen($text) > self::LONGEST + 1 ? '' : rtrim($text, "\n");
    }
}
