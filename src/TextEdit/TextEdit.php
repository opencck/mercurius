<?php

declare(strict_types=1);

namespace OpenCCK\TextEdit;

/**
 * Replaces named pieces of a text by others. A model copies a piece not letter for letter, so after the exact match whole
 * lines are compared without what a copy loses: the spaces at their ends, the number of spaces inside, typographic signs.
 * Every line still has to match: a place that only resembles the piece is never taken.
 *
 * No input or output and no words here: the sandbox and the machines of members use it alike.
 *
 * spec: brief/connections.md#запись-содержимого-и-точечная-правка
 * ref: references/hermes-agent/tools/fuzzy_match.py@e96221fa:L289-L298 (STRATEGIES) — the order from the exact match on; its
 *      `indentation_flexible` and `trimmed_boundary` find nothing `line_trimmed` does not. Not taken: the two that go by
 *      resemblance (L302) and `escape_normalized` — a literal \n of the call may be meant for the file as it is
 */
final class TextEdit {
    public const EXACT = 'exact';
    public const TRIMMED = 'trimmed';
    public const SPACES = 'spaces';
    public const TYPOGRAPHY = 'typography';
    public const APPLIED = 'applied';

    private const BOM = "\xEF\xBB\xBF";
    /** places named when a piece is found several times; closest lines shown when it is not found */
    private const PLACES = 5;
    private const CLOSEST = 3;
    /** characters of one line shown and of all of them; a longer text is not searched for the closest lines */
    private const LINE_SHOWN = 200;
    private const SHOWN = 2_000;
    private const SEARCHED = 262_144;
    private const SIGNS = [
        "\u{2018}" => "'", "\u{2019}" => "'", "\u{201A}" => "'", "\u{201C}" => '"', "\u{201D}" => '"', "\u{201E}" => '"', "\u{00AB}" => '"', "\u{00BB}" => '"',
        "\u{2013}" => '-', "\u{2014}" => '-', "\u{2212}" => '-', "\u{2011}" => '-', "\u{2026}" => '...', "\u{00A0}" => ' ', "\u{202F}" => ' ', "\u{2009}" => ' ',
    ];

    /**
     * Every edit in turn, each on what the one before it left; the line breaks and the mark of the encoding stay.
     *
     * @param list<Edit> $edits
     * @throws EditFailure none of them is made
     */
    public static function apply(string $content, array $edits): Applied {
        if (str_contains($content, "\0") || !mb_check_encoding($content, 'UTF-8')) {
            throw new EditFailure(1, Miss::NotText);
        }
        $bom = str_starts_with($content, self::BOM) ? self::BOM : '';
        $text = substr($content, strlen($bom));
        // only a file whose every line ends so is brought to \n and back: a mixed one keeps what it has
        $crlf = str_contains($text, "\r\n") && substr_count($text, "\n") === substr_count($text, "\r\n");
        $text = $crlf ? str_replace("\r\n", "\n", $text) : $text;
        $spots = [];
        foreach ($edits as $i => $edit) {
            [$text, $spots[]] = self::one($text, str_replace("\r\n", "\n", $edit->old), str_replace("\r\n", "\n", $edit->new), $edit->all, $i + 1);
        }
        $text = $bom . ($crlf ? str_replace("\n", "\r\n", $text) : $text);
        return new Applied($text, $spots, $text !== $content);
    }

    /** @return array{string, array{line: int, count: int, how: string}} */
    private static function one(string $text, string $old, string $new, bool $all, int $index): array {
        $wrong = match (true) {
            $old === '' => Miss::Empty,
            trim($old) === '' => Miss::Blank,
            $old === $new => Miss::Same,
            default => null,
        };
        if ($wrong !== null) {
            throw new EditFailure($index, $wrong);
        }
        foreach ([self::EXACT, self::TRIMMED, self::SPACES, self::TYPOGRAPHY] as $how) {
            $places = $how === self::EXACT ? self::exact($text, $old) : self::lines($text, $old, $how);
            if ($places === []) {
                continue;
            }
            if (count($places) > 1 && !$all) {
                throw new EditFailure($index, Miss::Several, count($places), self::placesOf($text, $places));
            }
            $line = substr_count($text, "\n", 0, $places[0][0]) + 1;
            foreach (array_reverse($places) as [$from, $length]) {
                $put = $how === self::EXACT ? $new : self::indented(substr($text, $from, $length), $old, $new);
                $text = substr_replace($text, $put, $from, $length);
            }
            return [$text, ['line' => $line, 'count' => count($places), 'how' => $how]];
        }
        // ref: references/hermes-agent/tools/fuzzy_match.py@e96221fa:L331-L336 (is_already_applied) — the same call sent again
        if (strlen(trim($new)) >= 8 && ($at = strpos($text, $new)) !== false) {
            return [$text, ['line' => substr_count($text, "\n", 0, $at) + 1, 'count' => 0, 'how' => self::APPLIED]];
        }
        throw new EditFailure($index, Miss::None, 0, self::closest($text, $old));
    }

    /** @return list<array{int, int}> the offset and the length of each place, none over another */
    private static function exact(string $text, string $old): array {
        $places = [];
        for ($at = strpos($text, $old); $at !== false; $at = strpos($text, $old, $at + strlen($old))) {
            $places[] = [$at, strlen($old)];
        }
        return $places;
    }

    /** @return list<array{int, int}> whole lines that are the lines of $old by this way of reading them */
    private static function lines(string $text, string $old, string $how): array {
        $ends = str_ends_with($old, "\n");
        $wanted = array_map(static fn(string $line): string => self::read($line, $how), explode("\n", $ends ? substr($old, 0, -1) : $old));
        if (implode('', $wanted) === '') {
            return [];
        }
        $lines = explode("\n", $text);
        $read = array_map(static fn(string $line): string => self::read($line, $how), $lines);
        $n = count($wanted);
        $places = [];
        $offset = 0;
        for ($i = 0; $i + $n <= count($lines);) {
            if ($read[$i] !== $wanted[0] || array_slice($read, $i, $n) !== $wanted) {
                $offset += strlen($lines[$i++]) + 1;
                continue;
            }
            $length = strlen(implode("\n", array_slice($lines, $i, $n)));
            $i += $n;
            // the break after the last line goes with the piece when the piece ends with one
            $places[] = [$offset, $length + ($ends && $i < count($lines) ? 1 : 0)];
            $offset += $length + 1;
        }
        return $places;
    }

    private static function read(string $line, string $how): string {
        if ($how === self::TYPOGRAPHY) {
            $line = strtr($line, self::SIGNS);
        }
        return trim($how === self::TRIMMED ? $line : (string) preg_replace('~[ \t]+~', ' ', $line), " \t\r");
    }

    /**
     * The replacement with the indentation of the file, when the one of the call differs from it.
     *
     * ref: references/hermes-agent/tools/fuzzy_match.py@e96221fa:L676-L706 (_reindent_replacement)
     */
    private static function indented(string $place, string $old, string $new): string {
        $given = self::indent($old);
        $real = self::indent($place);
        if ($given === $real) {
            return $new;
        }
        return implode("\n", array_map(static fn(string $line): string => match (true) {
            trim($line) === '' => $line,
            $given === '' || str_starts_with($line, $given) => $real . substr($line, strlen($given)),
            default => $real . ltrim($line, " \t"),
        }, explode("\n", $new)));
    }

    private static function indent(string $text): string {
        foreach (explode("\n", $text) as $line) {
            if (trim($line) !== '') {
                return substr($line, 0, strspn($line, " \t"));
            }
        }
        return '';
    }

    /** @param list<array{int, int}> $places */
    private static function placesOf(string $text, array $places): string {
        $lines = explode("\n", $text);
        $shown = [];
        foreach (array_slice($places, 0, self::PLACES) as [$at]) {
            $n = substr_count($text, "\n", 0, $at);
            $shown[] = sprintf('%d| %s', $n + 1, mb_substr(trim($lines[$n]), 0, 80));
        }
        return implode("\n", $shown);
    }

    /**
     * The lines most like the first line of the piece, with two around each.
     *
     * ref: references/hermes-agent/tools/fuzzy_match.py@e96221fa:L770-L812 (find_closest_lines)
     */
    private static function closest(string $text, string $old): string {
        $wanted = array_values(array_filter(array_map('trim', explode("\n", $old)), static fn(string $l): bool => $l !== ''));
        if ($wanted === [] || strlen($text) > self::SEARCHED) {
            return '';
        }
        $anchor = mb_strcut($wanted[0], 0, self::LINE_SHOWN);
        $lines = explode("\n", $text);
        $alike = [];
        foreach ($lines as $i => $line) {
            $line = mb_strcut(trim($line), 0, self::LINE_SHOWN);
            if ($line !== '') {
                similar_text($anchor, $line, $percent);
                if ($percent > 30) {
                    $alike[$i] = $percent;
                }
            }
        }
        arsort($alike);
        $shown = '';
        $last = -1;
        $around = array_slice(array_keys($alike), 0, self::CLOSEST);
        sort($around);
        foreach ($around as $at) {
            for ($i = max(0, $last + 1, $at - 2); $i <= min(count($lines) - 1, $at + 2); $i++) {
                $row = sprintf("%d| %s\n", $i + 1, mb_substr($lines[$i], 0, self::LINE_SHOWN));
                if (mb_strlen($shown . $row) > self::SHOWN) {
                    return rtrim($shown, "\n");
                }
                $shown .= $row;
                $last = $i;
            }
        }
        return rtrim($shown, "\n");
    }
}
