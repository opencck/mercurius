<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Self;

/**
 * The texts of self_info cut into pieces and searched by words: a long topic goes out in parts, and a detail is found by
 * the words of a question, so neither the prompt nor the index of topics has to name it.
 *
 * Pure: the texts come from the caller at the moment of the call, nothing is kept between callers.
 *
 * spec: brief/agent-loop.md#поиск-и-части-справки
 * ref: references/hermes-agent/tools/tool_search_catalog.py@e96221fa:L176-L208 (search_catalog) — words ranked by how
 *      rare they are; hermes wants every word of the query, a question in plain words has too many of them, so here a
 *      piece with more of the rare ones wins
 */
final class HelpText {
    /** letters of a word that are compared: the endings of Russian words differ between a question and a text */
    private const STEM = 5;

    /**
     * Pieces of at most $max characters, cut between lines, a long line between sentences.
     *
     * @param positive-int $max
     * @return list<string>
     */
    public static function pieces(string $text, int $max): array {
        $units = [];
        foreach (explode("\n", trim($text)) as $line) {
            if (mb_strlen($line) <= $max) {
                $units[] = ["\n", $line];
                continue;
            }
            $glue = "\n";
            $sentences = preg_split('~(?<=[.!?;])\s+|(?<=[。！？；])~u', $line, -1, PREG_SPLIT_NO_EMPTY);
            foreach ($sentences === false ? [$line] : $sentences as $sentence) {
                foreach (mb_str_split($sentence, $max) as $bit) {
                    $units[] = [$glue, $bit];
                    $glue = ' ';
                }
            }
        }
        $pieces = [];
        $current = '';
        foreach ($units as [$glue, $unit]) {
            if ($current !== '' && mb_strlen($current . $glue . $unit) > $max) {
                $pieces[] = trim($current);
                $current = '';
            }
            $current .= ($current === '' ? '' : $glue) . $unit;
        }
        if (trim($current) !== '') {
            $pieces[] = trim($current);
        }
        return array_values(array_filter($pieces, static fn(string $p): bool => $p !== ''));
    }

    /**
     * The indexes of the texts that carry the words of the query, the best first.
     *
     * @param list<string> $texts
     * @return list<int>
     */
    public static function search(array $texts, string $query, int $limit): array {
        $words = self::stems($query);
        $docs = array_map(static fn(string $t): array => array_fill_keys(self::stems($t), true), $texts);
        $scores = [];
        foreach ($words as $word) {
            $with = array_keys(array_filter($docs, static fn(array $d): bool => isset($d[$word])));
            foreach ($with as $i) {
                $scores[$i] = ($scores[$i] ?? 0.0) + log(1.0 + (float) count($docs) / (float) count($with));
            }
        }
        $ranked = [];
        foreach ($scores as $i => $score) {
            $ranked[] = [$score, $i];
        }
        usort($ranked, static fn(array $a, array $b): int => [$b[0], $a[1]] <=> [$a[0], $b[1]]);
        return array_map(static fn(array $r): int => $r[1], array_slice($ranked, 0, max(0, $limit)));
    }

    /** @return list<string> beginnings of the words of a text; a run of Chinese characters gives its pairs */
    private static function stems(string $text): array {
        preg_match_all('~\p{Han}+|[^\P{L}\p{Han}]+|\p{N}+~u', mb_strtolower($text), $m);
        $stems = [];
        foreach ($m[0] as $word) {
            if (preg_match('~^\p{Han}~u', $word) === 1) {
                $length = mb_strlen($word);
                for ($i = 0; $i < max(1, $length - 1); $i++) {
                    $stems[mb_substr($word, $i, 2)] = true;
                }
            } elseif (mb_strlen($word) > 2 || ctype_digit($word)) {
                $stems[mb_substr($word, 0, self::STEM)] = true;
            }
        }
        // a key of digits comes back as a number
        return array_map(strval(...), array_keys($stems));
    }
}
