<?php

declare(strict_types=1);

namespace OpenCCK\Test\Tools;

/**
 * The check of the words behind bin/glossary.php: reads the rules and the entries from brief/glossary.md, tells which
 * files a rule judges, counts the matches and compares the counts with the baseline. A development tool: it lives
 * with the tests and runs by hand, not in composer check.
 *
 * spec: brief/glossary.md#как-пользоваться-словарём
 */
final class GlossaryCheck {
    /**
     * files never judged: the glossary itself and the tests of this check (they quote the forbidden words on purpose),
     * the history of the schema (the migrations and the test that starts from the schema before them), foreign and
     * temporary files
     */
    private const SKIPPED = '~^(?:references|docs|plans|graphify-out|\.claude)/|(?:^|/)(?:vendor|node_modules|migrations)/|^ROADMAP_|^brief/glossary\.md$|^test/Unit/Tools/|^test/Integration/UpgradeTest\.php$~';
    private const CODE = '~\.(?:php|go|ts|vue|js|py)$~';

    /** @return list<GlossaryRule> */
    public static function rules(string $glossary): array {
        $rules = [];
        foreach (self::rows(self::section($glossary, 'Правила проверки')) as $cells) {
            if (count($cells) < 4 || preg_match('~^G-\d+$~', $cells[0]) !== 1) {
                continue;
            }
            $scopes = array_values(array_filter(array_map('trim', explode(',', $cells[2])), static fn(string $s): bool => $s !== ''));
            $except = self::code($cells[4] ?? '');
            $rules[] = new GlossaryRule($cells[0], $scopes, self::code($cells[3]), $except === '' ? null : $except);
        }
        return $rules;
    }

    /**
     * The lines where the rule finds its word, with how many times. A word at the end of a line sees the next line, so a
     * qualifier wrapped onto it still counts; the match itself is counted on the line where it starts.
     *
     * @return array<int, int> line number (from 1) => matches
     */
    public static function matches(GlossaryRule $rule, string $text): array {
        $lines = preg_split('~\R~u', $text) ?: [];
        $except = $rule->except;
        if ($except !== null) {
            $lines = array_map(static fn(string $l): string => (string) preg_replace('~' . $except . '~u', '', $l), $lines);
        }
        $found = [];
        foreach ($lines as $i => $line) {
            $joined = $line . "\n" . ($lines[$i + 1] ?? '');
            preg_match_all('~' . $rule->pattern . '~u', $joined, $m, PREG_OFFSET_CAPTURE);
            $n = count(array_filter($m[0], static fn(array $hit): bool => $hit[1] < strlen($line)));
            if ($n > 0) {
                $found[$i + 1] = $n;
            }
        }
        return $found;
    }

    /**
     * What a file is to the rules: spec, journal, ru, en, code; null — it is not judged. The path is from the main
     * repository. A journal (the history and the journal of the components) records the old names of the code as facts,
     * so only the rules of words look into it.
     */
    public static function scope(string $path): ?string {
        $path = str_replace('\\', '/', $path);
        if (preg_match(self::SKIPPED, $path) === 1) {
            return null;
        }
        if (preg_match('~^packages/i18n/lang/(\w+)\.php$~', $path, $m) === 1) {
            return in_array($m[1], ['ru', 'en'], true) ? $m[1] : null;
        }
        if ($path === 'brief/history.md' || $path === 'packages/README.md') {
            return 'journal';
        }
        if (preg_match('~^brief/.+\.md$|(?:^|/)(?:BRIEF|CLAUDE|README(?:\.\w+)?)\.md$~', $path) === 1) {
            return 'spec';
        }
        return preg_match(self::CODE, $path) === 1 ? 'code' : null;
    }

    /**
     * The entries whose wave has passed, with the class each names: the first name in backquotes of the English
     * column that looks like a class.
     *
     * @return array<string, string> entry => class
     */
    public static function entriesInForce(string $glossary): array {
        $passed = [];
        foreach (self::rows(self::section($glossary, 'Волны')) as $cells) {
            if (count($cells) >= 3 && str_starts_with(mb_strtolower($cells[2]), 'пройден')) {
                $passed[$cells[0]] = true;
            }
        }
        $entries = [];
        $wave = null;
        foreach (preg_split('~\R~u', self::section($glossary, 'Сущности по группам')) ?: [] as $line) {
            if (preg_match('~^###\s.*\((В\d+)\)\s*$~u', $line, $m) === 1) {
                $wave = $m[1];
                continue;
            }
            $cells = self::cells($line);
            if ($wave === null || !isset($passed[$wave]) || count($cells) < 3 || preg_match('~^\p{Lu}-\d+$~u', $cells[0]) !== 1) {
                continue;
            }
            if (preg_match('~`([A-Z][A-Za-z0-9]*)`~', $cells[2], $m) === 1) {
                $entries[$cells[0]] = $m[1];
            }
        }
        return $entries;
    }

    /**
     * What is wrong between the entries in force and the code.
     *
     * @param array<string, string> $entries entry => class
     * @param array<string, string> $classes class => its docblock
     * @return list<string>
     */
    public static function classLinks(array $entries, array $classes): array {
        $wrong = [];
        foreach ($entries as $entry => $class) {
            if (!array_key_exists($class, $classes)) {
                $wrong[] = sprintf('%s: no class %s', $entry, $class);
            } elseif (!str_contains($classes[$class], 'spec:')) {
                $wrong[] = sprintf('%s: the docblock of %s has no spec:', $entry, $class);
            }
        }
        return $wrong;
    }

    /**
     * The counts that grew above the baseline (the check fails) and those that fell below it (the baseline may be
     * lowered).
     *
     * @param array<string, array<string, int>> $counts rule => repository ('' — the main one) => matches
     * @param array<string, array<string, int>> $baseline
     * @return array{list<string>, list<string>}
     */
    public static function compare(array $counts, array $baseline): array {
        $grown = [];
        $shrunk = [];
        $rules = array_unique([...array_keys($counts), ...array_keys($baseline)]);
        sort($rules);
        foreach ($rules as $rule) {
            $repos = array_unique([...array_keys($counts[$rule] ?? []), ...array_keys($baseline[$rule] ?? [])]);
            sort($repos);
            foreach ($repos as $repo) {
                $now = $counts[$rule][$repo] ?? 0;
                $was = $baseline[$rule][$repo] ?? 0;
                $name = $repo === '' ? '(main)' : $repo;
                if ($now > $was) {
                    $grown[] = sprintf('%s %s: %d > %d', $rule, $name, $now, $was);
                } elseif ($now < $was) {
                    $shrunk[] = sprintf('%s %s: %d < %d', $rule, $name, $now, $was);
                }
            }
        }
        return [$grown, $shrunk];
    }

    /** The text of a "## <title>" section, up to the next heading of the same level. */
    private static function section(string $markdown, string $title): string {
        if (preg_match('~^##\s+' . preg_quote($title, '~') . '\s*$(.*?)(?=^##\s|\z)~msu', $markdown, $m) !== 1) {
            return '';
        }
        return $m[1];
    }

    /** @return list<list<string>> the data rows of the tables in a text */
    private static function rows(string $text): array {
        $rows = [];
        foreach (preg_split('~\R~u', $text) ?: [] as $line) {
            $cells = self::cells($line);
            if ($cells !== [] && preg_match('~^:?-+:?$~', $cells[0]) !== 1) {
                $rows[] = $cells;
            }
        }
        return array_slice($rows, 0, null);
    }

    /** @return list<string> the cells of a table row, "\|" read as a pipe; [] — not a row */
    private static function cells(string $line): array {
        $line = trim($line);
        if (!str_starts_with($line, '|') || !str_ends_with($line, '|')) {
            return [];
        }
        $parts = preg_split('~(?<!\\\\)\|~', substr($line, 1, -1)) ?: [];
        return array_map(static fn(string $c): string => trim(str_replace('\|', '|', $c)), $parts);
    }

    /** A cell's text without its backquotes. */
    private static function code(string $cell): string {
        $cell = trim($cell);
        return preg_match('~^`(.*)`$~su', $cell, $m) === 1 ? $m[1] : $cell;
    }
}
