<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use OpenCCK\App\Agent\Tool\Guard\SecretMasker;

/**
 * The text of a message as others may see and keep it: the value a command carries (`/secret`, `/set` of a secret
 * setting, the code of `/claude` and `/antigravity`, the password of `/export`, `/import` and `/project export|import`)
 * is replaced by a mark, and a secret pasted into an ordinary line is masked. The chat service deletes such a message
 * from the chat; where a copy of it is kept or shown before that (the history of the client app, the event to the
 * other devices, the replay), the copy is this text. The rules are the chat service's own: what it deletes, this masks.
 *
 * spec: brief/client-app.md#секрет-набранный-в-приложении — a secret typed in the app stays out of its history
 * spec: brief/servers.md#как-сделано-хранилище-реестр-и-ssh — a secret that appeared in a chat leaves it
 */
final class CommandSecrets {
    public const MARK = '•••';
    /** the answers to /import that carry no password */
    private const IMPORT_WORDS = ['', 'yes', 'no', 'memory', 'skills'];

    public static function mask(string $text): string {
        $pieces = CommandBatch::split($text);
        $out = [];
        foreach ($pieces as $piece) {
            $out[] = self::piece($piece);
        }
        return implode("\n", $out);
    }

    /** Whether the text of a message carries a value that must not be kept. */
    public static function carries(string $text): bool {
        return self::mask($text) !== $text;
    }

    private static function piece(string $piece): string {
        $trimmed = trim($piece);
        if (!str_starts_with($trimmed, '/')) {
            return SecretMasker::mask($piece);
        }
        [$word, $argument] = array_pad(preg_split('~\s~u', $trimmed, 2) ?: [$trimmed], 2, '');
        $command = strtolower($word);
        $base = explode('@', $command, 2)[0];
        $argument = trim($argument);
        $kept = match (true) {
            $base === '/secret' && $argument !== '' && !str_starts_with($argument, '- ') => self::first($argument),
            $base === '/set' && SettingsCommands::carriesSecret($argument) => self::first($argument),
            $base === '/claude' && ClaudeCommands::carriesSecret($argument) => 'code',
            $base === '/antigravity' && AntigravityCommands::carriesSecret($argument) => 'code',
            $base === '/export' && $argument !== '' => '',
            $base === '/import' && !in_array(strtolower($argument), self::IMPORT_WORDS, true) => '',
            $base === '/project' && preg_match('~^(export|import)\s+\S~i', $argument, $m) === 1 => strtolower($m[1]),
            default => null,
        };
        if ($kept === null) {
            return SecretMasker::mask($piece);
        }
        return $word . ($kept === '' ? '' : ' ' . $kept) . ' ' . self::MARK;
    }

    private static function first(string $argument): string {
        return (preg_split('~\s+~u', $argument, 2) ?: [''])[0];
    }
}
