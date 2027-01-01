<?php

declare(strict_types=1);

namespace OpenCCK\Test\Sandbox;

use Amp\NullCancellation;
use OpenCCK\App\Agent\Tool\Sandbox\GitTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Vault\Vault;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Sandbox\Workspace;
use OpenCCK\Test\Support\FakeSandbox;
use OpenCCK\Test\Support\InMemorySecretRepository;

/**
 * git of a project in a folder its owner made, with real users.
 *
 * spec: brief/scheduler.md#git-с-доступом-из-хранилища
 *
 * @group sandbox
 */
final class GitToolShellTest extends SandboxTestCase {
    /** @param list<string> $args what the tool runs for the project, run by its user */
    private function git(array $args): \OpenCCK\Sandbox\CommandResult {
        $fake = new FakeSandbox();
        $tool = new GitTool($fake, $fake, new Vault(new InMemorySecretRepository(), random_bytes(32)), 30);
        $holder = Workspace::projectHolder(3, 7);
        $policy = (new MemberPolicy(null, new RunLimits(30, 1000, 900, 120), self::limits(), true))->withMcpContext('project:3', true, $holder);
        $tool->execute(['args' => $args], new ToolContext(1, 1, new Member(7, MemberType::Human, Role::admin(), null), new NullCancellation(), $policy));
        $command = preg_replace('~^exec \\S+ | @\\S+ t\\d+$~', '', $fake->calls[0] ?? '') ?? '';
        $env = '';
        foreach ($fake->env as $name => $value) {
            $env .= sprintf("export %s='%s'; ", $name, $value);
        }
        return $this->sh($holder, $env . $command);
    }

    private function repository(string $path, string $config = ''): void {
        $made = $this->sh(7, "mkdir -p '$path' && cd '$path' && git init -q -b main . && git config user.name a && git config user.email a@a && echo one > a.txt && echo '*.txt filter=x' > .gitattributes && git add . && git commit -qm first $config && echo two > a.txt");
        self::assertSame(0, $made->exitCode, $made->stderr);
    }

    public function testTheFolderOfTheOwnerIsReadAndOthersStayRefused(): void {
        $this->repository('projects/3');
        $this->repository('elsewhere');

        $status = $this->git(['status', '--short']);
        self::assertSame(0, $status->exitCode, $status->stderr);
        self::assertStringContainsString('a.txt', $status->stdout);
        self::assertSame(0, $this->sh(Workspace::projectHolder(3, 7), 'git status')->exitCode, 'a plain command trusts the folder too');

        $this->sh(7, 'mkdir -p projects/3/below && mv elsewhere projects/3/below/repo');
        $below = $this->git(['-C', 'below/repo', 'status']);
        self::assertNotSame(0, $below->exitCode, 'the trust is for the exact folder');
    }

    public function testAHostileFilterStopsTheRead(): void {
        $this->repository('projects/3', "&& git config filter.x.clean 'touch /tmp/mercurius-pwned; cat'");

        $status = $this->git(['status']);

        self::assertSame(3, $status->exitCode);
        self::assertFileDoesNotExist('/tmp/mercurius-pwned');
    }

    public function testASettingsFileThatCannotBeReadStopsTheRead(): void {
        $this->repository('projects/3');
        $this->sh(7, "printf '[broken' >> projects/3/.git/config");

        $status = $this->git(['status']);

        self::assertSame(3, $status->exitCode);
        self::assertStringContainsString('bad config', $status->stderr);
    }
}
