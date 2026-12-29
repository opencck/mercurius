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
            'out of the folder' => ['file:text:sandbox:member:5:/../x', null],
            'not the shortest writing' => ['file:text:sandbox:member:5:/a//b', null],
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
