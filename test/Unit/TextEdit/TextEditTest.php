<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\TextEdit;

use OpenCCK\TextEdit\Edit;
use OpenCCK\TextEdit\EditFailure;
use OpenCCK\TextEdit\EditWords;
use OpenCCK\TextEdit\Miss;
use OpenCCK\TextEdit\TextEdit;
use PHPUnit\Framework\TestCase;

/** spec: brief/connections.md#запись-содержимого-и-точечная-правка */
final class TextEditTest extends TestCase {
    private const CODE = "<?php\n\nfunction a() {\n    if (\$x) {\n        return 'раз';\n    }\n}\n\nfunction b() {\n    return 2;\n}\n";

    private static function failure(string $content, Edit ...$edits): EditFailure {
        try {
            TextEdit::apply($content, array_values($edits));
        } catch (EditFailure $e) {
            return $e;
        }
        self::fail('the edit was made');
    }

    public function testAnExactMatchIsReplacedOnce(): void {
        $done = TextEdit::apply(self::CODE, [new Edit('return 2', 'return 3')]);

        self::assertSame(str_replace('return 2', 'return 3', self::CODE), $done->text);
        self::assertSame([['line' => 10, 'count' => 1, 'how' => 'exact']], $done->spots);
        self::assertTrue($done->changed);
    }

    /** @return array<string, array{string, string, string, string, string}> content, old, new, result, way */
    public static function loose(): array {
        return [
            'another indentation, kept as in the file' => [self::CODE, "if (\$x) {\n    return 'раз';\n}", "if (\$y) {\n    return 'два';\n}", str_replace(['$x', 'раз'], ['$y', 'два'], self::CODE), 'trimmed'],
            'spaces at the ends of the lines' => ["a = 1  \nb = 2\n", "a = 1\nb = 2", "a = 3\nb = 4", "a = 3\nb = 4\n", 'trimmed'],
            'a piece with its line break' => ["  one\n  two\nthree\n", "one\ntwo\n", "1\n", "  1\nthree\n", 'trimmed'],
            'tabs for spaces' => ["key\t=\tvalue\nx\n", 'key = value', 'key = other', "key = other\nx\n", 'spaces'],
            'typographic signs' => ["он сказал «да» — и ушёл\n", 'он сказал "да" - и ушёл', 'он молчал', "он молчал\n", 'typography'],
        ];
    }

    /** @dataProvider loose */
    public function testEachLooserWayFindsWhatTheExactOneMissed(string $content, string $old, string $new, string $result, string $how): void {
        $done = TextEdit::apply($content, [new Edit($old, $new)]);

        self::assertSame($result, $done->text);
        self::assertSame($how, $done->spots[0]['how']);
    }

    public function testSeveralMatchesAreRefusedWithTheirLines(): void {
        $failure = self::failure("x = 1\ny\n  x = 1\nx = 1\n", new Edit('x = 1', 'x = 2'));

        self::assertSame([1, Miss::Several, 3, "1| x = 1\n3| x = 1\n4| x = 1"], [$failure->index, $failure->why, $failure->count, $failure->around]);
    }

    public function testAllReplacesEveryMatch(): void {
        $done = TextEdit::apply("aaa a\n", [new Edit('a', 'aa', true)]);

        self::assertSame("aaaaaa aa\n", $done->text);
        self::assertSame(4, $done->spots[0]['count']);
    }

    public function testAMissNamesTheClosestLines(): void {
        $failure = self::failure(self::CODE, new Edit("if (\$x1) {\n  die();", 'z'));
        self::assertSame(Miss::None, $failure->why);
        self::assertStringContainsString("4|     if (\$x) {", $failure->around);

        $long = self::failure(str_repeat('if ($x) {' . str_repeat('я', 900) . "\n", 50), new Edit('if ($x1) {' . str_repeat('я', 900), 'z'));
        self::assertNotSame('', $long->around);
        self::assertLessThanOrEqual(2000, mb_strlen($long->around));
        self::assertSame('', self::failure(str_repeat("line of a file\n", 30_000), new Edit('line of no file', 'z'))->around, 'a big file is not searched');
    }

    public function testAnEditAlreadyAppliedChangesNothing(): void {
        $done = TextEdit::apply("total = 42\n", [new Edit('total = 41', 'total = 42')]);

        self::assertSame([false, 'applied', 0], [$done->changed, $done->spots[0]['how'], $done->spots[0]['count']]);
        self::assertSame(Miss::None, self::failure("t = 42\n", new Edit('t = 41', 't = 42'))->why, 'a short piece proves nothing');
    }

    public function testEditsAreAppliedInOrderOrNotAtAll(): void {
        self::assertSame("three\n", TextEdit::apply("one\n", [new Edit('one', 'two'), new Edit('two', 'three')])->text);
        self::assertSame(3, self::failure("one\n", new Edit('one', 'two'), new Edit('two', 'three'), new Edit('one', 'x'))->index);
    }

    public function testLineBreaksAndTheMarkOfTheEncodingSurvive(): void {
        $done = TextEdit::apply("\u{FEFF}one\r\ntwo\r\nthree\r\n", [new Edit("one\ntwo", "1\n2\n2a")]);
        self::assertSame("\u{FEFF}1\r\n2\r\n2a\r\nthree\r\n", $done->text);
        self::assertSame("one\r\nTWO\nthree\r\n", TextEdit::apply("one\r\ntwo\nthree\r\n", [new Edit('two', 'TWO')])->text, 'a mixed file keeps its breaks');
    }

    public function testNoUsefulPieceAndNoTextAreRefused(): void {
        self::assertSame(Miss::Empty, self::failure('a', new Edit('', 'b'))->why);
        self::assertSame(Miss::Blank, self::failure("a \n", new Edit(" \n", 'b'))->why);
        self::assertSame(Miss::Same, self::failure('a', new Edit('a', 'a'))->why);
        self::assertSame(Miss::NotText, self::failure("a\0b", new Edit('a', 'b'))->why);
        self::assertSame(Miss::NotText, self::failure("\xff\xfe", new Edit('a', 'b'))->why);
    }

    /** a place that only looks like the piece is not taken: hermes would take it by the first and the last line */
    public function testNoMatchByResemblance(): void {
        $content = "begin\n  one = 1\n  two = 2\nend\n";

        self::assertSame(Miss::None, self::failure($content, new Edit("begin\n  one = 7\n  two = 2\nend", 'x'))->why);
    }

    public function testTheListOfACallIsChecked(): void {
        $one = ['old' => 'a', 'new' => 'b'];
        self::assertEquals([new Edit('a', 'b'), new Edit('a', 'b', true)], Edit::listFrom([$one, ['all' => true] + $one]));
        foreach ([null, 'x', [], ['old' => 'a', 'new' => 'b'], [['old' => 1, 'new' => 'b']], [['old' => 'a']], [['all' => 'yes'] + $one]] as $bad) {
            self::assertSame('edit.bad_list', Edit::listFrom($bad));
        }
        self::assertSame('edit.too_many', Edit::listFrom(array_fill(0, 21, $one)));
        self::assertSame('edit.too_big', Edit::listFrom([['old' => 'a', 'new' => str_repeat('b', Edit::BYTES_MAX)]]));
    }

    public function testTheWordsHideTheTextWhereItIsNotToBeSeen(): void {
        $failure = self::failure("TOKEN=abcdef\n", new Edit('TOKEN=abcdeg', 'x'));

        self::assertStringContainsString('TOKEN=abcdef', EditWords::failure($failure, '.env'));
        self::assertStringNotContainsString('abcdef', EditWords::failure($failure, '.env', false));
    }
}
