<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

/**
 * A settings file (`.mercurius/settings.json`): how the client app looks where the file belongs. Only the keys named
 * here are taken; they are words and switches of the view and never change rights, tools, confirmations or the model.
 * The files of several levels make one set: the nearer level replaces the value of the farther one, words in the mode
 * `append` add up.
 *
 * spec: brief/client-app.md#файл-настроек
 *
 * @phpstan-type Verbs array{mode: 'append'|'replace', verbs: list<string>}
 * @phpstan-type ViewSettings array{spinnerVerbs?: Verbs, prefersReducedMotion?: bool, promptSuggestionEnabled?: bool}
 * @psalm-type Verbs = array{mode: 'append'|'replace', verbs: list<string>}
 * @psalm-type ViewSettings = array{spinnerVerbs?: Verbs, prefersReducedMotion?: bool, promptSuggestionEnabled?: bool}
 */
final class SettingsFile {
    public const PATH = '.mercurius/settings.json';
    public const MAX_BYTES = 65_536;
    /** words of one file, of all levels together, and characters of one */
    public const VERBS = 200;
    public const VERBS_ALL = 500;
    public const VERB_LENGTH = 40;
    public const FLAGS = ['prefersReducedMotion', 'promptSuggestionEnabled'];

    /** Whether a path names a settings file. */
    public static function names(string $path): bool {
        return preg_match('~(?:^|/)\.mercurius/settings\.json$~D', str_replace('\\', '/', $path)) === 1;
    }

    /**
     * What a file says, by the known keys; null — it is not a JSON object. A value of another kind is left out.
     *
     * @return ViewSettings|null
     */
    public static function parse(string $text): ?array {
        if (strlen($text) > self::MAX_BYTES) {
            return null;
        }
        /** @var mixed $doc */
        $doc = json_decode($text, false, 16);
        return $doc instanceof \stdClass ? self::known((array) json_decode($text, true, 16)) : null;
    }

    /**
     * Why a file must not be written as it is; null — it may. Says the unknown keys too: they would be passed over.
     *
     * @return array{key: string, value: string}|null
     */
    public static function problem(string $text): ?array {
        if (strlen($text) > self::MAX_BYTES || self::parse($text) === null) {
            return ['key' => 'tool.write_file.settings_not_json', 'value' => (string) self::MAX_BYTES];
        }
        /** @var array<array-key, mixed> $doc */
        $doc = (array) json_decode($text, true, 16);
        $bad = array_keys(array_diff_key($doc, self::known($doc)));
        return $bad === [] ? null : ['key' => 'tool.write_file.settings_keys', 'value' => mb_substr(implode(', ', $bad), 0, 200)];
    }

    /**
     * The known keys of what a file or a machine said, checked.
     *
     * @param array<array-key, mixed> $doc
     * @return ViewSettings
     */
    public static function known(array $doc): array {
        $out = [];
        $verbs = self::verbs($doc['spinnerVerbs'] ?? null);
        if ($verbs !== null) {
            $out['spinnerVerbs'] = $verbs;
        }
        foreach (self::FLAGS as $flag) {
            /** @var mixed $value */
            $value = $doc[$flag] ?? null;
            if (is_bool($value)) {
                $out[$flag] = $value;
            }
        }
        return $out;
    }

    /** @return Verbs|null */
    private static function verbs(mixed $raw): ?array {
        $mode = is_array($raw) ? ($raw['mode'] ?? null) : null;
        $words = is_array($raw) ? ($raw['verbs'] ?? null) : null;
        if (($mode !== 'append' && $mode !== 'replace') || !is_array($words)) {
            return null;
        }
        $out = [];
        /** @var mixed $word */
        foreach ($words as $word) {
            // a word is drawn as it is: no control, invisible or direction characters
            $clean = is_string($word) ? self::clean($word) : '';
            if ($clean !== '' && mb_strlen($clean) <= self::VERB_LENGTH && count($out) < self::VERBS) {
                $out[] = $clean;
            }
        }
        return ['mode' => $mode, 'verbs' => self::unique($out)];
    }

    private static function clean(string $word): string {
        return trim(preg_replace('/\s+/u', ' ', preg_replace('/\p{C}+/u', '', $word) ?? '') ?? '');
    }

    /**
     * @param list<string> $words
     * @return list<string>
     */
    private static function unique(array $words): array {
        $out = [];
        foreach ($words as $word) {
            if (!in_array($word, $out, true)) {
                $out[] = $word;
            }
        }
        return $out;
    }

    /**
     * One set of the levels, from the farthest to the nearest. An empty `replace` brings back the words of the app.
     *
     * @param list<ViewSettings> $levels
     * @return ViewSettings
     */
    public static function merge(array $levels): array {
        $out = [];
        foreach ($levels as $level) {
            $verbs = $level['spinnerVerbs'] ?? null;
            $before = $out['spinnerVerbs'] ?? null;
            $out = $level + $out;
            if ($verbs === null) {
                continue;
            }
            if ($verbs['mode'] === 'replace') {
                $out['spinnerVerbs'] = $verbs['verbs'] === [] ? ['mode' => 'append', 'verbs' => []] : $verbs;
            } elseif ($before !== null) {
                $out['spinnerVerbs'] = ['mode' => $before['mode'], 'verbs' => array_slice(self::unique([...$before['verbs'], ...$verbs['verbs']]), 0, self::VERBS_ALL)];
            }
        }
        return $out;
    }
}
