<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Sandbox;

use PHPUnit\Framework\TestCase;

/**
 * `node-install`: another version of Node into the home of who asks, from the mirror of the image, by its sum.
 *
 * spec: brief/agent-loop.md#версии-nodejs
 */
final class NodeInstallTest extends TestCase {
    private string $tree = '';

    protected function setUp(): void {
        if (!NodeTree::usable()) {
            self::markTestSkipped('no bash here');
        }
        $this->tree = NodeTree::make();
        NodeTree::version($this->tree . '/node/default', 'v24.3.0');
        mkdir($this->tree . '/home/work', 0777, true);
    }

    protected function tearDown(): void {
        if ($this->tree !== '') {
            NodeTree::remove($this->tree);
        }
    }

    /** @return array{int, string, string} */
    private function install(string ...$args): array {
        return NodeTree::run($this->tree, [$this->tree . '/node/shim/node-install', ...$args], $this->tree . '/home/work');
    }

    /** @return list<string> what lies in the folder of versions */
    private function versions(): array {
        return array_values(array_diff(NodeTree::names($this->tree . '/home/.node'), ['.gitignore']));
    }

    public function testWithoutArgumentsItTellsWhatIsHereAndHowToChoose(): void {
        NodeTree::version($this->tree . '/home/.node/v20.1.0', 'v20.1.0');
        [$code, $out] = $this->install();

        self::assertSame(0, $code);
        self::assertStringContainsString('Node here: v24.3.0 (the version of the image)', $out);
        self::assertStringContainsString('Installed: v24.3.0 (image), v20.1.0', $out);
        self::assertStringContainsString('node-install 22', $out);
        self::assertStringContainsString('.nvmrc', $out);
        self::assertStringContainsString('MERCURIUS_NODE=', $out);

        file_put_contents($this->tree . '/home/work/.nvmrc', '20');
        self::assertStringContainsString('Node here: v20.1.0 (named by .nvmrc', $this->install()[1]);

        file_put_contents($this->tree . '/home/work/.nvmrc', '21');
        [$code, $out] = $this->install();
        self::assertSame(0, $code);
        self::assertStringContainsString('Node here: none — Node 21 is not installed here: run "node-install 21"', $out);
    }

    public function testAMajorTakesTheNewestOfItByTheSumOfTheMirror(): void {
        NodeTree::release($this->tree, '20.5.0');
        [$code, $out, $err] = $this->install('20');

        self::assertSame([0, ''], [$code, $err]);
        self::assertStringContainsString('Node v20.5.0 is installed', $out);
        self::assertSame(['v20.5.0'], $this->versions(), 'nothing temporary is left');
        self::assertSame("*\n", file_get_contents($this->tree . '/home/.node/.gitignore'), 'the versions are not a change of the repository they lie in');

        file_put_contents($this->tree . '/home/work/.nvmrc', '20');
        self::assertSame("node v20.5.0 -v\n", NodeTree::run($this->tree, [$this->tree . '/node/shim/node', '-v'], $this->tree . '/home/work')[1]);

        [$code, $out] = $this->install('v20.5.0');
        self::assertSame(0, $code);
        self::assertStringContainsString('already', $out);
    }

    public function testAFullVersionAndAMinorAreFound(): void {
        NodeTree::release($this->tree, '20.5.0');
        NodeTree::release($this->tree, '20.5.3');
        NodeTree::release($this->tree, '20.6.0');

        self::assertSame(0, $this->install('20.5.0')[0]);
        self::assertSame(0, $this->install('20.5')[0]);
        self::assertSame(['v20.5.0', 'v20.5.3'], $this->versions());
    }

    public function testAnArchiveWithAnotherSumIsNotInstalled(): void {
        NodeTree::release($this->tree, '20.5.0', sum: str_repeat('a', 64));
        [$code, $out, $err] = $this->install('20.5.0');

        self::assertNotSame(0, $code);
        self::assertSame('', $out);
        self::assertStringContainsString('sum', $err);
        self::assertSame([], $this->versions());
    }

    public function testANameInTheSumsThatLeavesTheFolderIsNotFollowed(): void {
        NodeTree::release($this->tree, '20.5.0', archiveName: 'node-v20.5.0/../../x-linux-x64.tar.xz');

        self::assertNotSame(0, $this->install('20')[0]);
        self::assertFalse(is_dir($this->tree . '/home/.node') && $this->versions() !== []);
    }

    public function testAFileOfCurlInTheFolderDoesNotSteerTheDownload(): void {
        // the home of a project is its repository: .curlrc there may be foreign (a proxy, no check of TLS)
        NodeTree::release($this->tree, '20.5.0');
        file_put_contents($this->tree . '/home/.curlrc', "url = \"file:///nonexistent\"\nmax-filesize = 1\n");

        self::assertSame([0, ''], array_values(array_diff_key($this->install('20.5.0'), [1 => null])));
        self::assertSame(['v20.5.0'], $this->versions());
    }

    /** @dataProvider refused */
    public function testWhatIsNotAVersionIsRefused(string ...$args): void {
        NodeTree::version($this->tree . '/home/.node/v20.1.0', 'v20.1.0');
        NodeTree::release($this->tree, '20.5.0');
        [$code, $out] = $this->install(...$args);

        self::assertSame(2, $code);
        self::assertSame('', $out);
        self::assertSame(['v20.1.0'], $this->versions());
        self::assertFileDoesNotExist($this->tree . '/home/work/pwned');
    }

    /** @return iterable<string, list<string>> */
    public static function refused(): iterable {
        yield 'a command' => ['20; touch pwned'];
        yield 'a substitution' => ['$(touch pwned)'];
        yield 'a path' => ['../20.1.0'];
        yield 'a name of a line' => ['lts/iron'];
        yield 'a removal by a path' => ['--remove', '../work'];
        yield 'a removal of a part' => ['--remove', '20'];
        yield 'a removal of nothing' => ['--remove'];
        yield 'an option' => ['--force', '20'];
    }

    public function testAVersionIsRemovedByItsFullNumber(): void {
        NodeTree::version($this->tree . '/home/.node/v20.1.0', 'v20.1.0');
        NodeTree::version($this->tree . '/home/.node/v18.20.8', 'v18.20.8');

        self::assertSame(0, $this->install('--remove', '20.1.0')[0]);
        self::assertSame(['v18.20.8'], $this->versions());
        self::assertSame(1, $this->install('--remove', '20.1.0')[0], 'it is not there any more');
        self::assertSame(1, $this->install('--remove', '24.3.0')[0], 'the version of the image is not the member\'s');
    }

    public function testAMirrorThatIsNotHttpsIsNotAsked(): void {
        file_put_contents($this->tree . '/node/mirror', "http://example.org/dist\n");

        [$code, , $err] = $this->install('20');
        self::assertNotSame(0, $code);
        self::assertStringContainsString('mirror', $err);
    }
}
