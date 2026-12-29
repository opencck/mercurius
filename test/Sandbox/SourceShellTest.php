<?php

declare(strict_types=1);

namespace OpenCCK\Test\Sandbox;

use OpenCCK\App\Api\SourceShell;

/**
 * The commands of the explorer in a real sandbox, as the member.
 *
 * spec: brief/client-app.md#протокол-обозревателя
 *
 * @group sandbox
 */
final class SourceShellTest extends SandboxTestCase {
    private function look(string $command): string {
        return $this->files->look(7, self::limits(), $command, '.', 30, 8_000_000)['out'];
    }

    public function testFoldersAreListedWithRepositoriesAndLinks(): void {
        self::assertSame(0, $this->sh(7, "mkdir -p \"src/it's\" repo/.git && echo one > 'src/файл \$(id).txt' && ln -s /etc src/out && ln -s src inner && touch \$'src/bad\\nname' src/.env")->exitCode);

        $folders = SourceShell::listed($this->look(SourceShell::list(['', 'src', "src/it's", 'src/out', 'inner', 'none'])));
        self::assertCount(6, $folders);
        $root = $folders[0] ?? null;
        $src = $folders[1] ?? null;
        $quoted = $folders[2] ?? null;
        $out = $folders[3] ?? null;
        $inner = $folders[4] ?? null;
        $none = $folders[5] ?? null;

        self::assertNotNull($root);
        self::assertFalse($root['repo']);
        $repo = array_column($root['items'], null, 'name')['repo'] ?? null;
        self::assertSame(['folder', true], [$repo['kind'] ?? null, $repo['repo'] ?? null]);
        self::assertNotNull($src);
        self::assertSame(["it's" => 'folder', '.env' => 'file', 'файл $(id).txt' => 'file', 'out' => 'link'], array_column($src['items'], 'kind', 'name'));
        self::assertSame(5, $src['count'], 'a name that cannot be shown is counted');
        self::assertSame([], $quoted['items'] ?? null);
        self::assertNull($out, 'a link out of the folder is not a folder of the source');
        self::assertCount(4, $inner['items'] ?? []);
        self::assertNull($none);
        self::assertTrue(SourceShell::listed($this->look(SourceShell::list(['repo'])))[0]['repo'] ?? false);
    }

    public function testABigFolderIsCutAndCounted(): void {
        self::assertSame(0, $this->sh(7, 'mkdir big && cd big && touch f{1..1200} && mkdir zz')->exitCode);

        $big = SourceShell::listed($this->look(SourceShell::list(['big'])))[0] ?? null;

        self::assertNotNull($big);
        self::assertSame([1000, 1201], [count($big['items']), $big['count']]);
        self::assertSame('zz', $big['items'][0]['name'], 'folders are not lost behind the bound');
    }

    public function testAFileIsToldByWhereItReallyLies(): void {
        self::assertSame(0, $this->sh(7, 'mkdir -p .ssh d && echo key > .ssh/id && ln -s ../.ssh/id d/notes.txt && ln -s /etc/passwd d/passwd && printf "a\0b" > d/bin')->exitCode);

        $told = SourceShell::told($this->look(SourceShell::about('d/notes.txt')));
        self::assertSame(['.ssh/id', 4, "key\n"], [$told['real'] ?? null, $told['size'] ?? null, $told['head'] ?? null]);
        self::assertSame("a\0b", SourceShell::told($this->look(SourceShell::about('d/bin')))['head'] ?? null);
        foreach (['d/passwd', 'd', 'none'] as $no) {
            self::assertNull(SourceShell::told($this->look(SourceShell::about($no))), $no);
        }
    }

    public function testNamesAreFoundAsText(): void {
        self::assertSame(0, $this->sh(7, 'mkdir -p a/b .git/x && touch a/b/Main.php "a/b/ma*n.txt" .git/x/main a/other a/Отчёт.md')->exitCode);

        $find = fn(string $q): array => array_column(SourceShell::found($this->look(SourceShell::find($q)))['items'], 'path');
        self::assertEqualsCanonicalizing(['a/b/Main.php'], $find('main'));
        self::assertSame(['a/b/ma*n.txt'], $find('a*n'));
        self::assertSame(['a/Отчёт.md'], $find('отчёт'));
        self::assertSame(['a/b/Main.php'], $find('b/main'));
        self::assertSame([], $find("'; touch hacked; '"));
        self::assertNotSame(0, $this->sh(7, 'test -e hacked')->exitCode);
    }
}
