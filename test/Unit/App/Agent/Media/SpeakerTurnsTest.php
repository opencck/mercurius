<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Media;

use OpenCCK\App\Agent\Media\SpeakerTurns;
use PHPUnit\Framework\TestCase;

final class SpeakerTurnsTest extends TestCase {
    /** @return array{word: string, start: float, end: float} */
    private static function w(string $word, float $start, float $end): array {
        return ['word' => $word, 'start' => $start, 'end' => $end];
    }

    public function testStretchesOfOneVoiceMergeAcrossShortPausesOnly(): void {
        $timeline = SpeakerTurns::timeline([
            ['start' => 0.0, 'end' => 1.0, 'speaker' => 0],
            ['start' => 1.4, 'end' => 2.0, 'speaker' => 0, 'id' => 'anna'],
            ['start' => 3.0, 'end' => 4.0, 'speaker' => 0],
            ['start' => 2.0, 'end' => 3.0, 'speaker' => 1],
        ]);
        self::assertSame([
            ['start' => 0.0, 'end' => 2.0, 'speaker' => 0, 'id' => 'anna'],
            ['start' => 2.0, 'end' => 3.0, 'speaker' => 1, 'id' => null],
            ['start' => 3.0, 'end' => 4.0, 'speaker' => 0, 'id' => null],
        ], $timeline);
    }

    public function testWordsGoToTheMostOverlappingVoiceAndUnknownWithoutOverlap(): void {
        $timeline = SpeakerTurns::timeline([
            ['start' => 0.0, 'end' => 1.0, 'speaker' => 0],
            ['start' => 0.8, 'end' => 2.0, 'speaker' => 1],
        ]);
        self::assertSame([0, false], SpeakerTurns::voiceOf(0.1, 0.5, $timeline));
        self::assertSame([1, true], SpeakerTurns::voiceOf(0.7, 1.5, $timeline));
        self::assertSame([null, false], SpeakerTurns::voiceOf(5.0, 5.5, $timeline));
        self::assertSame([null, false], SpeakerTurns::voiceOf(0.0, 1.0, []));
    }

    public function testTurnsAndTheirText(): void {
        $turns = SpeakerTurns::turns(
            [self::w('привет', 0.1, 0.5), self::w('всем', 0.6, 0.9), self::w('здравствуй', 1.2, 1.8), self::w('эхо', 9.0, 9.5)],
            [['start' => 0.0, 'end' => 1.0, 'speaker' => 0, 'id' => 'member:7'], ['start' => 1.1, 'end' => 2.0, 'speaker' => 1]],
        );
        self::assertCount(3, $turns);
        self::assertSame(['speaker' => 0, 'id' => 'member:7', 'start' => 0.1, 'end' => 0.9, 'text' => 'привет всем', 'overlap' => false], $turns[0]);
        self::assertSame(1, $turns[1]['speaker']);
        self::assertNull($turns[2]['speaker']);
        $text = SpeakerTurns::render(array_values($turns), static fn(?int $voice, ?string $id): string => $id ?? ($voice === null ? '?' : 'Голос ' . ($voice + 1)));
        self::assertSame("[00:00] member:7: привет всем\n[00:01] Голос 2: здравствуй\n[00:09] ?: эхо", $text);
    }
}
