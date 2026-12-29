<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use OpenCCK\App\Api\AppPanes;
use PHPUnit\Framework\TestCase;

/** spec: brief/client-app.md#вкладка-файла-и-редактор */
final class AppPanesTest extends TestCase {
    /** @dataProvider panes */
    public function testTheContextOfAPane(string $pane, ?string $context): void {
        self::assertSame($context, AppPanes::contextOf($pane));
    }

    /** @return array<string, array{string, ?string}> */
    public static function panes(): array {
        return [
            'a panel' => ['files:project:3', 'project:3'],
            'the common one' => ['jobs:global', 'global'],
            'a file' => ['file:text:sandbox:member:5:/src/My File: v2.php', 'member:5'],
            'another view of it' => ['file:diff.head:sandbox:global:/a', 'global'],
            'a chat' => ['ws:c1', null],
            'a file of a machine' => ['file:text:machine:12:project:5:/a', 'project:5'],
            'a machine without a number' => ['file:text:machine::project:5:/a', null],
            'out of the folder' => ['file:text:sandbox:member:5:/../x', null],
            'not the shortest writing' => ['file:text:sandbox:member:5:/a//b', null],
            'the commits' => ['commits:project:3', 'project:3'],
            'the commits of a file' => ['file:history:sandbox:member:5:/a', 'member:5'],
            'a commit of the root' => ['file:commit.' . str_repeat('a', 64) . ':sandbox:member:5:/', 'member:5'],
            'a comparison' => ['file:compare.' . str_repeat('a', 64) . '.' . str_repeat('b', 64) . ':sandbox:member:5:/', 'member:5'],
            'a commit and a file of it' => ['file:commit.' . str_repeat('a', 40) . ':sandbox:member:5:/web/a', 'member:5'],
            'the commits of no file' => ['file:history:sandbox:member:5:/', null],
            'no path' => ['file:text:sandbox:member:5:/', null],
            'a control character' => ["file:text:sandbox:member:5:/a\nb", null],
            'another source' => ['file:text:elsewhere:member:5:/a', null],
            'too long' => ['file:text:sandbox:member:5:/' . str_repeat('a', AppPanes::FILE_MAX), null],
        ];
    }

    public function testOnlyAFileMayBeLong(): void {
        self::assertSame(80, AppPanes::bound('ws:c1', 80));
        self::assertSame(AppPanes::FILE_MAX, AppPanes::bound('file:text:sandbox:global:/a', 80));
    }
}
