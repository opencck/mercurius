<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Device\LinkParams;
use Mercurius\Device\RpcError;
use Mercurius\Device\Session;
use OpenCCK\App\Agent\Sandbox\FolderGit;
use OpenCCK\App\Api\AppChatError;
use OpenCCK\App\Api\FileExplorer;
use OpenCCK\App\Api\SourceDeeds;
use OpenCCK\App\Api\SourceEdits;
use OpenCCK\App\Api\SourceGit;
use OpenCCK\App\Machine\MachineExplorer;
use OpenCCK\App\Machine\MachineFiles;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\App\Vault\Vault;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Test\Support\FakeSandbox;
use OpenCCK\Test\Support\InMemoryCommandAuditRepository;
use OpenCCK\Test\Support\InMemoryGitPersonRepository;
use OpenCCK\Test\Support\InMemoryMachineRepository;
use OpenCCK\Test\Support\InMemorySecretRepository;
use OpenCCK\Test\Support\MemoryDeviceTransport;
use Psr\Log\NullLogger;

use function Amp\async;
use function Amp\ByteStream\buffer;
use function Amp\delay;

/**
 * Member 2 keeps a machine with a working folder and a folder of project 5; members 1 and 3 see the project too, 1 owns it.
 *
 * spec: brief/client-app.md#источники-файлов
 * spec: brief/connections.md#чтение-git-на-машине
 */
final class MachineSourcesTest extends AsyncTestCase {
    private const ALL = ['explore', 'git'];
    private MachineHub $hub;
    private InMemoryMachineRepository $machines;
    private InMemoryCommandAuditRepository $audit;
    private FileExplorer $explorer;
    private SourceGit $git;
    private MachineExplorer $onMachine;
    private int $id;
    /** @var list<array{string, array<array-key, mixed>}> what the machine was asked */
    private array $asked = [];
    /** @var array<string, mixed> what it answers, by the method; a RpcError is thrown */
    private array $answers = [];
    private string $bytes = '';

    protected function setUp(): void {
        parent::setUp();
        $this->hub = new MachineHub();
        $this->machines = new InMemoryMachineRepository();
        $this->audit = new InMemoryCommandAuditRepository();
        $this->id = $this->machines->add(2, null, 'desk', Machine::TYPE_MACHINE, 'SHA256:' . str_repeat('a', 64), 'k', ['os' => 'linux', 'arch' => 'amd64', 'host' => 'desk', 'user' => 'u'], Machine::ACTIVE, '42', null)->id;
        $this->machines->seen($this->id, 'mercurius-connect 0.10.0', ['os' => 'linux', 'arch' => 'amd64', 'host' => 'desk', 'user' => 'u'], self::ALL, '/home/u', [5 => '/home/u/web']);
        $this->explorer = new FileExplorer(
            new FakeSandbox(),
            static fn(Member $m, string $context): bool => $context === 'project:5' || $context === 'member:' . $m->id || $m->id === 1,
            static fn(Member $m, string $context): bool => $m->id === 1,
            static fn(string $context): ?array => null,
            new NullLogger(),
        );
        $this->onMachine = new MachineExplorer($this->machines, $this->hub, new MachineFiles($this->hub, new NullLogger()), $this->audit, new NullLogger());
        $this->explorer->useMachines($this->onMachine);
        $this->git = new SourceGit($this->explorer, new FolderGit(new FakeSandbox()), static fn(): bool => true, new NullLogger());
    }

    private function online(): void {
        [$server, $device] = MemoryDeviceTransport::pair();
        $session = new Session($server, new LinkParams(), static fn() => null);
        $fake = new Session($device, new LinkParams(), function (string $method, mixed $params, Session $s): mixed {
            self::assertIsArray($params);
            /** @var mixed $number */
            $number = $params['stream'] ?? null;
            unset($params['stream']);
            $this->asked[] = [$method, $params];
            $stream = is_int($number) ? $s->openStream($number) : null;
            /** @var mixed $answer */
            $answer = $this->answers[$method] ?? new RpcError('no such file', -32010);
            if ($answer instanceof RpcError) {
                $stream?->reset('refused');
                throw $answer;
            }
            if ($stream !== null) {
                $bytes = $this->bytes;
                async(static function () use ($stream, $bytes): void {
                    delay(0.01);
                    if ($bytes !== '') {
                        $stream->write($bytes);
                    }
                    $stream->closeWrite();
                })->ignore();
            }
            return $answer;
        });
        async($session->run(...))->ignore();
        async($fake->run(...))->ignore();
        $this->hub->attach($this->id, $session);
    }

    /** @param positive-int $id */
    private static function member(int $id): Member {
        return new Member($id, MemberType::Human, Role::user(), null);
    }

    /** @return list<array{string, array<array-key, mixed>}> the last thing the machine was asked */
    private function wasAsked(): array {
        return array_slice($this->asked, -1);
    }

    /** @return list<array{string, array<array-key, mixed>}> */
    private function askedSince(int $before): array {
        return array_slice($this->asked, $before);
    }

    private function refusal(callable $call): string {
        try {
            $call();
        } catch (AppChatError $e) {
            return $e->reason;
        }
        self::fail('No refusal');
    }

    private function source(string $context = 'project:5'): string {
        return sprintf('machine:%d:%s', $this->id, $context);
    }

    public function testAMachineIsASourceOfItsOwnMemberOnly(): void {
        $row = ['id' => $this->source(), 'kind' => 'machine', 'online' => false, 'name' => 'desk', 'why' => 'offline'];
        self::assertSame([$row], $this->explorer->sources(self::member(2), 'project:5'));
        self::assertSame([$this->source('member:2')], array_column($this->explorer->sources(self::member(2), 'member:2'), 'id'));
        self::assertSame([], $this->explorer->sources(self::member(3), 'project:5'), 'another member of the project');
        self::assertSame([], $this->explorer->sources(self::member(1), 'member:2'), 'the agent owner');
        $this->online();
        self::assertSame(['id' => $this->source(), 'kind' => 'machine', 'online' => true, 'name' => 'desk'], $this->explorer->sources(self::member(2), 'project:5')[0]);

        $no = new NullCancellation();
        foreach ([[3, $this->source()], [1, $this->source()], [1, $this->source('member:2')], [2, 'machine:99:project:5'], [2, 'machine:x:project:5'], [2, $this->source('project:6')], [2, $this->source('member:3')]] as [$member, $source]) {
            self::assertSame('not_found', $this->refusal(fn() => $this->explorer->list(self::member($member), $source, [''], $no)), $member . ' ' . $source);
            self::assertSame('not_found', $this->refusal(fn() => $this->git->status(self::member($member), $source, '', $no)), $member . ' ' . $source);
            self::assertNull($this->explorer->open(self::member($member), $source, 'a', $no));
        }
        self::assertSame([], $this->asked);

        $this->machines->blockProject($this->id, 5, true);
        self::assertSame('not_found', $this->refusal(fn() => $this->explorer->list(self::member(2), $this->source(), [''], $no)), 'the project took the folder away');
    }

    /** spec: brief/connections.md#машина-участника-для-проекта */
    public function testTheFolderOfAProjectServesThoseWhoWriteThere(): void {
        $this->online();
        $no = new NullCancellation();
        $this->machines->seen($this->id, 'c', ['os' => '', 'arch' => '', 'host' => '', 'user' => ''], ['explore', 'git', 'git.act', 'explore.edit'], '/home/u', [5 => '/home/u/web']);
        $this->share([1, 2, 3]);
        self::assertSame([['id' => $this->source(), 'kind' => 'machine', 'online' => true, 'name' => 'desk', 'holder' => 'Ann']], $this->explorer->sources(self::member(3), 'project:5'));
        self::assertArrayNotHasKey('holder', $this->explorer->sources(self::member(2), 'project:5')[0], 'their own');
        self::assertSame([], $this->explorer->sources(self::member(3), 'member:3'));

        $this->answers['explore.list'] = ['folders' => [['state' => 'ready', 'count' => 0, 'items' => []]]];
        self::assertSame('ready', $this->explorer->list(self::member(3), $this->source(), [''], $no)[0]['state']);
        self::assertSame('/home/u/web', $this->wasAsked()[0][1]['dir'] ?? null);

        // places of secrets and the entries of MCP with their keys are the holder's only, by a ticket as well
        foreach (['.env', 'a/.ssh/id_rsa', '.mcp.json', 'a/.MCP.json'] as $path) {
            $this->answers['explore.about'] = ['real' => $path, 'size' => 3, 'modified' => 7, 'text' => true];
            self::assertSame('forbidden', $this->refusal(fn() => $this->explorer->about(self::member(3), $this->source(), $path, true, $no)), $path);
            self::assertSame('forbidden', $this->refusal(fn() => $this->explorer->about(self::member(3), $this->source(), 'link', true, $no)), $path);
            self::assertSame('forbidden', $this->refusal(fn() => $this->git->diff(self::member(3), $this->source(), '', $path, 'index', true, $no)), $path);
            $before = count($this->asked);
            self::assertNull($this->explorer->open(self::member(3), $this->source(), $path, $no), $path);
            self::assertCount($before, $this->asked);
        }

        $edits = new SourceEdits($this->explorer, new FakeSandbox(), static fn(Member $m): bool => $m->id !== 4, static fn() => null, new NullLogger());
        $this->answers['explore.write'] = $this->answers['explore.move'] = $this->answers['explore.drop'] = $this->answers['explore.folder'] = ['state' => 'done'];
        self::assertTrue($edits->may(self::member(3), $this->source(), 'project:5'));
        foreach (['src/a.txt', '.gitignore', 'src/.editorconfig'] as $path) {
            self::assertSame('done', $edits->write(self::member(3), $this->source(), $path, 'x', '', false, $no)['state'], $path);
        }
        // what starts by itself at the holder's
        $before = count($this->asked);
        foreach (['.mcp.json', '.mercurius/skills/a/SKILL.md', '.vscode/tasks.json', 'a/.husky/pre-commit', '.envrc', '.env', "a/\u{200b}.envrc", 'MCP~1.JSO', '.gitignore/a', '.GITIGNORE'] as $path) {
            self::assertSame('forbidden', $this->refusal(fn() => $edits->write(self::member(3), $this->source(), $path, 'x', '', true, $no)), $path);
            self::assertSame('forbidden', $this->refusal(fn() => $edits->folder(self::member(3), $this->source(), $path, $no)), $path);
            self::assertSame('forbidden', $this->refusal(fn() => $edits->drop(self::member(3), $this->source(), $path, true, true, $no)), $path);
            self::assertSame('forbidden', $this->refusal(fn() => $edits->move(self::member(3), $this->source(), $path, 'b', true, $no)), $path);
            self::assertSame('forbidden', $this->refusal(fn() => $edits->move(self::member(3), $this->source(), 'b', $path, true, $no)), $path);
        }
        self::assertCount($before, $this->asked);

        // git there goes by the name and the access of the holder
        $this->bytes = "rrepository\tabc1234\tmain\t\0";
        $this->answers['git.read'] = ['exit' => 0, 'size' => strlen($this->bytes)];
        self::assertFalse($this->git->repos(self::member(3), $this->source(), $no)['act']);
        $deeds = new SourceDeeds($this->explorer, $this->git, new FakeSandbox(), new Vault(new InMemorySecretRepository(), random_bytes(32)), null, new InMemoryGitPersonRepository(), static fn(): bool => true, static fn() => null, new NullLogger());
        $before = count($this->asked);
        self::assertSame('forbidden', $this->refusal(fn() => $deeds->index(self::member(3), $this->source(), '', true, null, true, $no)));
        self::assertSame('forbidden', $this->refusal(fn() => $deeds->remotes(self::member(3), $this->source(), '', $no)));
        self::assertSame('forbidden', $this->refusal(fn() => $this->explorer->act(self::member(3), $this->source(), 'push', [], 1.0, $no)));
        self::assertCount($before, $this->asked);

        // the right is asked again at every call
        $this->share([1, 2]);
        self::assertSame('not_found', $this->refusal(fn() => $edits->write(self::member(3), $this->source(), 'a', 'x', '', false, $no)));
        self::assertNull($this->explorer->open(self::member(3), $this->source(), 'a', $no));
    }

    /** spec: brief/client-app.md#права-обозревателя */
    public function testTheAgentOwnerLooksAtTheMachinesOfOthers(): void {
        $this->online();
        $no = new NullCancellation();
        $this->machines->seen($this->id, 'c', ['os' => '', 'arch' => '', 'host' => '', 'user' => ''], ['explore', 'git', 'git.act', 'explore.edit'], '/home/u', []);
        $this->share([1, 2]);
        $agentOwner = new Member(1, MemberType::Human, Role::of('admin'), null);
        $source = $this->source('global');
        self::assertSame([['id' => $source, 'kind' => 'machine', 'online' => true, 'name' => 'desk', 'holder' => 'Ann']], $this->explorer->sources($agentOwner, 'global'));
        $this->bytes = 'one';
        $this->answers['explore.read'] = ['size' => 3, 'sha256' => hash('sha256', 'one')];
        self::assertNotNull($this->explorer->open($agentOwner, $source, 'a.txt', $no));
        self::assertNull($this->explorer->open($agentOwner, $source, '.env', $no));

        $edits = new SourceEdits($this->explorer, new FakeSandbox(), static fn(): bool => true, static fn() => null, new NullLogger());
        self::assertFalse($edits->may($agentOwner, $source, 'global'));
        self::assertSame('forbidden', $this->refusal(fn() => $edits->write($agentOwner, $source, 'a.txt', 'x', '', false, $no)));
        self::assertSame('forbidden', $this->refusal(fn() => $this->explorer->edit($agentOwner, $source, 'write', ['path' => 'a.txt'], 1.0, $no)));
        // not the agent owner, whatever sees the context
        self::assertSame([], $this->explorer->sources(self::member(1), 'global'));
    }

    public function testTheHolderHearsOfTheFirstLookAndTheFirstEditOfADay(): void {
        $this->online();
        $no = new NullCancellation();
        $this->machines->seen($this->id, 'c', ['os' => '', 'arch' => '', 'host' => '', 'user' => ''], ['explore', 'explore.edit'], '/home/u', [5 => '/home/u/web']);
        $this->share([1, 2, 3]);
        /** @var \ArrayObject<int, string> $told */
        $told = new \ArrayObject();
        $this->onMachine->onVisit(static function (Machine $at, Member $m, bool $edit) use ($told): void {
            $told->append($at->name . ' ' . $m->id . ($edit ? ' edit' : ' read'));
        });
        $this->bytes = 'one';
        $this->answers['explore.read'] = ['size' => 3, 'sha256' => hash('sha256', 'one')];
        $this->answers['explore.write'] = ['state' => 'done'];
        $edits = new SourceEdits($this->explorer, new FakeSandbox(), static fn(): bool => true, static fn() => null, new NullLogger());
        foreach ([2, 3, 3, 1] as $member) {
            self::assertNotNull($this->explorer->open(self::member($member), $this->source(), 'a', $no));
            $edits->write(self::member($member), $this->source(), 'a', 'x', '', false, $no);
        }
        delay(0.01);
        self::assertSame(['desk 3 read', 'desk 3 edit', 'desk 1 read', 'desk 1 edit'], $told->getArrayCopy());
    }

    /** @param list<int> $writers of project 5 */
    private function share(array $writers): void {
        $this->onMachine->useShares(new \OpenCCK\App\Machine\MachineShares($this->machines, static fn(int $member, int $project): bool => $project === 5 && in_array($member, $writers, true)), static fn(int $id): string => 'Ann');
    }

    public function testAMachineThatDoesNotAnswerSaysWhy(): void {
        $no = new NullCancellation();
        self::assertSame('machine', $this->refusal(fn() => $this->explorer->list(self::member(2), $this->source(), [''], $no)));
        $this->online();
        $this->answers['explore.list'] = new RpcError('paused', -32010);
        self::assertSame('folder', $this->refusal(fn() => $this->explorer->list(self::member(2), $this->source(), [''], $no)));
        self::assertSame('file', $this->refusal(fn() => $this->explorer->about(self::member(2), $this->source(), 'a', false, $no)));
        $this->machines->seen($this->id, 'mercurius-connect 0.9.0', ['os' => '', 'arch' => '', 'host' => '', 'user' => ''], ['files'], '/home/u', []);
        self::assertSame('old', $this->explorer->sources(self::member(2), 'member:2')[0]['why'] ?? null);
    }

    public function testFoldersAndNamesOfAMachine(): void {
        $this->online();
        $e = static fn(string $name, string $kind = 'file'): array => ['name' => $name, 'kind' => $kind, 'size' => 3, 'modified' => 7, 'repo' => true];
        $this->answers['explore.list'] = ['folders' => [
            ['state' => 'ready', 'repo' => true, 'count' => 9, 'items' => [$e('src', 'folder'), $e('.env'), $e('../x'), $e('a/b'), $e("a\nb"), $e(''), $e('odd', 'pipe'), 7]],
            ['state' => 'failed', 'items' => []],
        ]];

        $got = $this->explorer->list(self::member(2), $this->source(), ['', 'none', 'late'], new NullCancellation());

        self::assertSame([['explore.list', ['dir' => '/home/u/web', 'paths' => ['', 'none', 'late']]]], $this->asked);
        self::assertSame([
            ['path' => '', 'state' => 'ready', 'repo' => true, 'more' => 6, 'items' => [
                ['name' => 'src', 'kind' => 'folder', 'size' => 3, 'modified' => 7, 'repo' => true],
                ['name' => '.env', 'kind' => 'file', 'size' => 3, 'modified' => 7, 'secret' => true],
                ['name' => 'odd', 'kind' => 'file', 'size' => 3, 'modified' => 7],
            ]],
            ['path' => 'none', 'state' => 'failed'],
            ['path' => 'late', 'state' => 'later'],
        ], $got);

        $this->answers['explore.find'] = ['items' => [['path' => 'src/a', 'kind' => 'file'], ['path' => '/etc', 'kind' => 'file']], 'more' => true];
        self::assertSame(['items' => [['path' => 'src/a', 'kind' => 'file']], 'more' => true], $this->explorer->find(self::member(2), $this->source('member:2'), 'a', new NullCancellation()));
        self::assertContains(['explore.find', ['dir' => '/home/u', 'query' => 'a']], $this->asked);
        self::assertSame([], $this->audit->records, 'names are no content');
    }

    public function testTheContentOfAFileComesByItsRealPathAndIsJournalled(): void {
        $this->online();
        $no = new NullCancellation();
        $this->bytes = 'one';
        $this->answers['explore.about'] = ['real' => 'src/a.txt', 'size' => 3, 'modified' => 7, 'text' => true];
        $this->answers['explore.read'] = ['size' => 3, 'sha256' => hash('sha256', 'one')];

        self::assertSame(['path' => 'link', 'size' => 3, 'modified' => 7, 'kind' => 'text', 'secret' => false, 'consent' => false, 'file' => 'src/a.txt'], $this->explorer->about(self::member(2), $this->source(), 'link', false, $no));
        $opened = $this->explorer->open(self::member(2), $this->source(), 'src/a.txt', $no);
        self::assertNotNull($opened);
        self::assertSame(['one', 3, 'a.txt'], [buffer($opened[0]), $opened[1], $opened[2]]);
        self::assertSame(['dir' => '/home/u/web', 'path' => 'src/a.txt', 'max' => MachineExplorer::FILE_MAX], $this->asked[1][1]);
        self::assertSame([['start', 'machine:' . $this->id, 'explorer read /home/u/web/src/a.txt'], ['done', 'machine:' . $this->id, 'explorer read /home/u/web/src/a.txt']], array_map(static fn(array $r): array => [$r['event'], $r['server'], $r['command']], $this->audit->records));

        // a path the machine makes up is no path
        foreach (['../../etc/passwd', '/etc/passwd', '', 7] as $real) {
            $this->answers['explore.about'] = ['real' => $real, 'size' => 3, 'modified' => 7, 'text' => true];
            self::assertSame('folder', $this->refusal(fn() => $this->explorer->about(self::member(2), $this->source(), 'link', false, $no)));
        }
    }

    public function testAPlaceOfSecretsWaitsForTheHolderOfTheMachine(): void {
        $this->online();
        $no = new NullCancellation();
        $this->answers['explore.about'] = ['real' => '.ssh/id_rsa', 'size' => 3, 'modified' => 7, 'text' => true];
        $waits = $this->explorer->about(self::member(2), $this->source(), 'key', false, $no);
        self::assertSame([true, null], [$waits['consent'], $waits['file']]);
        self::assertSame('.ssh/id_rsa', $this->explorer->about(self::member(2), $this->source(), 'key', true, $no)['file']);

        // the folder itself lies in such a place
        $this->machines->seen($this->id, 'c', ['os' => '', 'arch' => '', 'host' => '', 'user' => ''], self::ALL, '/home/u/.ssh', [5 => '/home/u/web']);
        $this->answers['explore.about'] = ['real' => 'id_new', 'size' => 3, 'modified' => 7, 'text' => true];
        self::assertTrue($this->explorer->about(self::member(2), $this->source('member:2'), 'id_new', false, $no)['consent']);
        self::assertSame(['path' => 'id_new', 'base' => 'index', 'consent' => true], $this->git->diff(self::member(2), $this->source('member:2'), '', 'id_new', 'index', false, $no));
    }

    public function testGitOfAMachine(): void {
        $this->online();
        $no = new NullCancellation();
        $hash = str_repeat('a', 40);
        $answer = function (string $out, int $exit = 0): void {
            $this->bytes = $out;
            $this->answers['git.read'] = ['exit' => $exit, 'size' => strlen($out)];
        };
        $answer("rrepository\tabc1234\tmain\t\0");
        self::assertSame(['items' => [['path' => '', 'kind' => 'repository', 'branch' => 'main', 'head' => 'abc1234']], 'off' => false, 'make' => false, 'act' => false, 'branches' => false], $this->git->repos(self::member(2), $this->source(), $no));
        $answer("\0# branch.head main\0? new\0end0\0");
        self::assertSame([['path' => 'new', 'index' => null, 'work' => 'untracked']], $this->git->status(self::member(2), $this->source(), '', $no)['items']);
        self::assertSame([], $this->audit->records);
        $answer("diff --git a/a b/a\n--- a/a\n+++ b/a\n@@ -1 +1 @@\n-1\n+2\n");
        self::assertSame("@@ -1 +1 @@\n-1\n+2\n", $this->git->diff(self::member(2), $this->source(), 'web', 'a', 'parent', false, $no, $hash)['patch'] ?? null);
        self::assertSame(['dir' => '/home/u/web', 'op' => 'diff', 'repo' => 'web', 'path' => 'a', 'base' => 'parent', 'revision' => $hash, 'from' => ''], $this->asked[2][1]);
        self::assertSame('explorer git diff /home/u/web/web/a', $this->audit->records[0]['command'] ?? null);
        $answer('', 4);
        self::assertSame('file', $this->refusal(fn() => $this->git->file(self::member(2), $this->source(), '', 'a', 'HEAD', false, $no)));
        // the size named and the bytes must agree
        $this->bytes = 'more than said';
        $this->answers['git.read'] = ['exit' => 0, 'size' => 3];
        self::assertSame('folder', $this->refusal(fn() => $this->git->status(self::member(2), $this->source(), '', $no)));

        self::assertSame('forbidden', $this->refusal(fn() => $this->git->create(self::member(2), $this->source(), $no)));
        self::assertSame('forbidden', $this->refusal(fn() => $this->git->drop(self::member(2), $this->source(), true, $no)));

        $this->machines->seen($this->id, 'c', ['os' => '', 'arch' => '', 'host' => '', 'user' => ''], ['explore'], '/home/u', [5 => '/home/u/web']);
        self::assertSame([], $this->git->repos(self::member(2), $this->source(), $no)['items'], 'no git on the machine');
    }

    /** spec: brief/connections.md#чтение-git-на-машине */
    public function testBranchesAndAuthorsOnAMachine(): void {
        $this->online();
        $no = new NullCancellation();
        [$a, $b] = [str_repeat('a', 40), str_repeat('b', 40)];
        $questions = [
            fn(): array => $this->git->branches(self::member(2), $this->source(), '', $no), fn(): array => $this->git->compare(self::member(2), $this->source(), '', $a, $b, $no),
            fn(): array => $this->git->blame(self::member(2), $this->source(), '', 'a.txt', false, $no), fn(): array => $this->git->diff(self::member(2), $this->source(), '', 'a.txt', $a, false, $no, $b),
            fn(): array => $this->git->log(self::member(2), $this->source(), '', ['all' => true], $no), fn(): array => $this->git->log(self::member(2), $this->source(), '', ['without' => $a], $no),
        ];
        foreach ($questions as $ask) {
            self::assertContains($this->refusal($ask), ['folder', 'file']);
        }
        self::assertSame([], $this->asked, 'an older client is not asked what it would take for something else');

        $this->machines->seen($this->id, 'c', ['os' => '', 'arch' => '', 'host' => '', 'user' => ''], ['explore', 'git', 'git.branches'], '/home/u', [5 => '/home/u/web']);
        $this->bytes = "$a 1 1 1\nauthor Ann\nend0\n";
        $this->answers['git.read'] = ['exit' => 0, 'size' => strlen($this->bytes)];
        self::assertSame([[1, 1, 0]], $questions[2]()['lines']);
        self::assertSame([['dir' => '/home/u/web', 'op' => 'blame', 'repo' => '', 'path' => 'a.txt']], array_column($this->asked, 1));
        self::assertSame('explorer git blame /home/u/web/a.txt', $this->audit->records[0]['command'] ?? null);
        $this->bytes = "from$b\0end0\0";
        $this->answers['git.read'] = ['exit' => 0, 'size' => strlen($this->bytes)];
        $questions[5]();
        self::assertSame($a, $this->asked[1][1]['without'] ?? null);
    }

    /** spec: brief/connections.md#действия-git-на-машине */
    public function testDeedsOfGitOnAMachine(): void {
        $this->online();
        $no = new NullCancellation();
        $vault = new Vault(new InMemorySecretRepository(), random_bytes(32));
        $people = new InMemoryGitPersonRepository();
        /** @var \ArrayObject<int, string> $changed */
        $changed = new \ArrayObject();
        $deeds = new SourceDeeds($this->explorer, $this->git, new FakeSandbox(), $vault, null, $people, static fn(): bool => true, static function (string $source, string $context) use ($changed): void {
            $changed->append($context);
        }, new NullLogger());
        $head = str_repeat('a', 40);
        $commit = fn(): array => $deeds->commit(self::member(2), $this->source(), 'web', 'fix: one', $head, 'main', $head . str_repeat('b', 24), true, $no);

        self::assertSame('forbidden', $this->refusal($commit), 'a client that does no deeds');
        self::assertSame([], $this->asked);
        $changed->exchangeArray([]);

        $this->machines->seen($this->id, 'c', ['os' => '', 'arch' => '', 'host' => '', 'user' => ''], ['explore', 'git', 'git.act'], '/home/u', [5 => '/home/u/web']);
        $this->bytes = "rrepository\tabc1234\tmain\t\0";
        $this->answers['git.read'] = ['exit' => 0, 'size' => strlen($this->bytes)];
        self::assertTrue($this->git->repos(self::member(2), $this->source(), $no)['act']);
        $before = count($this->asked);

        $this->answers['git.act'] = ['exit' => 0, 'out' => ''];
        self::assertSame(['state' => 'done', 'text' => ''], $commit());
        self::assertSame([['git.act', ['dir' => '/home/u/web', 'op' => 'commit', 'repo' => 'web', 'message' => 'fix: one', 'head' => $head, 'branch' => 'main', 'staged' => $head . str_repeat('b', 24)]]], array_slice($this->asked, $before));
        self::assertStringStartsWith('explorer git commit /home/u/web/web', $this->audit->records[0]['command'] ?? '');
        self::assertSame(['project:5'], $changed->getArrayCopy());

        // the name of the member goes along for a machine that has none
        $deeds->setAuthor(self::member(2), 'Ann', 'ann@example.org');
        $this->answers['git.act'] = ['exit' => 11, 'out' => ''];
        self::assertSame('author', $commit()['state']);
        [$last] = array_slice($this->asked, -1);
        self::assertSame(['Ann', 'ann@example.org'], [$last[1]['author'] ?? null, $last[1]['mail'] ?? null]);

        self::assertSame('forbidden', $this->refusal(fn() => $deeds->commit(self::member(2), $this->source(), '', 'x', $head, 'main', $head . str_repeat('b', 24), false, $no)));
        self::assertSame('not_found', $this->refusal(fn() => $deeds->commit(self::member(3), $this->source(), '', 'x', $head, 'main', $head . str_repeat('b', 24), true, $no)), 'another member of the project');
        // a machine that answers in another way did nothing we may believe in
        $this->answers['git.act'] = ['exit' => 'fine'];
        self::assertSame('folder', $this->refusal($commit));
        $this->audit->broken = true;
        $before = count($this->asked);
        self::assertNotSame('', $this->refusal($commit));
        self::assertCount($before, $this->asked, 'without the journal nothing is done');
    }

    /** spec: brief/connections.md#правка-и-слежение-на-машине */
    public function testFilesOfAMachineAreEdited(): void {
        $this->online();
        $no = new NullCancellation();
        /** @var \ArrayObject<int, string> $changed */
        $changed = new \ArrayObject();
        $edits = new SourceEdits($this->explorer, new FakeSandbox(), static fn(): bool => false, static function (string $source, string $context) use ($changed): void {
            $changed->append($source);
        }, new NullLogger());
        $write = fn(int $member = 2): array => $edits->write(self::member(max(1, $member)), $this->source(), 'src/a.txt', "private\n", '', false, $no);

        self::assertFalse($edits->may(self::member(2), $this->source(), 'project:5'));
        self::assertSame('forbidden', $this->refusal($write), 'a client that edits nothing');
        self::assertSame([], $this->asked);
        $this->machines->seen($this->id, 'c', ['os' => '', 'arch' => '', 'host' => '', 'user' => ''], ['explore', 'git', 'explore.edit', 'explore.watch'], '/home/u', [5 => '/home/u/web']);
        self::assertTrue($edits->may(self::member(2), $this->source(), 'project:5'), 'whose the machine is, whatever the right in the project');

        $this->answers['explore.write'] = ['state' => 'done'];
        self::assertSame(['state' => 'done', 'sha256' => hash('sha256', "private\n")], $write());
        self::assertSame([['explore.write', ['dir' => '/home/u/web', 'path' => 'src/a.txt', 'text' => base64_encode("private\n"), 'sha256' => '']]], $this->wasAsked());
        self::assertSame('explorer write /home/u/web/src/a.txt', $this->audit->records[0]['command'] ?? '');
        self::assertSame([$this->source()], $changed->getArrayCopy());

        $long = str_repeat("line\n", 200_000);
        $much = fn(): array => $edits->write(self::member(2), $this->source(), 'big.txt', $long, '', false, $no);
        self::assertSame(['state' => 'large'], $much(), 'an old client takes no parts');
        $this->machines->seen($this->id, 'c', ['os' => '', 'arch' => '', 'host' => '', 'user' => ''], ['explore', 'git', 'explore.edit', 'explore.parts', 'explore.watch'], '/home/u', [5 => '/home/u/web']);
        $before = count($this->asked);
        $this->answers['explore.part'] = ['ok' => true];
        self::assertSame(['state' => 'done', 'sha256' => hash('sha256', $long)], $much());
        $sent = '';
        $ids = [];
        $methods = [];
        foreach ($this->askedSince($before) as $n => [$method, $what]) {
            $methods[] = $method;
            $id = $what['id'] ?? $what['parts'] ?? null;
            self::assertIsString($id);
            $ids[$id] = true;
            if ($method === 'explore.part') {
                self::assertSame($n, $what['n'] ?? null);
                $text = $what['text'] ?? null;
                self::assertIsString($text);
                $sent .= (string) base64_decode($text, true);
            } else {
                self::assertSame(['/home/u/web', 'big.txt', ''], [$what['dir'] ?? null, $what['path'] ?? null, $what['sha256'] ?? null]);
            }
        }
        self::assertSame(['explore.part', 'explore.part', 'explore.part', 'explore.write'], $methods);
        self::assertCount(1, $ids);
        self::assertSame($long, $sent);

        self::assertSame('not_found', $this->refusal(static fn() => $write(3)));
        self::assertSame('not_found', $this->refusal(static fn() => $write(1)));
        self::assertSame(['state' => 'asks'], $edits->write(self::member(2), $this->source(), '.ssh/config', 'x', '', false, $no));
        $this->answers['explore.write'] = ['state' => 'rm -rf'];
        self::assertSame('folder', $this->refusal($write), 'a state nobody knows');
        $this->answers['explore.drop'] = ['state' => 'unkept'];
        self::assertSame(['state' => 'unkept'], $edits->drop(self::member(2), $this->source(), 'a', true, true, $no));
        $this->audit->broken = true;
        $before = count($this->asked);
        self::assertNotSame('', $this->refusal($write));
        self::assertCount($before, $this->asked, 'without the journal nothing is done');
    }

    /** spec: brief/connections.md#правка-и-слежение-на-машине */
    public function testFoldersOfAllDevicesAreWatchedTogether(): void {
        $this->online();
        $no = new NullCancellation();
        self::assertSame(0, $this->explorer->watch(self::member(2), $this->source(), 1, [''], $no), 'a client that does not know how');
        $this->machines->seen($this->id, 'c', ['os' => '', 'arch' => '', 'host' => '', 'user' => ''], ['explore', 'explore.watch'], '/home/u', [5 => '/home/u/web']);
        $this->answers['explore.watch'] = ['for' => 90];
        /** @var \ArrayObject<int, int> $told */
        $told = new \ArrayObject();
        $this->onMachine->onWatched(static function (int $id) use ($told): void {
            $told->append($id);
        });
        $machine = $this->machines->byId($this->id);
        self::assertNotNull($machine);
        [$server] = MemoryDeviceTransport::pair();
        $session = new Session($server, new LinkParams(), static fn() => null);
        $handler = $this->onMachine->handler($machine, static fn(string $method): string => 'next ' . $method);
        self::assertSame('next skills.changed', $handler('skills.changed', null, $session));
        $handler('explore.changed', ['dir' => '/home/u/web'], $session);
        delay(0.4);
        self::assertCount(0, $told, 'nobody watches');

        self::assertSame(90, $this->explorer->watch(self::member(2), $this->source(), 1, ['', 'src'], $no));
        $this->explorer->watch(self::member(2), $this->source(), 2, ['src', 'docs'], $no);
        $last = $this->wasAsked()[0] ?? null;
        self::assertSame(['explore.watch', ['dir' => '/home/u/web', 'paths' => ['src', 'docs', ''], 'for' => 90]], $last);
        for ($i = 0; $i < 5; $i++) {
            $handler('explore.changed', ['dir' => '/home/u/web'], $session);
        }
        delay(0.4);
        self::assertSame([$this->id], $told->getArrayCopy(), 'one word for many');

        $this->explorer->watch(self::member(2), $this->source(), 2, [], $no);
        $last = $this->wasAsked()[0] ?? null;
        self::assertSame(['', 'src'], $last[1]['paths'] ?? null);
        self::assertSame('path', $this->refusal(fn() => $this->explorer->watch(self::member(2), $this->source(), 2, ['../x'], $no)));
        self::assertSame('not_found', $this->refusal(fn() => $this->explorer->watch(self::member(3), $this->source(), 3, [''], $no)));
    }

    public function testWithoutTheJournalNothingIsRead(): void {
        $this->online();
        $this->audit->broken = true;
        $this->bytes = 'one';
        $this->answers['explore.read'] = ['size' => 3, 'sha256' => hash('sha256', 'one')];
        self::assertNull($this->explorer->open(self::member(2), $this->source(), 'a', new NullCancellation()));
        self::assertSame([], $this->asked);
    }
}
