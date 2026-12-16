<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Step;

use OpenCCK\App\Agent\Step\FileChange;
use OpenCCK\App\Agent\Step\LineDiff;
use OpenCCK\App\Agent\Step\StepDetail;
use PHPUnit\Framework\TestCase;

/**
 * spec: brief/client-app.md#подробности-шага
 */
final class LineDiffTest extends TestCase {
    /** @return list<string> each line as `sign old:new text` */
    private static function drawn(string $before, string $after): array {
        $signs = ['add' => '+', 'remove' => '-', 'context' => ' ', 'gap' => '~'];
        return array_map(static fn(array $l): string => rtrim(sprintf('%s%s:%s %s', $signs[$l['k']] ?? '?', $l['o'] ?? '', $l['n'] ?? '', $l['t'])), LineDiff::between($before, $after)['lines']);
    }

    public function testALineChangedStandsAmongTheLinesAroundItWithBothNumbers(): void {
        $before = implode("\n", range(1, 9));
        self::assertSame([' 2:2 2', ' 3:3 3', ' 4:4 4', '-5: 5', '+:5 five', '+:6 5.5', ' 6:7 6', ' 7:8 7', ' 8:9 8'], self::drawn($before, str_replace('5', "five\n5.5", $before)));
    }

    public function testFarChangesAreTwoPiecesWithAGap(): void {
        $lines = array_map(strval(...), range(1, 20));
        $after = $lines;
        $after[1] = 'two';
        $after[17] = 'eighteen';
        $drawn = self::drawn(implode("\n", $lines), implode("\n", $after));
        self::assertSame(
            [' 1:1 1', '-2: 2', '+:2 two', ' 3:3 3', ' 4:4 4', ' 5:5 5', '~:', ' 15:15 15', ' 16:16 16', ' 17:17 17', '-18: 18', '+:18 eighteen', ' 19:19 19', ' 20:20 20'],
            $drawn,
        );
    }

    public function testANewFileAnEmptyOneAndTheSameText(): void {
        self::assertSame(['+:1 a', '+:2 b'], self::drawn('', "a\nb\n"));
        self::assertSame(['-1: a'], self::drawn("a\n", ''));
        self::assertSame(['lines' => [], 'added' => 0, 'removed' => 0], LineDiff::between("a\r\nb", "a\nb\n"), 'the breaks of lines are no change');
    }

    public function testALargeDifferenceIsStillTrue(): void {
        $text = static fn(string $word): string => implode("\n", array_map(static fn(int $i): string => $word . $i, range(1, 900)));
        $diff = LineDiff::between($text('old '), $text('new '));
        self::assertSame([900, 900], [$diff['added'], $diff['removed']]);
    }

    public function testAChangeMasksSecretsHidesTheirPlacesAndIsBounded(): void {
        $key = 'sk-or-v1-0123456789abcdef0123456789abcdef';
        $change = FileChange::of("src/\u{202E}a.php", null, "a\nkey: $key\n");
        self::assertSame('src/a.php', $change->path, 'a sign that turns the text is dropped');
        self::assertTrue($change->new);
        self::assertStringNotContainsString($key, (string) json_encode($change->toArray()));

        $secret = FileChange::of('app/.env', "A=1\n", "A=2\n");
        self::assertSame([[], 1, 1], [$secret->lines, $secret->added, $secret->removed]);
        $binary = FileChange::of('a.png', "x\0", "y\0");
        self::assertSame([[], null], [$binary->lines, $binary->added]);
        $unknown = FileChange::of('a.txt', null, 'x', false);
        self::assertSame([false, [], null], [$unknown->new, $unknown->lines, $unknown->added]);
        $long = FileChange::of('a.txt', null, str_repeat("line\n", 1000));
        self::assertSame([400, 600, 1000], [count($long->lines), $long->more, $long->added]);
    }

    public function testACommandKeepsTheBeginningOfItsOutput(): void {
        $detail = StepDetail::command('member:1', 'make', 2, implode("\n", range(1, 40)));
        self::assertSame([10, 40, 'exit 2'], [count($detail->output), $detail->total, $detail->note()]);
        self::assertSame('×2 +1 −1', StepDetail::files('member:1', FileChange::of('a', 'x', 'y'), FileChange::of('b', null, '', false))->note());
    }
}
