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
        return self::masked($text)[0];
    }

    /** Whether the text of a message carries a value that must not be kept. */
    public static function carries(string $text): bool {
        return self::masked($text)[1];
    }

    /**
     * Whether the argument of /secret carries a value: anything but nothing at all and "- <name>", the removal. A
     * project named "- foo" is a project, so "- foo: name value" carries one. The chat service deletes by this rule.
     *
     * spec: brief/client-app.md#секрет-набранный-в-приложении
     */
    public static function secretCarries(string $argument): bool {
        $argument = trim($argument);
        // the removal: a dash, white space and a name of the vault, nothing after it
        $removal = preg_match('~^-\s+(\S+)$~u', $argument, $m) === 1 && preg_match(\OpenCCK\App\Vault\Vault::NAME_PATTERN, $m[1]) === 1;
        return $argument !== '' && !$removal;
    }

    /**
     * The text with its values masked, and whether any was; a text without one comes back as it is.
     *
     * @return array{string, bool}
     */
    private static function masked(string $text): array {
        $out = [];
        $any = false;
        foreach (CommandBatch::split($text) as $piece) {
            [$shown, $masked] = self::piece($piece);
            $out[] = $shown;
            $any = $any || $masked;
        }
        return $any ? [implode("\n", $out), true] : [$text, false];
    }

    /** @return array{string, bool} */
    private static function piece(string $piece): array {
        $trimmed = trim($piece);
        if (!str_starts_with($trimmed, '/')) {
            $shown = SecretMasker::mask($piece);
            return [$shown, $shown !== $piece];
        }
        [$word, $argument] = array_pad(preg_split('~\s~u', $trimmed, 2) ?: [$trimmed], 2, '');
        $command = strtolower($word);
        // a command addressed to the bot (/secret@bot) is the command, as the chat service reads it
        $base = explode('@', $command, 2)[0];
        $argument = trim($argument);
        $kept = match (true) {
            $base === '/secret' && self::secretCarries($argument) => preg_match('~^([^:\n]{1,100}):~u', $argument, $p) === 1 ? $p[1] . ':' : self::first($argument),
            $base === '/set' && SettingsCommands::carriesSecret($argument) => self::first($argument),
            $base === '/claude' && ClaudeCommands::carriesSecret($argument) => 'code',
            $base === '/antigravity' && AntigravityCommands::carriesSecret($argument) => 'code',
            $base === '/gemini' && GeminiCommands::carriesSecret($argument) => '',
            $base === '/export' && $argument !== '' => '',
            $base === '/import' && !in_array(strtolower($argument), self::IMPORT_WORDS, true) => '',
            $base === '/project' && preg_match('~^(export|import)\s+\S~i', $argument, $m) === 1 => strtolower($m[1]),
            default => null,
        };
        if ($kept === null) {
            $shown = SecretMasker::mask($piece);
            return [$shown, $shown !== $piece];
        }
        return [$word . ($kept === '' ? '' : ' ' . $kept) . ' ' . self::MARK, true];
    }

    private static function first(string $argument): string {
        return (preg_split('~\s+~u', $argument, 2) ?: [''])[0];
    }
}
