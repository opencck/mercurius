<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Machine;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Device\LinkParams;
use Mercurius\Device\Session;
use OpenCCK\App\Agent\GrantKeys;
use OpenCCK\App\Agent\Tool\Machines\MachineNetTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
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
use OpenCCK\Domain\Machine\DoorCredentials;
use OpenCCK\Test\Support\FakeSandbox;
use OpenCCK\Test\Support\InMemoryMachineNetRepository;
use OpenCCK\Test\Support\InMemoryMachineRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\MemoryDeviceTransport;

use function Amp\async;

/**
 * spec: brief/connections.md#сеть-через-машину — opening a direction waits for the holder's card; a route and a
 *       forward use only open directions; a route is a secret, a forward a socket in the member's folder
 */
final class MachineNetToolTest extends AsyncTestCase {
    private InMemoryMachineNetRepository $net;
    private InMemoryMachineRepository $machines;
    private InMemoryMemberRepository $members;
    private MachineHub $hub;
    private FakeSandbox $sandbox;
    private MachineNetTool $tool;
    private Member $agentOwner;
    private Member $roman;
    /** @var array<string, string> secrets stored: name => value */
    private array $secrets = [];

    protected function setUp(): void {
        parent::setUp();
        $this->net = new InMemoryMachineNetRepository();
        $this->machines = new InMemoryMachineRepository();
        $this->members = new InMemoryMemberRepository();
        $this->hub = new MachineHub();
        $this->sandbox = new FakeSandbox();
        $this->agentOwner = $this->members->ensureAgentOwner('telegram', '42', 'Owner');
        $roman = $this->members->createVisitor('telegram', '77', 'Roman');
        $this->roman = $this->members->decideVisitor($roman->id, Role::user(), MemberStatus::Active) ?? $roman;
        $store = function (string $name, string $value, Member $author, ?int $project): void {
            $this->secrets[$name] = $value;
        };
        $this->tool = new MachineNetTool($this->net, new MachineTarget($this->machines, $this->hub), $this->machines, $this->hub, $this->members, $this->sandbox, $store, static fn(string $name, Member $sender, ?int $project): bool => true, 'app', 1081);
    }

    private function machine(Member $holder): Machine {
        $m = $this->machines->add($holder->id, null, 'desk', Machine::TYPE_MACHINE, 'SHA256:' . bin2hex(random_bytes(32)), 'k', ['os' => 'linux', 'arch' => 'amd64', 'host' => 'desk', 'user' => 'u'], Machine::ACTIVE, '42', null);
        [$server, $device] = MemoryDeviceTransport::pair();
        $session = new Session($server, new LinkParams(), static fn() => null);
        $fake = new Session($device, new LinkParams(), static fn() => []);
        async($session->run(...))->ignore();
        async($fake->run(...))->ignore();
        $this->hub->attach($m->id, $session);
        return $m;
    }

    private function policy(Member $sender): MemberPolicy {
        return (new MemberPolicy(null, new RunLimits(10, 1000, 60, 30), new SandboxLimits(1 << 30, 64, 60, 1 << 28, 2), true))->withMcpContext('member:' . $sender->id);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>|string
     */
    private function prepare(array $args, ?Member $sender = null): array|string {
        $sender ??= $this->agentOwner;
        return $this->tool->prepare($args, $sender, $this->policy($sender), new NullCancellation());
    }

    /** @param array<string, mixed> $args */
    private function call(array $args, ?Member $sender = null): ToolResult {
        $sender ??= $this->agentOwner;
        return $this->tool->execute($args, new ToolContext(1, 1, $sender, new NullCancellation(), $this->policy($sender), approved: true));
    }

    public function testOpeningADirectionWaitsForTheCardAndKeepsIt(): void {
        $m = $this->machine($this->agentOwner);
        $args = $this->prepare(['action' => 'allow', 'machine' => 'desk', 'host' => 'DB.corp.', 'port' => 5432]);
        self::assertIsArray($args);
        self::assertSame(DangerClass::Irreversible, $this->tool->danger($args));
        self::assertStringContainsString('db.corp:5432', $this->tool->describe($args));

        self::assertFalse($this->call($args)->isError);

        self::assertTrue($this->net->allowed($m->id, 'member:' . $this->agentOwner->id, 'db.corp', 5432));
    }

    public function testAnotherHoldersMachineIsDecidedByItsHolder(): void {
        $this->machine($this->roman);
        $args = $this->prepare(['action' => 'allow', 'machine' => 'desk', 'host' => 'db.corp', 'port' => 5432], $this->roman);
        self::assertIsArray($args);
        $args['caller'] = $this->agentOwner->id;
        self::assertStringStartsWith(GrantKeys::HELD_MACHINE, (string) $this->tool->grantKey($args));
        self::assertSame($this->roman->id, $this->tool->decider($args)?->id);
    }

    public function testARouteIsASecretWithDoorCredentials(): void {
        $m = $this->machine($this->agentOwner);
        $args = $this->prepare(['action' => 'route', 'machine' => 'desk']);
        self::assertIsArray($args);
        self::assertSame(DangerClass::Read, $this->tool->danger($args));

        $result = $this->call($args);

        self::assertFalse($result->isError, $result->content);
        $name = 'MACHINE_' . $m->id . '_ROUTE';
        self::assertStringContainsString($name, $result->content);
        self::assertMatchesRegularExpression('~^socks5h://d\d+:[0-9a-f]{64}@app:1081$~', $this->secrets[$name] ?? '');
        self::assertStringNotContainsString(substr($this->secrets[$name], 10, 40), $result->content, 'the password stays out of the answer');
        self::assertCount(1, $this->net->keysOf($this->agentOwner->id, DoorCredentials::ROUTE));

        // a new route replaces the old credentials
        $this->call($args);
        self::assertCount(1, $this->net->keysOf($this->agentOwner->id, DoorCredentials::ROUTE));
    }

    public function testAForwardNeedsAnOpenDirection(): void {
        $this->machine($this->agentOwner);
        $args = $this->prepare(['action' => 'forward', 'machine' => 'desk', 'host' => 'db.corp', 'port' => 5432]);
        self::assertIsArray($args);
        $result = $this->call($args);
        self::assertTrue($result->isError);
        self::assertSame([], $this->sandbox->forwards);
    }

    public function testAForwardIsASocketInTheFolderAndCloses(): void {
        $m = $this->machine($this->agentOwner);
        $this->net->allow($m->id, 'member:' . $this->agentOwner->id, 'db.corp', 5432, null);
        $args = $this->prepare(['action' => 'forward', 'machine' => 'desk', 'host' => 'db.corp', 'port' => 5432, 'minutes' => 30]);
        self::assertIsArray($args);

        $result = $this->call($args);

        self::assertFalse($result->isError, $result->content);
        self::assertStringContainsString('.machines/desk-5432.sock', $result->content);
        $forward = array_values($this->sandbox->forwards)[0];
        self::assertSame(['desk-5432', 'db.corp', 5432, 1800, 'app', 1081], [$forward['name'], $forward['host'], $forward['port'], $forward['ttl'], $forward['door']['host'], $forward['door']['port']]);
        self::assertCount(1, $this->net->keysOf($this->agentOwner->id, DoorCredentials::FORWARD));

        $close = $this->prepare(['action' => 'close', 'machine' => 'desk', 'name' => 'desk-5432']);
        self::assertIsArray($close);
        $closed = $this->call($close);
        self::assertFalse($closed->isError, $closed->content);
        self::assertSame([], $this->sandbox->forwards);
        self::assertSame([], $this->net->keysOf($this->agentOwner->id, DoorCredentials::FORWARD));
    }

    public function testABadHostIsRefusedBeforeTheCard(): void {
        $this->machine($this->agentOwner);
        self::assertIsString($this->prepare(['action' => 'allow', 'machine' => 'desk', 'host' => 'db corp; rm', 'port' => 22]));
        self::assertIsString($this->prepare(['action' => 'allow', 'machine' => 'desk', 'host' => 'db.corp', 'port' => 0]));
    }
}
