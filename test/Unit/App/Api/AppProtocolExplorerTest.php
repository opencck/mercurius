<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Device\MethodNotFound;
use Mercurius\Device\RpcError;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use OpenCCK\App\Api\AppChats;
use OpenCCK\App\Api\AppFiles;
use OpenCCK\App\Api\AppFileTickets;
use OpenCCK\App\Api\AppHistory;
use OpenCCK\App\Api\AppProtocol;
use OpenCCK\App\Api\FileExplorer;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\FakeSandbox;
use OpenCCK\Test\Support\InMemoryAppChatRepository;
use OpenCCK\Test\Support\InMemoryAppMessageRepository;
use OpenCCK\Test\Support\InMemoryGroupRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use Psr\Log\NullLogger;

/** spec: brief/client-app.md#протокол-обозревателя */
final class AppProtocolExplorerTest extends AsyncTestCase {
    private const SOURCE = 'sandbox:member:7';
    private FakeSandbox $sandbox;
    private AppFileTickets $tickets;
    private Member $me;

    protected function setUp(): void {
        parent::setUp();
        $this->sandbox = new FakeSandbox();
        $this->tickets = new AppFileTickets();
        $this->me = new Member(7, MemberType::Human, Role::user(), 'Vera');
    }

    private function protocol(bool $explorer = true, bool $git = false): AppProtocol {
        $chats = new AppChats(new InMemoryAppChatRepository(), new InMemoryProjectRepository(), new InMemoryGroupRepository(), new InMemoryMemberRepository(), new NullLogger());
        $protocol = new AppProtocol($chats, new AppHistory(new InMemoryAppMessageRepository(), 'Mercurius'), new WebsocketMessenger(), static fn(IncomingMessage $m): bool => true, new NullLogger(), files: new AppFiles(), tickets: $this->tickets);
        if ($explorer) {
            $own = static fn(Member $m, string $context): bool => $context === 'member:' . $m->id;
            $protocol->useExplorer(new FileExplorer($this->sandbox, $own, $own, static fn(string $context): array => [7, new SandboxLimits(100, 10, 5, 1000, 1)], new NullLogger()));
        }
        if ($git) {
            $own = static fn(Member $m, string $context): bool => $context === 'member:' . $m->id;
            $explorer = new FileExplorer($this->sandbox, $own, $own, static fn(string $context): array => [7, new SandboxLimits(100, 10, 5, 1000, 1)], new NullLogger());
            $protocol->useGit(new \OpenCCK\App\Api\SourceGit($explorer, new \OpenCCK\App\Agent\Sandbox\FolderGit($this->sandbox), $own, new NullLogger()));
        }
        return $protocol;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function ask(AppProtocol $protocol, string $method, array $params): array {
        $result = $protocol->call($this->me, 1, $method, $params);
        self::assertIsArray($result);
        /** @var array<string, mixed> $result */
        return $result;
    }

    /** @param array<string, mixed> $params */
    private function refusal(AppProtocol $protocol, string $method, array $params): int {
        try {
            $protocol->call($this->me, 1, $method, $params);
        } catch (RpcError $e) {
            return $e->getCode();
        }
        self::fail('No refusal');
    }

    public function testTheFeatureIsNamedOnlyWhenServed(): void {
        self::assertContains('explorer', (array) $this->ask($this->protocol(), 'app.hello', [])['features']);
        self::assertNotContains('explorer', (array) $this->ask($this->protocol(false), 'app.hello', [])['features']);
        $this->expectException(MethodNotFound::class);
        $this->protocol(false)->call($this->me, 1, 'explorer.sources', ['context' => 'member:7']);
    }

    /** spec: brief/client-app.md#чтение-git-в-песочнице */
    public function testGitOfASourceIsAsked(): void {
        self::assertNotContains('explorer.git', (array) $this->ask($this->protocol(), 'app.hello', [])['features']);
        $protocol = $this->protocol(git: true);
        self::assertContains('explorer.git', (array) $this->ask($protocol, 'app.hello', [])['features']);
        $this->sandbox->seen = [
            ['exitCode' => 0, 'out' => "rrepository\tabc\tmain\t\0", 'cut' => false, 'timedOut' => false],
            ['exitCode' => 0, 'out' => "\0? a\0end0\0", 'cut' => false, 'timedOut' => false],
            ['exitCode' => 0, 'out' => '', 'cut' => false, 'timedOut' => false],
            ['exitCode' => 0, 'out' => "2\na\n", 'cut' => false, 'timedOut' => false],
        ];

        self::assertSame([['path' => '', 'kind' => 'repository', 'branch' => 'main', 'head' => 'abc']], $this->ask($protocol, 'git.repos', ['source' => self::SOURCE])['items']);
        self::assertSame([['path' => 'a', 'index' => null, 'work' => 'untracked']], $this->ask($protocol, 'git.status', ['source' => self::SOURCE, 'repo' => ''])['items']);
        self::assertSame('same', $this->ask($protocol, 'git.diff', ['source' => self::SOURCE, 'repo' => '', 'path' => 'a', 'base' => 'index'])['state']);
        self::assertSame("a\n", $this->ask($protocol, 'git.file', ['source' => self::SOURCE, 'repo' => '', 'path' => 'a', 'revision' => 'HEAD'])['text']);
        self::assertSame(-32602, $this->refusal($protocol, 'git.diff', ['source' => self::SOURCE, 'repo' => '', 'path' => 'a', 'base' => 'main']));
        self::assertSame(-32004, $this->refusal($protocol, 'git.repos', ['source' => 'sandbox:member:8']));
        self::assertSame('not_here', $this->ask($protocol, 'git.create', ['source' => self::SOURCE])['state'], 'only in the folder of a project');
    }

    /** spec: brief/client-app.md#действия-git-и-удалённые-репозитории */
    public function testDeedsOfGitAreAsked(): void {
        $protocol = $this->protocol(git: true);
        self::assertNotContains('explorer.act', (array) $this->ask($protocol, 'app.hello', [])['features']);
        $own = static fn(Member $m, string $context): bool => $context === 'member:' . $m->id;
        $explorer = new FileExplorer($this->sandbox, $own, $own, static fn(string $context): array => [7, new SandboxLimits(100, 10, 5, 1000, 1)], new NullLogger());
        $git = new \OpenCCK\App\Api\SourceGit($explorer, new \OpenCCK\App\Agent\Sandbox\FolderGit($this->sandbox), $own, new NullLogger());
        $vault = new \OpenCCK\App\Vault\Vault(new \OpenCCK\Test\Support\InMemorySecretRepository(), random_bytes(32));
        $protocol->useDeeds(new \OpenCCK\App\Api\SourceDeeds($explorer, $git, $this->sandbox, $vault, null, new \OpenCCK\Test\Support\InMemoryGitPersonRepository(), $own, static function (): void {}, new NullLogger()));
        self::assertContains('explorer.act', (array) $this->ask($protocol, 'app.hello', [])['features']);
        $act = ['source' => self::SOURCE, 'repo' => ''];

        self::assertSame(['name' => '', 'mail' => ''], $this->ask($protocol, 'git.author', []));
        self::assertSame('author', $this->ask($protocol, 'git.act', $act + ['op' => 'commit', 'message' => 'one', 'head' => '', 'branch' => 'main', 'staged' => str_repeat('a', 64), 'agreed' => true])['state']);
        self::assertSame(['name' => 'Ann', 'mail' => 'ann@example.org'], $this->ask($protocol, 'git.author', ['name' => 'Ann', 'mail' => 'ann@example.org']));
        self::assertSame('done', $this->ask($protocol, 'git.act', $act + ['op' => 'commit', 'message' => 'one', 'head' => '', 'branch' => 'main', 'staged' => str_repeat('a', 64), 'agreed' => true])['state']);
        self::assertSame(['secrets' => [], 'keys' => []], $this->ask($protocol, 'git.act', ['source' => self::SOURCE, 'op' => 'accesses']));

        self::assertSame(-32602, $this->refusal($protocol, 'git.act', $act + ['op' => 'reset']));
        self::assertSame(-32602, $this->refusal($protocol, 'git.act', $act + ['op' => 'stage', 'paths' => []]));
        self::assertSame(-32602, $this->refusal($protocol, 'git.act', $act + ['op' => 'stage', 'paths' => ['a', 5]]));
        self::assertSame(-32004, $this->refusal($protocol, 'git.act', ['source' => 'sandbox:member:8', 'repo' => '', 'op' => 'stage']));
        foreach ([['op' => 'commit', 'message' => 'one', 'head' => '', 'branch' => 'main', 'staged' => str_repeat('a', 64)], ['op' => 'restore', 'paths' => ['a']], ['op' => 'remote.drop', 'name' => 'origin'], ['op' => 'push', 'name' => 'origin', 'url' => 'https://git.test/r.git', 'branch' => 'main', 'head' => str_repeat('a', 40)]] as $unasked) {
            self::assertLessThan(0, $this->refusal($protocol, 'git.act', $act + $unasked), $unasked['op'] . ' without a consent');
        }
    }

    /** spec: brief/client-app.md#правка-файлов */
    public function testEditsAreAsked(): void {
        $protocol = $this->protocol();
        self::assertNotContains('explorer.edit', (array) $this->ask($protocol, 'app.hello', [])['features']);
        self::assertSame([false], array_column((array) $this->ask($protocol, 'explorer.sources', ['context' => 'member:7'])['items'], 'edit'));
        $own = static fn(Member $m, string $context): bool => $context === 'member:' . $m->id;
        $explorer = new FileExplorer($this->sandbox, $own, $own, static fn(string $context): array => [7, new SandboxLimits(100, 10, 5, 1000, 1)], new NullLogger());
        $protocol->useEdits(new \OpenCCK\App\Api\SourceEdits($explorer, $this->sandbox, $own, static function (): void {}, new NullLogger()));
        self::assertContains('explorer.edit', (array) $this->ask($protocol, 'app.hello', [])['features']);
        self::assertSame([true], array_column((array) $this->ask($protocol, 'explorer.sources', ['context' => 'member:7'])['items'], 'edit'));

        $file = ['source' => self::SOURCE, 'path' => 'a'];
        self::assertSame(['state' => 'done', 'sha256' => hash('sha256', '')], $this->ask($protocol, 'explorer.write', $file + ['text' => '', 'sha256' => str_repeat('a', 64)]));
        self::assertSame('done', $this->ask($protocol, 'explorer.make', $file + ['kind' => 'file'])['state']);
        self::assertSame(['state' => 'done'], $this->ask($protocol, 'explorer.make', $file + ['kind' => 'folder']));
        self::assertSame(['state' => 'done'], $this->ask($protocol, 'explorer.move', $file + ['to' => 'b']));
        self::assertSame(['state' => 'done'], $this->ask($protocol, 'explorer.drop', $file + ['agreed' => true]));
        self::assertSame(['for' => 0], $this->ask($protocol, 'explorer.watch', ['source' => self::SOURCE, 'paths' => ['']]), 'in the sandbox a change is told anyway');
        self::assertSame(-32602, $this->refusal($protocol, 'explorer.make', $file + ['kind' => 'link']));
        self::assertSame(-32602, $this->refusal($protocol, 'explorer.write', $file + ['text' => 'x']));
        self::assertSame(-32602, $this->refusal($protocol, 'explorer.write', ['path' => '.git/config', 'source' => self::SOURCE, 'text' => 'x', 'sha256' => '']));
        self::assertLessThan(0, $this->refusal($protocol, 'explorer.drop', $file), 'without a consent');
        self::assertSame(-32004, $this->refusal($protocol, 'explorer.move', ['source' => 'sandbox:member:8', 'path' => 'a', 'to' => 'b']));
    }

    /** spec: brief/client-app.md#протокол-обозревателя */
    public function testALongTextComesByParts(): void {
        $protocol = $this->protocol();
        self::assertNotContains('explorer.parts', (array) $this->ask($protocol, 'app.hello', [])['features']);
        $own = static fn(Member $m, string $context): bool => $context === 'member:' . $m->id;
        $explorer = new FileExplorer($this->sandbox, $own, $own, static fn(string $context): array => [7, new SandboxLimits(100, 10, 5, 1000, 1)], new NullLogger());
        $protocol->useEdits(new \OpenCCK\App\Api\SourceEdits($explorer, $this->sandbox, $own, static function (): void {}, new NullLogger()));
        self::assertContains('explorer.parts', (array) $this->ask($protocol, 'app.hello', [])['features']);
        $write = ['source' => self::SOURCE, 'path' => 'a', 'sha256' => '', 'parts' => 'one'];
        $part = str_repeat('a', \OpenCCK\App\Api\TextParts::PART_MAX);

        self::assertLessThan(0, $this->refusal($protocol, 'explorer.write', $write), 'nothing came');
        for ($i = 0; $i < 20; $i++) {
            self::assertSame(['ok' => true], $this->ask($protocol, 'explorer.part', ['id' => 'one', 'n' => $i, 'text' => $part]));
        }
        self::assertSame(['state' => 'done', 'sha256' => hash('sha256', str_repeat($part, 20))], $this->ask($protocol, 'explorer.write', $write));
        self::assertLessThan(0, $this->refusal($protocol, 'explorer.write', $write), 'a text is taken once');

        for ($i = 0; $i < 20; $i++) {
            $this->ask($protocol, 'explorer.part', ['id' => 'one', 'n' => $i, 'text' => $part]);
        }
        self::assertLessThan(0, $this->refusal($protocol, 'explorer.part', ['id' => 'one', 'n' => 20, 'text' => 'a']), 'past the longest text');
        self::assertLessThan(0, $this->refusal($protocol, 'explorer.write', $write));
        $this->ask($protocol, 'explorer.part', ['id' => 'one', 'n' => 0, 'text' => 'a']);
        self::assertLessThan(0, $this->refusal($protocol, 'explorer.part', ['id' => 'one', 'n' => 2, 'text' => 'c']), 'a part is missing');
        $this->ask($protocol, 'explorer.part', ['id' => 'one', 'n' => 0, 'text' => 'a']);
        self::assertLessThan(0, $this->refusal($protocol, 'explorer.write', ['parts' => 'two'] + $write), 'another text');
    }

    public function testPartsAreHeldForAFewDevicesAndNotForLong(): void {
        $now = 0.0;
        $parts = new \OpenCCK\App\Api\TextParts(static function () use (&$now): float {
            return $now;
        });
        for ($device = 1; $device <= \OpenCCK\App\Api\TextParts::HELD; $device++) {
            $parts->add($device, 'x', 0, 'a');
        }
        try {
            $parts->add(100, 'x', 0, 'a');
            self::fail('no room');
        } catch (\OpenCCK\App\Api\AppChatError $e) {
            self::assertSame('busy', $e->reason);
        }
        $parts->add(1, 'y', 0, 'b');
        $parts->add(1, 'y', 1, 'c');
        self::assertSame('bc', $parts->take(1, 'y'));
        $now = 61.0;
        $parts->add(100, 'x', 0, 'a');
        $this->expectException(\OpenCCK\App\Api\AppChatError::class);
        $parts->take(2, 'x');
    }

    public function testAFileIsReadByATicketOfItsSource(): void {
        $protocol = $this->protocol();
        $this->sandbox->seen = [['exitCode' => 0, 'out' => "src/a.php\0" . "5 7\n<?php", 'cut' => false, 'timedOut' => false]];

        $about = $this->ask($protocol, 'explorer.read', ['source' => self::SOURCE, 'path' => 'a.php']);

        self::assertArrayNotHasKey('file', $about);
        self::assertSame(['text', 5, false], [$about['kind'], $about['size'], $about['consent']]);
        self::assertIsString($about['url']);
        $entry = $this->tickets->take(basename($about['url']), AppFileTickets::SOURCE);
        self::assertSame([7, self::SOURCE, 'src/a.php'], [$entry['member'] ?? null, $entry['chat'] ?? null, $entry['file'] ?? null]);
    }

    public function testASecretGetsNoTicketWithoutTheWord(): void {
        $this->sandbox->seen = [['exitCode' => 0, 'out' => ".env\0" . "5 7\nKEY=1", 'cut' => false, 'timedOut' => false]];

        $about = $this->ask($this->protocol(), 'explorer.read', ['source' => self::SOURCE, 'path' => '.env']);

        self::assertSame([true, true, null, 'unknown'], [$about['secret'], $about['consent'], $about['url'], $about['kind']]);
        self::assertStringNotContainsString('KEY', (string) json_encode($about));
    }

    public function testWhatIsNotAskedRightIsRefused(): void {
        $protocol = $this->protocol();
        self::assertSame(-32602, $this->refusal($protocol, 'explorer.list', ['source' => self::SOURCE, 'paths' => 'a']));
        self::assertSame(-32602, $this->refusal($protocol, 'explorer.list', ['source' => self::SOURCE, 'paths' => ['a', 1]]));
        self::assertSame(-32602, $this->refusal($protocol, 'explorer.list', ['source' => self::SOURCE, 'paths' => ['../a']]));
        self::assertSame(-32004, $this->refusal($protocol, 'explorer.list', ['source' => 'sandbox:member:8', 'paths' => ['a']]));
        self::assertSame(-32004, $this->refusal($protocol, 'explorer.sources', ['context' => 'global']));
        self::assertSame(-32004, $this->refusal($protocol, 'explorer.read', ['source' => self::SOURCE, 'path' => 'none']));
    }

    public function testCallsAreBounded(): void {
        $protocol = $this->protocol();
        for ($i = 0; $i < AppProtocol::EXPLORER_PER_MINUTE; $i++) {
            $protocol->call($this->me, 1, 'explorer.sources', ['context' => 'member:7']);
        }
        self::assertSame(AppProtocol::LIMIT, $this->refusal($protocol, 'explorer.sources', ['context' => 'member:7']));
    }
}
