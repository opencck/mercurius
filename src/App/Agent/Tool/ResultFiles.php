<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool;

/**
 * The files long results of tools are kept in. They hold pages, mail and answers of services without the frame of
 * outside data, so reading one marks the run again.
 *
 * ref: references/hermes-agent/tools/approval_fetch_exec.py@e96221fa:L1-L8 — one command line is read without a state:
 *      what a file became by earlier commands is not known here either
 * spec: brief/agent-loop.md#запуск-начатый-внешними-данными
 */
final class ResultFiles {
    public const DIR = '.mercurius/results';

    /** The path of a kept result by the hash of its text: another text never lands on it, the same one is known again. */
    public static function path(string $sha256): string {
        return self::DIR . '/' . substr($sha256, 0, 32) . '.txt';
    }

    /** Whether the path is exactly that of a kept result: only such a one is read from the folder of the member. */
    public static function isKept(string $path): bool {
        return preg_match('~^(?:\./)?' . preg_quote(self::DIR, '~') . '/[0-9a-f]{32}\.txt$~D', $path) === 1;
    }

    /** Whether the path is the folder of results, something in it, or leads through it. */
    public static function covers(string $path): bool {
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $part) {
            if ($part === '..' && $parts !== [] && end($parts) !== '..') {
                array_pop($parts);
            } elseif ($part !== '' && $part !== '.') {
                $parts[] = $part;
            }
        }
        return str_contains('/' . implode('/', $parts) . '/', '/' . self::DIR . '/');
    }

    /** Whether a shell command names the folder of results, by name (also after entering the folder above) or by a pattern or a variable in its place. */
    public static function mentionedIn(string $command): bool {
        $plain = str_replace(["'", '"', '\\'], '', $command);
        return preg_match('~\.mercurius/+(?:\./+)*(?:results\b|[^\s;|&]*[*?\[{$])|\.mercurius\b.*\bresults\b~s', $plain) === 1;
    }
}
