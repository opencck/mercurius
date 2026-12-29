<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Sandbox\CommandOutcome;
use OpenCCK\App\Agent\Sandbox\FolderGit;
use OpenCCK\App\Service\ProjectCommands;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Project\Project;
use OpenCCK\Sandbox\Workspace;
use OpenCCK\Test\Support\FakeSandbox;
use OpenCCK\Test\Support\InMemoryProjectRepository;

use function Mercurius\I18n\t;

/** spec: brief/scheduler.md#репозиторий-папки-проекта */
final class ProjectGitCommandTest extends AsyncTestCase {
    public function testTheRepositoryOfTheChatsProjectIsMadeAndTakenAwayAfterAWord(): void {
        $sandbox = new FakeSandbox();
        $projects = new InMemoryProjectRepository();
        $commands = new ProjectCommands($projects);
        $commands->useGit(new FolderGit($sandbox), static fn(Project $p): array => [Workspace::projectHolder($p->id, 1), new SandboxLimits(100, 10, 5, 1000, 1)]);

        self::assertSame(t('service.project_commands.u_etogo_chata_net_proekta'), $commands->project('telegram', '42', 'git on'));
        self::assertSame([], $sandbox->calls);
        $commands->project('telegram', '42', 'Site');

        self::assertSame(t('service.project_commands.git_usage'), $commands->project('telegram', '42', 'git'));
        self::assertSame(t('service.project_commands.git_made'), $commands->project('telegram', '42', 'git on'));
        $sandbox->outcomes = [new CommandOutcome(5, '- 0', '', false, false, 1), new CommandOutcome(0, '', '', false, false, 1), new CommandOutcome(4, '', '', false, false, 1)];
        self::assertSame(sprintf(t('service.project_commands.git_asks'), '?', 0), $commands->project('telegram', '42', 'git off'));
        self::assertSame(t('service.project_commands.git_gone'), $commands->project('telegram', '42', 'git off yes'));
        self::assertSame(t('service.project_commands.git_not_ours'), $commands->project('telegram', '42', 'git off'));
    }
}
