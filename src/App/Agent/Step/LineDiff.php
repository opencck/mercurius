<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Step;

/**
 * The difference of two texts by lines, with the numbers of the lines in both and a few lines around every change.
 * Equal beginnings and ends are cut off first; what is left is compared line by line while that is cheap, and past the
 * bound is told as taken out and put in whole: still true, only less fine.
 *
 * spec: brief/client-app.md#подробности-шага
 * ref: references/hermes-agent/agent/display.py@e96221fa:L712-L745 (_diff_from_snapshot) — the state before and after a
 *      write, compared after it succeeded; here lines as data instead of the text of difflib, and a bound of the work
 *
 * @psalm-type DiffLine = array{k: string, t: string, o?: int, n?: int}
 */
final class LineDiff {
    /** cells of the table of common lines: the event loop waits while it is filled */
    private const WORK_MAX = 400_000;
    private const CONTEXT = 3;

    /**
     * @return array{lines: list<array{k: string, t: string, o?: int, n?: int}>, added: int, removed: int} k: add, remove,
     *         context, gap
     */
    public static function between(string $before, string $after): array {
        $old = self::lines($before);
        $new = self::lines($after);
        $head = 0;
        $shorter = min(count($old), count($new));
        while ($head < $shorter && $old[$head] === $new[$head]) {
            $head++;
        }
        $tail = 0;
        $oldEnd = array_reverse($old);
        $newEnd = array_reverse($new);
        while ($tail < $shorter - $head && $oldEnd[$tail] === $newEnd[$tail]) {
            $tail++;
        }
        $a = array_slice($old, $head, count($old) - $head - $tail);
        $b = array_slice($new, $head, count($new) - $head - $tail);
        /** @var list<array{k: string, t: string, o?: int, n?: int}> $all */
        $all = [];
        $o = $head + 1;
        $n = $head + 1;
        foreach (array_slice($old, max(0, $head - self::CONTEXT), min($head, self::CONTEXT)) as $i => $line) {
            $at = max(0, $head - self::CONTEXT) + $i + 1;
            $all[] = ['k' => 'context', 't' => $line, 'o' => $at, 'n' => $at];
        }
        $added = 0;
        $removed = 0;
        foreach (self::script($a, $b) as [$k, $line]) {
            if ($k === 'remove') {
                $all[] = ['k' => $k, 't' => $line, 'o' => $o++];
                $removed++;
            } elseif ($k === 'add') {
                $all[] = ['k' => $k, 't' => $line, 'n' => $n++];
                $added++;
            } else {
                $all[] = ['k' => $k, 't' => $line, 'o' => $o++, 'n' => $n++];
            }
        }
        foreach (array_slice($old, count($old) - $tail, self::CONTEXT) as $line) {
            $all[] = ['k' => 'context', 't' => $line, 'o' => $o++, 'n' => $n++];
        }
        return ['lines' => $added + $removed === 0 ? [] : self::pieces($all), 'added' => $added, 'removed' => $removed];
    }

    /** @return list<string> the lines without the break at the end of the last one */
    public static function lines(string $text): array {
        if ($text === '') {
            return [];
        }
        $lines = explode("\n", str_replace("\r\n", "\n", $text));
        if ($lines[count($lines) - 1] === '') {
            array_pop($lines);
        }
        return $lines;
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     * @return list<array{string, string}>
     */
    private static function script(array $a, array $b): array {
        $n = count($a);
        $m = count($b);
        $out = [];
        if ($n === 0 || $m === 0 || $n * $m > self::WORK_MAX) {
            foreach ($a as $line) {
                $out[] = ['remove', $line];
            }
            foreach ($b as $line) {
                $out[] = ['add', $line];
            }
            return $out;
        }
        // the longest common subsequence, counted from the end so the script is read forwards
        $table = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $table[$i][$j] = $a[$i] === $b[$j] ? $table[$i + 1][$j + 1] + 1 : max($table[$i + 1][$j], $table[$i][$j + 1]);
            }
        }
        $i = $j = 0;
        while ($i < $n && $j < $m) {
            if ($a[$i] === $b[$j]) {
                $out[] = ['context', $a[$i]];
                $i++;
                $j++;
            } elseif ($table[$i + 1][$j] >= $table[$i][$j + 1]) {
                $out[] = ['remove', $a[$i++]];
            } else {
                $out[] = ['add', $b[$j++]];
            }
        }
        for (; $i < $n; $i++) {
            $out[] = ['remove', $a[$i]];
        }
        for (; $j < $m; $j++) {
            $out[] = ['add', $b[$j]];
        }
        return $out;
    }

    /**
     * Keeps the lines near a change; what is left out between two pieces is a gap.
     *
     * @param list<array{k: string, t: string, o?: int, n?: int}> $all
     * @return list<array{k: string, t: string, o?: int, n?: int}>
     */
    private static function pieces(array $all): array {
        $near = [];
        foreach ($all as $i => $line) {
            if ($line['k'] !== 'context') {
                for ($j = max(0, $i - self::CONTEXT); $j <= $i + self::CONTEXT; $j++) {
                    $near[$j] = true;
                }
            }
        }
        $out = [];
        $last = -1;
        foreach ($all as $i => $line) {
            if (!isset($near[$i])) {
                continue;
            }
            if ($out !== [] && $last !== $i - 1) {
                $out[] = ['k' => 'gap', 't' => ''];
            }
            $out[] = $line;
            $last = $i;
        }
        return $out;
    }
}
