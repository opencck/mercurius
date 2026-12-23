<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Step;

use Mercurius\Messenger\StepInfo;
use OpenCCK\App\Agent\Step\FileChange;
use OpenCCK\App\Agent\Step\RunDigest;
use OpenCCK\App\Agent\Step\StepDetail;
use PHPUnit\Framework\TestCase;

/**
 * spec: brief/channels.md#сводка-хода
 */
final class RunDigestTest extends TestCase {
    protected function setUp(): void {
        \Mercurius\I18n\Lang::use(new \Mercurius\I18n\CatalogTranslator('en', \Mercurius\I18n\Catalogs::bundled()));
    }

    protected function tearDown(): void {
        \Mercurius\I18n\Lang::reset();
    }

    private static function read(RunDigest $d, int $times = 1): void {
        for ($i = 0; $i < $times; $i++) {
            $d->add(false, new StepInfo('read_file', 'read', 'a.md', group: 'read', fold: true), null, null);
        }
    }

    private static function edit(RunDigest $d, string $path, string $before, string $after, ?int $number = null): void {
        $d->add(false, new StepInfo('write_file', 'edit', $path, group: 'tool:write_file'), StepDetail::files('member:1', FileChange::of($path, $before, $after)), $number);
    }

    private static function worked(): RunDigest {
        $d = new RunDigest();
        self::read($d, 3);
        $d->add(false, new StepInfo('search', 'search', 'q', group: 'search', fold: true), null, null);
        self::edit($d, 'src/app/a.ts', "1\n2\n3", "1\ntwo\n3\n4", 5);
        self::edit($d, 'C:\\work\\b.vue', '', "x\ny", 6);
        return $d;
    }

    public function testThePrivateLineNamesTheFilesAndTheSharedOneDoesNot(): void {
        $d = self::worked();
        self::assertSame('6 steps · 2 files changed: `a.ts` +2 −1, `b.vue` +2 −0', $d->line(false, null));
        self::assertSame('6 steps · 2 files changed', $d->line(true, null));
        self::assertSame(['steps' => 6, 'failed' => 0, 'changed' => 2], $d->counts());
        self::assertSame('step 6 · 2 files changed', $d->progress());
        self::assertSame('[step 7](https://a.example/?run=7) · 2 files changed', $d->progress(1, 'https://a.example/?run=7'));
    }

    public function testLinksLeadToTheRunAndToTheStepOfAFile(): void {
        $link = static fn(?int $step): string => 'https://a.example/?run=7' . ($step === null ? '' : '&step=' . $step);
        self::assertSame('[6 steps](https://a.example/?run=7) · 2 files changed: [a.ts](https://a.example/?run=7&step=5) +2 −1, [b.vue](https://a.example/?run=7&step=6) +2 −0', self::worked()->line(false, $link));
        self::assertSame('6 steps · 2 files changed · [details](https://a.example/?run=7)', self::worked()->line(true, $link));
    }

    public function testAFileChangedTwiceIsOneAndTheFourthIsCounted(): void {
        $d = new RunDigest();
        foreach (['a', 'b', 'c', 'd', 'e'] as $name) {
            self::edit($d, $name . '.txt', 'x', 'y');
        }
        self::edit($d, 'a.txt', 'y', "y\nz");
        self::assertSame('6 steps · 5 files changed: `a.txt` +2 −1, `b.txt` +1 −1, `c.txt` +1 −1, 2 more', $d->line(false, null));
    }

    public function testAFailureIsTold(): void {
        $d = new RunDigest();
        $d->add(true, new StepInfo('run_command', 'command', 'make', 'exit 2', 'No rule', 'command'), null, null);
        self::assertSame('1 step · failed: 1', $d->line(false, null));
        self::assertTrue($d->worthTelling('auto'));
    }

    public function testItSpeaksOnlyWhenThereIsSomethingToTell(): void {
        $quiet = new RunDigest();
        self::read($quiet, 2);
        self::assertFalse($quiet->worthTelling('auto'));
        self::assertTrue($quiet->worthTelling('always'));
        self::read($quiet, 3);
        self::assertTrue($quiet->worthTelling('auto'), 'five steps');
        self::assertFalse(self::worked()->worthTelling('off'));
        self::assertTrue(self::worked()->worthTelling('auto'));
        self::assertFalse((new RunDigest())->worthTelling('always'), 'nothing was done');
        self::assertTrue(self::worked()->worthTelling('nonsense'), 'an unknown word is auto');
    }

    public function testANameOfAFileIsNeitherMarkupNorASecret(): void {
        $d = new RunDigest();
        self::edit($d, "dir/a`*_[x](http://e.example)\n<b>.ts", 'x', 'y');
        self::edit($d, 'keys/sk-proj-abcdefghijklmnopqrstuvwxyz0123456789.txt', 'x', 'y');
        self::edit($d, str_repeat('n', 200) . '.md', 'x', 'y');
        $line = $d->line(false, static fn(?int $step): string => 'https://a.example/');
        self::assertStringContainsString('`e.exampleb.ts`', $line, 'only the name, without its folders and marks');
        self::assertSame(0, preg_match('/[*_<>\n]|\]\(http:|``/', $line));
        self::assertStringNotContainsString('abcdefghijklmnopqrstuvwxyz0123456789', $line);
        self::assertLessThan(400, mb_strlen($line));
    }

    /** The digest of a run that goes on: commands before the change do not push it out. */
    public function testARecalledDigestFindsTheChangesAmongManyCommands(): void {
        $kept = new \OpenCCK\Test\Support\InMemoryRunStepRepository();
        $command = \OpenCCK\App\Agent\Step\StepDetail::command('member:1', 'make', 0, 'ok');
        for ($i = 0; $i < 60; $i++) {
            $kept->add(7, 'c' . $i, 'telegram:42', '', false, ['tool' => 'run_command'], $command->scope, $command->toArray());
        }
        $edit = \OpenCCK\App\Agent\Step\StepDetail::files('member:1', \OpenCCK\App\Agent\Step\FileChange::of('a.ts', 'x', 'y'));
        $kept->add(7, 'e', 'telegram:42', '', false, ['tool' => 'write_file'], $edit->scope, $edit->toArray());
        self::assertSame(['steps' => 61, 'failed' => 0, 'changed' => 1], RunDigest::recalled($kept, 7)->counts());
    }

    public function testTheWordsFollowTheNumberInRussian(): void {
        \Mercurius\I18n\Lang::use(new \Mercurius\I18n\CatalogTranslator('ru', \Mercurius\I18n\Catalogs::bundled()));
        $d = self::worked();
        self::assertSame('6 действий · изменено 2 файла: `a.ts` +2 −1, `b.vue` +2 −0', $d->line(false, null));
        $one = new RunDigest();
        self::edit($one, 'a.ts', 'x', 'y');
        self::assertSame('1 действие · изменён 1 файл: `a.ts` +1 −1', $one->line(false, null));
    }
}
