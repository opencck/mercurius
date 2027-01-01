<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Sandbox;

use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Sandbox\CommandRunner;
use OpenCCK\Sandbox\Files;
use OpenCCK\Sandbox\Users;
use OpenCCK\Sandbox\Workspace;
use PHPUnit\Framework\TestCase;

/**
 * spec: brief/agent-loop.md#раскладка-каталогов — the owners read and write the members' files, but not as root
 */
final class CommandArgvTest extends TestCase {
    private static function runner(): CommandRunner {
        $workspace = new Workspace();
        $users = new Users($workspace);
        return new CommandRunner($workspace, $users, new Files($workspace, $users));
    }

    public function testTheMemoryOfADaemonIsACeilingNodeMayLift(): void {
        // spec: brief/agent-loop.md#версии-nodejs — soft for a daemon, hard where the owner limited the commands
        $limits = new SandboxLimits(100, 10, 5, 4096, 1);
        self::assertContains('--as=1024:unlimited', self::runner()->daemonArgv(7, $limits, '/workspace/p7', 1024));
        self::assertContains('--as=unlimited', self::runner()->daemonArgv(7, $limits, '/workspace/p7', 0));
        self::assertContains('--as=4096', self::runner()->argv(7, $limits, '/workspace/p7'));
    }

    public function testAMembersCommandHasNoCapabilities(): void {
        $argv = self::runner()->argv(7, new SandboxLimits(100, 10, 5, 0, 1), '/workspace/p7');

        self::assertContains('--reuid=20007', $argv);
        self::assertSame([], array_values(array_filter($argv, static fn(string $a): bool => str_contains($a, 'caps'))));
    }

    /** spec: brief/agent-loop.md#раскладка-каталогов — the owners reach the members' files by ACL, the kernel checks every one */
    public function testAnAgentOwnersCommandHasNoCapabilitiesEither(): void {
        self::assertSame([], preg_grep('~^GIT_~', self::runner()->argv(7, new SandboxLimits(100, 10, 5, 0, 1), '/workspace/p7')));
        $project = Workspace::projectHolder(3, 7);
        self::assertContains('GIT_CONFIG_SYSTEM=/etc/mercurius/git/j3.gitconfig', self::runner()->argv($project, new SandboxLimits(100, 10, 5, 0, 1), '/workspace/p7/projects/3'));
        self::assertSame('/etc/mercurius/git/j3.gitconfig', self::runner()->baseEnv($project)['GIT_CONFIG_SYSTEM'] ?? null);
        $argv = self::runner()->argv(Workspace::AGENT_OWNERS, new SandboxLimits(100, 10, 5, 0, 1), '/workspace');

        self::assertContains('--reuid=19999', $argv);
        self::assertContains('HOME=/workspace', $argv);
        self::assertSame([], array_values(array_filter($argv, static fn(string $a): bool => str_contains($a, 'caps'))), 'no capability: a link to a file of root gives nothing');
    }
}
