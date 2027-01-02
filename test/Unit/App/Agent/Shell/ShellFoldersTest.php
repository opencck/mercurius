<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Shell;

use OpenCCK\App\Agent\Shell\ShellFolders;
use OpenCCK\Domain\Agent\ShellKey;
use OpenCCK\Test\Support\InMemoryShellFolderRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

use function Mercurius\I18n\t;

/** spec: brief/connections.md#текущий-каталог-оболочки */
final class ShellFoldersTest extends TestCase {
    private InMemoryShellFolderRepository $rows;
    private ShellFolders $folders;
    private ShellKey $key;

    protected function setUp(): void {
        $this->rows = new InMemoryShellFolderRepository();
        $this->folders = new ShellFolders($this->rows, new NullLogger());
        $this->key = new ShellKey(1, 7, ShellKey::SANDBOX, 7, 'bash');
    }

    public function testACommandStartsWhereTheLastOneEnded(): void {
        self::assertNull($this->folders->start($this->key, '.'));
        self::assertSame(sprintf(t('shell.folder.now'), 'app'), $this->folders->ended($this->key, '.', '.', 'app', false));
        self::assertSame('app', $this->folders->start($this->key, '.'));
        self::assertSame(sprintf(t('shell.folder.kept'), 'app'), $this->folders->ended($this->key, '.', 'app', 'app', false));
        self::assertSame(sprintf(t('shell.folder.now'), '.'), $this->folders->ended($this->key, '.', 'app', '.', false));
        self::assertSame([], $this->rows->rows, 'the default folder is not kept');
        self::assertSame('', $this->folders->ended($this->key, '.', '.', '.', false));
    }

    public function testNobodyElseStartsThere(): void {
        $this->folders->ended($this->key, '.', '.', 'app', false);
        foreach ([new ShellKey(2, 7, 'sandbox', 7, 'bash'), new ShellKey(1, 8, 'sandbox', 7, 'bash'), new ShellKey(1, 7, 'sandbox', 0, 'bash'), ShellKey::machine(1, 7, 3, 7, 'bash'), new ShellKey(1, 7, 'sandbox', 7, 'powershell')] as $other) {
            self::assertNull($this->folders->start($other, '.'));
        }
    }

    public function testNoReportLeavesTheFolderAsItWas(): void {
        $this->folders->ended($this->key, '.', '.', 'app', false);
        self::assertSame(sprintf(t('shell.folder.kept'), 'app'), $this->folders->ended($this->key, '.', 'app', null, false));
        self::assertSame(sprintf(t('shell.folder.outside'), 'app'), $this->folders->ended($this->key, '.', 'app', null, true));
        self::assertSame('app', $this->folders->start($this->key, '.'));
    }

    public function testAnotherDefaultFolderResetsTheKeptOne(): void {
        $key = ShellKey::machine(1, 7, 3, 7, 'bash');
        $this->folders->ended($key, '/w/game', '/w/game', '/w/game/src', false);
        self::assertNull($this->folders->start($key, '/w/other'));
        self::assertNull($this->folders->start($key, '/w/game'), 'it is gone');
    }

    public function testALostFolderIsReset(): void {
        $this->folders->ended($this->key, '.', '.', 'app', false);
        self::assertSame(sprintf(t('shell.folder.gone'), 'app'), $this->folders->lost($this->key, 'app'));
        self::assertNull($this->folders->start($this->key, '.'));
    }

    public function testWhereNoCommandStartsWithoutAWord(): void {
        foreach (['.ssh', 'app/.aws', '/home/u/.ssh', 'C:\\Users\\u\\.ssh', '/w/.git/hooks', '/w/.mercurius/skills/x', '/w/.claude', '/etc', '//host/share', '\\\\host\\share', "a\nb", str_repeat('a', 1025), "\xff", ''] as $folder) {
            self::assertFalse(ShellFolders::storable($folder), $folder);
            if ($folder !== '') {
                self::assertSame(sprintf(t('shell.folder.outside'), '.'), $this->folders->ended($this->key, '.', '.', $folder, false));
            }
        }
        foreach (['app', 'lib/etc', 'usr', 'проект/часть 2', '/home/u/app', 'C:\\w\\game', 'D:/w'] as $folder) {
            self::assertTrue(ShellFolders::storable($folder), $folder);
        }
    }
}
