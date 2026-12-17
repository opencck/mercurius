<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Media;

/**
 * Text and voices glued into turns: the speech model gives words with their time, the voiceprint service gives
 * stretches of voices; each word goes to the voice it overlaps most, words of one voice in a row make a turn.
 *
 * spec: brief/internet.md#сервис-voiceprint-без-настройки — the rules of gluing
 * ref: services/voiceprint/references/coro/coro/core/speakers.py@fe36462:L54-L92 (merge_speaker_timeline) — stretches
 *      of one voice merge across a pause of at most 0.5 s; L95-L131 (attribute_span) — a word without any overlap is
 *      of an unknown voice, not of the first one at hand; L134 — two voices at once mark the word; realignment of short
 *      islands (realignment.py) is left out, as coro leaves it off by default
 */
final class SpeakerTurns {
    /** The longest pause inside the speech of one voice, seconds. */
    public const MERGE_GAP = 0.5;

    /**
     * Stretches of one voice in time order, merged across short pauses.
     *
     * @param list<array{start: float, end: float, speaker: int, id?: ?string}> $segments
     * @return list<array{start: float, end: float, speaker: int, id: ?string}>
     */
    public static function timeline(array $segments): array {
        usort($segments, static fn(array $a, array $b): int => [$a['speaker'], $a['start']] <=> [$b['speaker'], $b['start']]);
        $merged = [];
        $current = null;
        foreach ($segments as $s) {
            if ($current !== null && $current['speaker'] === $s['speaker'] && $s['start'] - $current['end'] <= self::MERGE_GAP) {
                $current = ['start' => $current['start'], 'end' => max($current['end'], $s['end']), 'speaker' => $current['speaker'], 'id' => $current['id'] ?? $s['id'] ?? null];
                continue;
            }
            if ($current !== null) {
                $merged[] = $current;
            }
            $current = ['start' => $s['start'], 'end' => $s['end'], 'speaker' => $s['speaker'], 'id' => $s['id'] ?? null];
        }
        if ($current !== null) {
            $merged[] = $current;
        }
        usort($merged, static fn(array $a, array $b): int => $a['start'] <=> $b['start']);
        return $merged;
    }

    /**
     * The voice of a span: the most overlapping one (the lowest number on a tie), null when none overlaps; and whether
     * two voices speak at once inside it.
     *
     * @param list<array{start: float, end: float, speaker: int, id: ?string}> $timeline
     * @return array{?int, bool}
     */
    public static function voiceOf(float $start, float $end, array $timeline): array {
        $totals = [];
        $hits = [];
        foreach ($timeline as $t) {
            $overlap = min($end, $t['end']) - max($start, $t['start']);
            if ($overlap > 0.0) {
                $totals[$t['speaker']] = ($totals[$t['speaker']] ?? 0.0) + $overlap;
                $hits[] = $t;
            }
        }
        if ($totals === []) {
            return [null, false];
        }
        ksort($totals);
        $best = array_keys($totals, max($totals), true)[0];
        $together = false;
        foreach ($hits as $i => $a) {
            foreach (array_slice($hits, $i + 1) as $b) {
                if ($a['speaker'] !== $b['speaker'] && min($a['end'], $b['end']) > max($a['start'], $b['start'])) {
                    $together = true;
                }
            }
        }
        return [$best, $together];
    }

    /**
     * Turns: words of one voice in a row, with the voice's number, its known name if any, time and whether voices
     * overlapped in it.
     *
     * @param list<array{word: string, start: float, end: float}> $words
     * @param list<array{start: float, end: float, speaker: int, id?: ?string}> $segments
     * @return list<array{speaker: ?int, id: ?string, start: float, end: float, text: string, overlap: bool}>
     */
    public static function turns(array $words, array $segments): array {
        $timeline = self::timeline($segments);
        $names = [];
        foreach ($timeline as $t) {
            if ($t['id'] !== null) {
                $names[$t['speaker']] ??= $t['id'];
            }
        }
        $turns = [];
        $current = null;
        foreach ($words as $w) {
            [$voice, $together] = self::voiceOf($w['start'], $w['end'], $timeline);
            if ($current !== null && $current['speaker'] === $voice) {
                $current = ['speaker' => $voice, 'id' => $current['id'], 'start' => $current['start'], 'end' => $w['end'], 'text' => $current['text'] . ' ' . $w['word'], 'overlap' => $current['overlap'] || $together];
                continue;
            }
            if ($current !== null) {
                $turns[] = $current;
            }
            $current = ['speaker' => $voice, 'id' => $voice === null ? null : ($names[$voice] ?? null), 'start' => $w['start'], 'end' => $w['end'], 'text' => $w['word'], 'overlap' => $together];
        }
        if ($current !== null) {
            $turns[] = $current;
        }
        return $turns;
    }

    /**
     * Turns as text, one per line: `[00:12] Voice 1: text`; a known voice by its name, an unknown one by its label.
     *
     * @param list<array{speaker: ?int, id: ?string, start: float, end: float, text: string, overlap: bool}> $turns
     * @param \Closure(?int, ?string): string $label the name of a voice: by its number and its known id
     */
    public static function render(array $turns, \Closure $label): string {
        $lines = [];
        foreach ($turns as $t) {
            $seconds = (int) floor($t['start']);
            $lines[] = sprintf('[%02d:%02d] %s%s: %s', intdiv($seconds, 60), $seconds % 60, $label($t['speaker'], $t['id']), $t['overlap'] ? ' (+)' : '', $t['text']);
        }
        return implode("\n", $lines);
    }
}
