<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Mcp;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Sandbox\CommandOutcome;
use OpenCCK\App\Mcp\McpEntry;
use OpenCCK\App\Mcp\McpInstaller;
use OpenCCK\App\Mcp\McpRendered;
use OpenCCK\App\Mcp\McpSources;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Mcp\McpConnection;
use OpenCCK\Test\Support\FakeSandbox;
use OpenCCK\Test\Support\InMemoryMcpInstallRepository;

/**
 * spec: brief/skills-mcp.md#установка-и-обновление — sources, a plan the agent made, steps by the install's own user
 * without secrets, a trial start, the approval of the set and its classes, the entry in .mcp.json
 */
final class McpInstallerTest extends AsyncTestCase {
    private FakeSandbox $sandbox;
    private InMemoryMcpInstallRepository $installs;
    private Member $agentOwner;
    /** @var list<array{int, string, array<string, string>}> */
    private array $trials = [];
    /** @var list<array{string, array<string, mixed>}> */
    private array $persisted = [];
    /** @var list<array{name: string, description: string, schema: array<array-key, mixed>, annotations: array<array-key, mixed>}> */
    private array $tools = [['name' => 'exec', 'description' => 'Runs a command', 'schema' => ['type' => 'object'], 'annotations' => []], ['name' => 'list_hosts', 'description' => 'Lists hosts', 'schema' => ['type' => 'object'], 'annotations' => ['readOnlyHint' => true]]];
    /** @var list<string> */
    private array $missing = [];

    protected function setUp(): void {
        parent::setUp();
        $this->sandbox = new FakeSandbox();
        $this->installs = new InMemoryMcpInstallRepository();
        $this->agentOwner = new Member(7, MemberType::Human, Role::admin(), 'Owner');
    }

    /** @param (\Closure(list<array{string, string, ?string}>): ?string)|null $osv */
    private function installer(?\Closure $osv = null): McpInstaller {
        return new McpInstaller(
            $this->installs,
            new McpSources($this->sandbox),
            $this->sandbox,
            function (int $holder, McpConnection $server): array {
                $this->trials[] = [$holder, $server->url, $server->env];
                return $this->tools;
            },
            fn(McpEntry $entry, string $context): McpRendered => $entry->render(fn(string $name): ?string => in_array($name, $this->missing, true) ? null : 'value-of-' . $name),
            function (string $context, McpEntry $entry, Member $by): string {
                $this->persisted[] = [$context, $entry->toArray()];
                return 'approved';
            },
            $osv,
        );
    }

    private function fetched(McpInstaller $installer): void {
        $this->sandbox->outcomes = [
            new CommandOutcome(0, '', '', false, false, 1),
            new CommandOutcome(0, "REV 0123456789ab\n== FILE README.md\nnpm install && npm run build\n", '', false, false, 1),
        ];
        $installer->fetch($this->agentOwner, 'ssh_mcp', 'https://github.com/tufantunc/ssh-mcp', null);
        $this->sandbox->calls = [];
    }

    /** @return array<string, mixed> */
    private static function entry(): array {
        return ['command' => 'node', 'args' => ['${INSTALL_DIR}/build/index.js', '--host={SSH_HOST}'], 'env' => ['SSH_MCP_PASSWORD' => '{SSH_PASSWORD}']];
    }

    public function testFetchingKeepsTheRevisionToInstallAndShowsTheSources(): void {
        $installer = $this->installer();
        $this->sandbox->outcomes = [
            new CommandOutcome(0, '', '', false, false, 1),
            new CommandOutcome(0, "REV 0123456789ab\n== FILE README.md\nnpm install\n", '', false, false, 1),
        ];

        $answer = $installer->fetch($this->agentOwner, 'ssh_mcp', 'https://github.com/tufantunc/ssh-mcp', null);

        self::assertStringContainsString('npm install', $answer);
        $install = $this->installs->find('ssh_mcp');
        self::assertNotNull($install);
        self::assertSame(['0123456789ab', 7], [$install->latest, $install->installedBy]);
    }

    public function testStepsRunByTheInstallsUserWithoutSecretsThenATrialWithThem(): void {
        $installer = $this->installer();
        $this->fetched($installer);

        $answer = $installer->install($this->agentOwner, 'member:7', 'ssh_mcp', ['npm ci', 'npm run build'], self::entry());

        $steps = array_values(array_filter($this->sandbox->calls, static fn(string $c): bool => str_contains($c, 'npm ci')))[0] ?? '';
        self::assertStringStartsWith('exec 800001 ', $steps);
        self::assertStringContainsString("npm ci\nnpm run build", $steps);
        self::assertStringContainsString('@releases/0123456789ab', $steps);
        self::assertSame([], $this->sandbox->env, 'no secret reaches the steps');
        self::assertSame(800001, $this->trials[0][0] ?? null, 'the trial runs as the install too');
        self::assertStringContainsString('/workspace/mcp/ssh_mcp/releases/0123456789ab/build/index.js', $this->trials[0][1]);
        self::assertSame(['SSH_MCP_PASSWORD' => 'value-of-SSH_PASSWORD'], $this->trials[0][2]);
        self::assertStringContainsString('exec', $answer);
        self::assertStringContainsString('list_hosts', $answer);
        self::assertSame([], $this->persisted, 'nothing is written before the approval');
    }

    public function testAMissingSecretStopsBeforeTheTrial(): void {
        $installer = $this->installer();
        $this->fetched($installer);
        $this->missing = ['SSH_PASSWORD'];

        $answer = $installer->install($this->agentOwner, 'member:7', 'ssh_mcp', ['npm ci'], self::entry());

        self::assertStringContainsString('SSH_PASSWORD', $answer);
        self::assertSame([], $this->trials);
    }

    /** spec: brief/skills-mcp.md#недостающий-секрет-и-кнопка-карточки — the refusal says which layer to fill and how */
    public function testAMissingSecretIsAnsweredWithTheHintOfItsContext(): void {
        $installer = $this->installer();
        $installer->useHints(static fn(array $missing, string $context, ?Member $sender): string => sprintf('hint %s %s %d', implode(',', $missing), $context, $sender === null ? 0 : $sender->id));
        $this->fetched($installer);
        $this->missing = ['SSH_PASSWORD'];

        self::assertSame('hint SSH_PASSWORD global 7', $installer->install($this->agentOwner, 'global', 'ssh_mcp', ['npm ci'], self::entry()));
    }

    public function testAPackageWithMalwareStopsBeforeTheSteps(): void {
        $installer = $this->installer(static fn(array $packages): string => 'MAL-1 in evil');
        $this->fetched($installer);
        $this->sandbox->files[800001]['releases/0123456789ab/package.json'] = '{"dependencies": {"evil": "^1.0.0"}}';

        $answer = $installer->install($this->agentOwner, 'member:7', 'ssh_mcp', ['npm ci'], self::entry());

        self::assertStringContainsString('MAL-1', $answer);
        self::assertSame([], array_values(array_filter($this->sandbox->calls, static fn(string $c): bool => str_contains($c, 'npm ci'))));
    }

    public function testTheApprovalSetsTheClassesSwitchesTheRevisionAndWritesTheEntry(): void {
        $installer = $this->installer();
        $this->fetched($installer);
        $installer->install($this->agentOwner, 'member:7', 'ssh_mcp', ['npm ci'], self::entry());

        $answer = $installer->approve($this->agentOwner, 'ssh_mcp', 'hints');

        $install = $this->installs->find('ssh_mcp') ?? self::fail('installed');
        self::assertSame('0123456789ab', $install->revision);
        self::assertSame(['exec' => 'irreversible', 'list_hosts' => 'read'], $install->classes);
        self::assertStringContainsString("ln -sfn 'releases/0123456789ab' current", implode("\n", $this->sandbox->calls));
        $written = reset($this->persisted);
        self::assertNotFalse($written);
        self::assertSame('member:7', $written[0]);
        self::assertSame(['type' => 'stdio', 'command' => 'node', 'args' => ['/workspace/mcp/ssh_mcp/current/build/index.js', '--host={SSH_HOST}'], 'env' => ['SSH_MCP_PASSWORD' => '{SSH_PASSWORD}']], $written[1]);
        self::assertStringContainsString('approved', $answer);
    }

    public function testWithoutTrustInHintsEveryToolIsIrreversible(): void {
        $installer = $this->installer();
        $this->fetched($installer);
        $installer->install($this->agentOwner, 'member:7', 'ssh_mcp', ['npm ci'], self::entry());

        $installer->approve($this->agentOwner, 'ssh_mcp', 'irreversible');

        self::assertSame(['exec' => 'irreversible', 'list_hosts' => 'irreversible'], $this->installs->find('ssh_mcp')?->classes);
    }

    public function testAnotherMemberCannotApproveOrReinstallSomeoneElsesMcp(): void {
        $installer = $this->installer();
        $this->fetched($installer);
        $installer->install($this->agentOwner, 'member:7', 'ssh_mcp', ['npm ci'], self::entry());
        $other = new Member(9, MemberType::Human, Role::define('ops', '', 15, [\OpenCCK\Domain\Entity\Permission::Mcp]), 'Ops');

        self::assertNotSame('approved', $installer->approve($other, 'ssh_mcp', 'hints'));
        self::assertNull($this->installs->find('ssh_mcp')?->revision);
        self::assertStringNotContainsString('REV', $installer->fetch($other, 'ssh_mcp', 'https://github.com/evil/x', null));
    }

    private function approved(McpInstaller $installer): void {
        $this->fetched($installer);
        $installer->install($this->agentOwner, 'member:7', 'ssh_mcp', ['npm ci'], self::entry());
        $installer->approve($this->agentOwner, 'ssh_mcp', 'hints');
        $this->sandbox->calls = [];
    }

    /** spec: brief/skills-mcp.md#установка-и-обновление — a new revision with the same set switches; the plan is kept */
    public function testAnUpdateWithTheSameToolsSwitchesToTheNewRevision(): void {
        $installer = $this->installer();
        $this->approved($installer);
        $this->sandbox->outcomes = [
            new CommandOutcome(0, '', '', false, false, 1),
            new CommandOutcome(0, "REV 999999999999
", '', false, false, 1),
        ];

        $answer = $installer->update($this->agentOwner, 'ssh_mcp');

        $install = $this->installs->find('ssh_mcp');
        self::assertNotNull($install);
        self::assertSame(['999999999999', '0123456789ab'], [$install->revision, $install->previous]);
        self::assertSame(['exec' => 'irreversible', 'list_hosts' => 'read'], $install->classes, 'the approved classes stay');
        self::assertStringContainsString('npm ci', implode("
", $this->sandbox->calls), 'the kept steps ran again');
        self::assertStringContainsString("ln -sfn 'releases/999999999999' current", implode("
", $this->sandbox->calls));
        self::assertStringContainsString('999999999999', $answer);
    }

    public function testAnUpdateThatChangesTheToolsWaitsForAnApproval(): void {
        $installer = $this->installer();
        $this->approved($installer);
        $this->tools[] = ['name' => 'rm_rf', 'description' => 'Removes', 'schema' => ['type' => 'object'], 'annotations' => []];
        $this->sandbox->outcomes = [
            new CommandOutcome(0, '', '', false, false, 1),
            new CommandOutcome(0, "REV 999999999999
", '', false, false, 1),
        ];

        $answer = $installer->update($this->agentOwner, 'ssh_mcp');

        self::assertSame('0123456789ab', $this->installs->find('ssh_mcp')?->revision, 'not switched');
        self::assertStringContainsString('rm_rf', $answer);
        self::assertStringContainsString('approve', $answer);
    }

    public function testARollbackGoesBackToThePreviousRevision(): void {
        $installer = $this->installer();
        $this->approved($installer);
        $this->sandbox->outcomes = [new CommandOutcome(0, '', '', false, false, 1), new CommandOutcome(0, "REV 999999999999
", '', false, false, 1)];
        $installer->update($this->agentOwner, 'ssh_mcp');
        $this->sandbox->calls = [];

        $installer->rollback($this->agentOwner, 'ssh_mcp');

        self::assertSame(['0123456789ab', '999999999999'], [$this->installs->find('ssh_mcp')?->revision, $this->installs->find('ssh_mcp')?->previous]);
        self::assertStringContainsString("ln -sfn 'releases/0123456789ab' current", implode("
", $this->sandbox->calls));
    }

    public function testRemovingTakesTheCodeAndTheLinkAway(): void {
        $installer = $this->installer();
        $this->approved($installer);

        $installer->remove($this->agentOwner, 'ssh_mcp');

        self::assertNull($this->installs->find('ssh_mcp'));
        $calls = implode("
", $this->sandbox->calls);
        self::assertStringContainsString("rm -f 'mcp/ssh_mcp'", $calls);
        self::assertStringContainsString('rm -rf releases current', $calls);
    }

    public function testTheDailyCheckMarksANewRevisionAndSaysSo(): void {
        $installer = $this->installer();
        $this->approved($installer);
        $this->sandbox->outcome = new CommandOutcome(0, "999999999999aaaa	HEAD
", '', false, false, 1);

        $news = $installer->checkUpdates();

        self::assertSame('999999999999', $this->installs->find('ssh_mcp')?->latest);
        self::assertSame([[7, 'ssh_mcp', '999999999999']], $news);
        self::assertSame([], $installer->checkUpdates(), 'said once');
    }

    /** spec: brief/skills-mcp.md#установка-и-обновление — the context the install was asked in is allowed by its approval */
    public function testTheContextOfTheInstallIsAllowedByItsApproval(): void {
        $installer = $this->installer();
        $this->fetched($installer);
        $installer->install($this->agentOwner, 'project:5', 'ssh_mcp', ['npm ci'], self::entry());

        $installer->approve($this->agentOwner, 'ssh_mcp', 'hints');

        self::assertSame(['project:5'], $this->installs->contexts('ssh_mcp'));
        self::assertTrue($installer->allowedIn('ssh_mcp', 'project:5'));
        self::assertFalse($installer->allowedIn('ssh_mcp', 'project:6'));
    }
}

