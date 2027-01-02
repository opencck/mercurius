<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Tool;

use OpenCCK\App\Agent\Tool\ResultFiles;
use PHPUnit\Framework\TestCase;

/** spec: brief/agent-loop.md#запуск-начатый-внешними-данными */
final class ResultFilesTest extends TestCase {
    /** @dataProvider paths */
    public function testAPathIntoTheResultsIsSeen(string $path, bool $covers): void {
        self::assertSame($covers, ResultFiles::covers($path));
    }

    /** @return list<array{string, bool}> */
    public static function paths(): array {
        return [
            [ResultFiles::path(hash('sha256', 'x')), true],
            ['.mercurius/results', true],
            ['./.mercurius//results/7/c1.txt', true],
            ['src/../.mercurius/./results/7', true],
            ['/workspace/projects/3/.mercurius/results/7/c1.txt', true],
            ['.mercurius', false],
            ['.mercurius/results/../notes.txt', false],
            ['results/7.txt', false],
            ['.mercurius/results-old/7.txt', false],
            ['.', false],
        ];
    }

    public function testOnlyTheExactPathOfAKeptResultGoesToTheFolderOfTheMember(): void {
        $path = ResultFiles::path(hash('sha256', 'x'));
        self::assertTrue(ResultFiles::isKept($path));
        self::assertTrue(ResultFiles::isKept('./' . $path));
        foreach (['/' . $path, 'projects/3/' . $path, '.mercurius/results/../' . $path, '.mercurius/results/7/c1.txt', $path . "\n", $path . '/../../x', strtoupper($path), '.mercurius/results'] as $other) {
            self::assertFalse(ResultFiles::isKept($other), $other);
        }
    }

    /** @dataProvider commands */
    public function testACommandThatNamesTheResultsIsSeen(string $command, bool $mentioned): void {
        self::assertSame($mentioned, ResultFiles::mentionedIn($command));
    }

    /** @return list<array{string, bool}> */
    public static function commands(): array {
        return [
            ['cat .mercurius/results/7/c1.txt', true],
            ['head -5 "$HOME/.mercurius/results/7/c1.txt"', true],
            ["grep x '.mercurius'/results/*/*.txt", true],
            ['cat .mercurius/re*/7/c1.txt', true],
            ['cd .mercurius/$DIR && cat *', true],
            ['cd .mercurius/./results', true],
            ['ls results', false],
            ['cat .mercurius/notes.txt; echo $HOME', false],
            ['composer test', false],
        ];
    }

    public function testAFolderEnteredFirstIsNamedToo(): void {
        self::assertTrue(ResultFiles::mentionedIn('cd .mercurius && cat results/7/c.txt'));
        self::assertFalse(ResultFiles::mentionedIn('cat .mercurius/settings.json'));
        self::assertFalse(ResultFiles::mentionedIn('cat results.txt'));
    }
}
