<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Sandbox;

use OpenCCK\Sandbox\SandboxError;
use OpenCCK\Sandbox\Workspace;
use PHPUnit\Framework\TestCase;

final class WorkspaceTest extends TestCase {
    public function testMemberNaming(): void {
        $workspace = new Workspace();

        self::assertSame('p7', $workspace->user(7));
        self::assertSame(20007, $workspace->uid(7));
        self::assertSame('/workspace/p7', $workspace->home(7));
    }

    /** spec: brief/agent-loop.md#раскладка-каталогов — the owners' area is the root, worked in by a user of its own */
    public function testTheAgentOwnersAreaIsTheRoot(): void {
        $workspace = new Workspace();

        self::assertSame(['owners', 19999, '/workspace'], [$workspace->user(Workspace::AGENT_OWNERS), $workspace->uid(Workspace::AGENT_OWNERS), $workspace->home(Workspace::AGENT_OWNERS)]);
        self::assertSame('/workspace/p8/x', $workspace->resolve(Workspace::AGENT_OWNERS, 'p8/x'), 'a member\'s folder from the root');
        self::assertSame('/workspace', $workspace->resolve(Workspace::AGENT_OWNERS, '.'));
        $this->expectException(SandboxError::class);
        $workspace->resolve(Workspace::AGENT_OWNERS, '../etc');
    }

    /** spec: brief/agent-loop.md#папка-контекста — a project works by a user of its own, in its folder in its owner's */
    public function testAProjectIsAHolderOfItsOwnInsideItsAgentOwnersFolder(): void {
        $workspace = new Workspace();
        $holder = Workspace::projectHolder(12, 7);

        self::assertLessThan(0, $holder);
        self::assertTrue(Workspace::isProject($holder));
        self::assertFalse(Workspace::isProject(7));
        self::assertFalse(Workspace::isProject(Workspace::AGENT_OWNERS));
        self::assertSame([12, 7], [Workspace::projectOf($holder), Workspace::memberOf($holder)]);
        self::assertSame(['j12', 3000012, '/workspace/p7/projects/12'], [$workspace->user($holder), $workspace->uid($holder), $workspace->home($holder)]);
        self::assertSame('/workspace/p7/projects/12/a.txt', $workspace->resolve($holder, 'a.txt'));
        self::assertNotSame($holder, Workspace::projectHolder(12, 8), 'another owner, another holder');

        $this->expectException(SandboxError::class);
        $workspace->resolve($holder, '../../secret.txt');
    }

    public function testResolveKeepsPathsInsideHome(): void {
        $workspace = new Workspace();

        self::assertSame('/workspace/p7/b', $workspace->resolve(7, 'a/../b'));
        self::assertSame('/workspace/p7', $workspace->resolve(7, '.'));
        self::assertSame('/workspace/p7', $workspace->resolve(7, ''));
        self::assertSame('/workspace/p7/x/y', $workspace->resolve(7, '/workspace/p7/x//y/'));
    }

    /** @return iterable<string, array{string}> */
    public static function escapes(): iterable {
        yield 'parent' => ['../p8/x'];
        yield 'absolute' => ['/etc/passwd'];
        yield 'sibling' => ['/workspace/p8'];
        yield 'prefix trick' => ['/workspace/p77/x'];
        yield 'deep parent' => ['a/../../..'];
    }

    /** @dataProvider escapes */
    public function testResolveRejectsEscape(string $path): void {
        $this->expectException(SandboxError::class);
        $this->expectExceptionMessage('вне папки участника');
        (new Workspace())->resolve(7, $path);
    }

    public function testResolveRejectsNul(): void {
        $this->expectException(SandboxError::class);
        (new Workspace())->resolve(7, "a\0b");
    }

    /** spec: brief/agent-loop.md#раскладка-каталогов — a file of a user of the host is nobody's here */
    public function testAUserOfTheHostIsNobodyOfTheSandbox(): void {
        self::assertTrue(Workspace::isHostUid(1000));
        self::assertTrue(Workspace::isHostUid(1012));
        self::assertFalse(Workspace::isHostUid(0), 'root');
        self::assertFalse(Workspace::isHostUid(Workspace::AGENT_OWNERS_UID));
        self::assertFalse(Workspace::isHostUid(Workspace::UID_BASE + 1));
        self::assertFalse(Workspace::isHostUid(Workspace::PROJECT_UID_BASE + 3));
    }
}
