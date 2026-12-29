<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use OpenCCK\App\Api\EditShell;
use PHPUnit\Framework\TestCase;

/**
 * The commands of a person who edits files, run by a real shell.
 *
 * spec: brief/client-app.md#правка-файлов
 */
final class EditShellTest extends TestCase {
    private string $dir = '';

    protected function setUp(): void {
        $this->dir = str_replace('\\', '/', sys_get_temp_dir()) . '/edit-shell-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/work/src', 0700, true);
        mkdir($this->dir . '/out', 0700, true);
        file_put_contents($this->dir . '/work/a.txt', "one\n");
        file_put_contents($this->dir . '/work/src/b.txt', "b\n");
    }

    protected function tearDown(): void {
        $this->sh('cd / && rm -rf -- ' . escapeshellarg($this->dir));
    }

    private function sh(string $command): int {
        $command = str_replace('PATH=/usr/local/bin:/usr/bin:/bin', 'PATH="$PATH"', $command);
        if (PHP_OS_FAMILY === 'Windows') {
            // links are links, and folders are named as git of Windows names them
            $command = "export MSYS=winsymlinks:nativestrict; pwd() { builtin pwd -W; }\n" . $command;
        }
        $process = proc_open(['sh', '-c', 'exec bash -c "$0" 2>&1', $command], [1 => ['pipe', 'w']], $pipes, $this->dir . '/work');
        self::assertIsResource($process);
        stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        return proc_close($process);
    }

    private function write(string $path, string $text, string $sum): string {
        @mkdir($this->dir . '/work/.cache');
        file_put_contents($this->dir . '/work/.cache/t1', $text);
        $state = EditShell::state($this->sh(EditShell::write($path, '.cache/t1', $sum)));
        clearstatcache();
        self::assertFileDoesNotExist($this->dir . '/work/.cache');
        return $state;
    }

    private function text(string $path): ?string {
        clearstatcache();
        return is_file($this->dir . '/work/' . $path) ? (string) file_get_contents($this->dir . '/work/' . $path) : null;
    }

    /** False where the system lets an ordinary user make no links. */
    private function link(string $to, string $path): bool {
        return $this->sh('ln -s -- ' . escapeshellarg($to) . ' ' . escapeshellarg($path)) === 0 && is_link($this->dir . '/work/' . $path);
    }

    public function testATextTakesThePlaceOfTheOneThatWasRead(): void {
        $sum = hash('sha256', "one\n");
        self::assertSame('done', $this->write('a.txt', "two\r\n", $sum));
        self::assertSame("two\r\n", $this->text('a.txt'));
        self::assertSame('changed', $this->write('a.txt', 'mine', $sum));
        self::assertSame("two\r\n", $this->text('a.txt'));
        self::assertSame('gone', $this->write('no.txt', 'x', $sum));
        self::assertSame('failed', $this->write('no/a.txt', 'x', $sum));
    }

    public function testANewFileTakesNoPlaceOfAnother(): void {
        self::assertSame('done', $this->write("src/it's -n.txt", '', ''));
        self::assertSame('', $this->text("src/it's -n.txt"));
        self::assertSame('done', $this->write('-rf', 'x', ''));
        self::assertSame('exists', $this->write('a.txt', 'x', ''));
        self::assertSame('exists', $this->write('src', 'x', ''));
        self::assertSame("one\n", $this->text('a.txt'));
    }

    public function testRightsStayAndTheRightToRunAsAnotherDoesNot(): void {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('No rights of files here');
        }
        chmod($this->dir . '/work/a.txt', 04755);
        self::assertSame('done', $this->write('a.txt', 'x', hash('sha256', "one\n")));
        clearstatcache();
        self::assertSame(0755, (int) fileperms($this->dir . '/work/a.txt') & 07777);
    }

    public function testALinkLeadsNowhere(): void {
        file_put_contents($this->dir . '/out/c.txt', 'c');
        if (!$this->link('../out', 'away') || !$this->link('../out/c.txt', 'c.txt')) {
            self::markTestSkipped('No links here');
        }
        self::assertSame('failed', $this->write('away/c.txt', 'x', hash('sha256', 'c')));
        self::assertSame('failed', $this->write('away/new.txt', 'x', ''));
        self::assertSame('failed', $this->write('c.txt', 'x', hash('sha256', 'c')));
        self::assertSame(3, $this->sh(EditShell::folder('away/new')));
        self::assertSame(3, $this->sh(EditShell::move('a.txt', 'away/a.txt')));
        self::assertSame(3, $this->sh(EditShell::drop('away/c.txt', true)));
        self::assertSame(0, $this->sh(EditShell::drop('away', true)), 'the link itself goes');
        self::assertSame('c', file_get_contents($this->dir . '/out/c.txt'));
    }

    public function testAFolderIsMadeAndThingsAreMoved(): void {
        self::assertSame(0, $this->sh(EditShell::folder('new dir')));
        self::assertSame(10, $this->sh(EditShell::folder('new dir')));
        self::assertSame(3, $this->sh(EditShell::folder('no/dir')));
        self::assertSame(0, $this->sh(EditShell::move('src', 'new dir/src')));
        self::assertSame("b\n", $this->text('new dir/src/b.txt'));
        self::assertSame(10, $this->sh(EditShell::move('a.txt', 'new dir/src')));
        self::assertSame(4, $this->sh(EditShell::move('no', 'yes')));
        self::assertSame(1, $this->sh(EditShell::move('new dir', 'new dir/in')), 'not into itself');
        self::assertSame("one\n", $this->text('a.txt'));
    }

    public function testWhatIsDeletedIsKeptFirst(): void {
        self::assertSame(8, $this->sh(EditShell::drop('a.txt', false)), 'no repository to keep it');
        self::assertSame("one\n", $this->text('a.txt'));
        $this->sh('git init -q -b main . && git config user.name x && git config user.email x@x && echo "*.tmp" > .gitignore && git add . && git commit -qm one');
        file_put_contents($this->dir . '/work/src/new.txt', 'new');
        self::assertSame(0, $this->sh(EditShell::drop('src', false)));
        self::assertNull($this->text('src/b.txt'));
        self::assertSame(0, $this->sh('[ "$(git cat-file -p refs/mercurius/snapshots/1:src/new.txt)" = new ]'), 'also what git did not track');

        mkdir($this->dir . '/work/src');
        file_put_contents($this->dir . '/work/src/x.tmp', 'x');
        file_put_contents($this->dir . '/work/src/y.txt', 'y');
        self::assertSame(8, $this->sh(EditShell::drop('src', false)), 'a file no snapshot has');
        self::assertSame('x', $this->text('src/x.tmp'));
        self::assertSame(0, $this->sh(EditShell::drop('src', true)));
        self::assertNull($this->text('src/y.txt'));
    }

    public function testARepositoryIsNotDeletedByAPress(): void {
        $this->sh('git init -q src');
        self::assertSame(6, $this->sh(EditShell::drop('src', true)));
        self::assertSame(0, $this->sh(EditShell::move('src', 'lib')), 'a repository of its own goes whole');
        $this->sh('rm -rf lib/.git && echo "gitdir: ../.git/modules/lib" > lib/.git');
        self::assertSame(6, $this->sh(EditShell::move('lib', 'src')), 'a submodule would come apart');
    }
}
