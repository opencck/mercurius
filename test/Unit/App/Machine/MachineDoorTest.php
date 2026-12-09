<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Machine;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Connectors\Socks5Connector;
use Mercurius\Device\LinkParams;
use Mercurius\Device\RpcError;
use Mercurius\Device\Session;
use OpenCCK\App\Machine\MachineDoor;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Machine\DoorCredentials;
use OpenCCK\Test\Support\InMemoryCommandAuditRepository;
use OpenCCK\Test\Support\InMemoryMachineNetRepository;
use OpenCCK\Test\Support\InMemoryMachineRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\MemoryDeviceTransport;
use Psr\Log\NullLogger;

use function Amp\async;

/**
 * spec: brief/connections.md#сеть-через-машину — the door lets in only live credentials, only to directions open for
 *       their context, and journals every connection
 */
final class MachineDoorTest extends AsyncTestCase {
    private InMemoryMachineNetRepository $net;
    private InMemoryMachineRepository $machines;
    private InMemoryCommandAuditRepository $audit;
    private MachineHub $hub;
    private MachineDoor $door;
    private Member $agentOwner;
    private Machine $machine;
    private int $port;
    /** @var list<array{string, int}> what the machine was asked to dial */
    private array $dialed = [];
    private Session $session;

    protected function setUp(): void {
        parent::setUp();
        $this->setTimeout(10_000);
        $this->net = new InMemoryMachineNetRepository();
        $this->machines = new InMemoryMachineRepository();
        $this->audit = new InMemoryCommandAuditRepository();
        $this->hub = new MachineHub();
        $members = new InMemoryMemberRepository();
        $this->agentOwner = $members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->machine = $this->machines->add($this->agentOwner->id, null, 'desk', Machine::TYPE_MACHINE, 'SHA256:' . str_repeat('a', 64), 'k', ['os' => 'linux', 'arch' => 'amd64', 'host' => 'desk', 'user' => 'u'], Machine::ACTIVE, '42', null);
        [$server, $device] = MemoryDeviceTransport::pair();
        $session = new Session($server, new LinkParams(), static fn() => null);
        // the machine echoes what comes, as a server only it sees would
        $fake = new Session($device, new LinkParams(), function (string $method, mixed $params, Session $s): mixed {
            self::assertSame('net.dial', $method);
            self::assertIsArray($params);
            self::assertIsString($params['host']);
            self::assertIsInt($params['port']);
            self::assertIsInt($params['stream']);
            $this->dialed[] = [$params['host'], $params['port']];
            $stream = $s->openStream($params['stream']);
            if ($params['port'] === 9) {
                $stream->reset('refused');
                throw new RpcError('this direction is not in the network list of policy.json', -32010);
            }
            async(static function () use ($stream): void {
                while (($chunk = $stream->read()) !== null) {
                    $stream->write($chunk);
                }
                $stream->closeWrite();
            })->ignore();
            return [];
        });
        async($session->run(...))->ignore();
        async($fake->run(...))->ignore();
        $this->session = $session;
        $this->hub->attach($this->machine->id, $session);
        $this->door = new MachineDoor($this->net, $this->machines, $this->hub, $members, $this->audit, new NullLogger());
        $address = (string) $this->door->listen('127.0.0.1:0');
        $this->port = (int) substr($address, (int) strrpos($address, ':') + 1);
    }

    protected function tearDown(): void {
        $this->door->stop();
        parent::tearDown();
    }

    /** @return array{string, string} the login and the password */
    private function key(string $kind = DoorCredentials::ROUTE, ?string $host = null, ?int $port = null, string $context = ''): array {
        $password = bin2hex(random_bytes(16));
        $id = $this->net->addKey(hash('sha256', $password), $this->agentOwner->id, $context === '' ? 'member:' . $this->agentOwner->id : $context, $this->machine->id, $kind, $host, $port, 'x', 3600);
        return [MachineDoor::LOGIN_PREFIX . $id, $password];
    }

    private function echoThrough(string $login, string $password, string $target): string {
        $socket = (new Socks5Connector('127.0.0.1', $this->port, $login, $password))->connect('tcp://' . $target);
        $socket->write('ping');
        $socket->end();
        $got = '';
        while (($chunk = $socket->read()) !== null) {
            $got .= $chunk;
        }
        return $got;
    }

    public function testAnOpenDirectionCarriesBytesAndIsJournalled(): void {
        $this->net->allow($this->machine->id, 'member:' . $this->agentOwner->id, 'db.corp', 5432, null);
        [$login, $password] = $this->key();

        self::assertSame('ping', $this->echoThrough($login, $password, 'DB.corp:5432'));
        self::assertSame([['db.corp', 5432]], $this->dialed);
        self::assertSame(['start', 'done'], array_column($this->audit->records, 'event'));
        self::assertStringContainsString('net db.corp:5432', $this->audit->records[0]['command']);
    }

    public function testAClosedDirectionIsRefusedBeforeTheMachine(): void {
        [$login, $password] = $this->key();
        $this->expectException(\Throwable::class);
        try {
            $this->echoThrough($login, $password, 'db.corp:5432');
        } finally {
            self::assertSame([], $this->dialed);
        }
    }

    public function testADirectionOfAnotherContextIsRefused(): void {
        $this->net->allow($this->machine->id, 'project:5', 'db.corp', 5432, null);
        [$login, $password] = $this->key();
        $this->expectException(\Throwable::class);
        $this->echoThrough($login, $password, 'db.corp:5432');
    }

    public function testAWrongPasswordIsRefused(): void {
        $this->net->allow($this->machine->id, 'member:' . $this->agentOwner->id, 'db.corp', 5432, null);
        [$login] = $this->key();
        $this->expectException(\Throwable::class);
        $this->echoThrough($login, 'wrong', 'db.corp:5432');
    }

    public function testAForwardGoesOnlyToItsOwnDirection(): void {
        $context = 'member:' . $this->agentOwner->id;
        $this->net->allow($this->machine->id, $context, 'db.corp', 5432, null);
        $this->net->allow($this->machine->id, $context, 'git.corp', 22, null);
        [$login, $password] = $this->key(DoorCredentials::FORWARD, 'db.corp', 5432);
        self::assertSame('ping', $this->echoThrough($login, $password, 'db.corp:5432'));
        $this->expectException(\Throwable::class);
        $this->echoThrough($login, $password, 'git.corp:22');
    }

    public function testARevokedMachineIsRefused(): void {
        $this->net->allow($this->machine->id, 'member:' . $this->agentOwner->id, 'db.corp', 5432, null);
        [$login, $password] = $this->key();
        $this->machines->setStatus($this->machine->id, Machine::REVOKED);
        $this->expectException(\Throwable::class);
        $this->echoThrough($login, $password, 'db.corp:5432');
    }

    public function testSlotsComeBackAfterEachConnection(): void {
        $this->net->allow($this->machine->id, 'member:' . $this->agentOwner->id, 'db.corp', 5432, null);
        [$login, $password] = $this->key();
        for ($i = 0; $i < 20; $i++) {
            self::assertSame('ping', $this->echoThrough($login, $password, 'db.corp:5432'));
        }
    }

    public function testAMemberWhoLeftTheProjectIsRefused(): void {
        $project = $this->machines->add($this->agentOwner->id, 5, 'lab', Machine::TYPE_MACHINE, 'SHA256:' . str_repeat('c', 64), 'k', ['os' => 'linux', 'arch' => 'amd64', 'host' => 'lab', 'user' => 'u'], Machine::ACTIVE, '42', null);
        $this->net->allow($project->id, 'project:5', 'db.corp', 5432, null);
        $password = bin2hex(random_bytes(16));
        $id = $this->net->addKey(hash('sha256', $password), $this->agentOwner->id, 'project:5', $project->id, DoorCredentials::ROUTE, null, null, 'x', null);
        // no check of membership given: the door lets nobody into a project's machines
        $this->expectException(\Throwable::class);
        $this->echoThrough(MachineDoor::LOGIN_PREFIX . $id, $password, 'db.corp:5432');
    }

    public function testProjectMembershipIsTheAgentOwnersOrAMembersAccess(): void {
        $members = new InMemoryMemberRepository();
        $agentOwner = $members->ensureAgentOwner('telegram', '42', 'Owner');
        $member = $members->setRole($members->createVisitor('telegram', '7', 'Roman')->id, \OpenCCK\Domain\Entity\Role::user(), \OpenCCK\Domain\Entity\MemberStatus::Active);
        $visitor = $members->setRole($members->createVisitor('telegram', '8', 'Ivan')->id, \OpenCCK\Domain\Entity\Role::user(), \OpenCCK\Domain\Entity\MemberStatus::Active);
        self::assertNotNull($member);
        self::assertNotNull($visitor);
        $projects = new \OpenCCK\Test\Support\InMemoryProjectRepository();
        $project = $projects->create('lab', 'goal', $member->id);
        $other = $projects->create('other', 'goal', $visitor->id);
        $in = MachineDoor::projectMembership($projects, $members);

        self::assertTrue($in($agentOwner->id, $project->id), 'the owner of the agent');
        self::assertTrue($in($member->id, $project->id), 'the owner of the project');
        self::assertFalse($in($visitor->id, $project->id));
        self::assertFalse($in($member->id, $other->id));
        self::assertFalse($in($member->id, 999), 'no such project');
        self::assertFalse($in(999, $project->id), 'no such member');
    }

    public function testAProjectKeyOfAMemberGetsIn(): void {
        $this->door->stop();
        $members = new InMemoryMemberRepository();
        self::assertSame($this->agentOwner->id, $members->ensureAgentOwner('telegram', '42', 'Owner')->id);
        $this->door = new MachineDoor($this->net, $this->machines, $this->hub, $members, $this->audit, new NullLogger(), static fn(int $p, int $project): bool => $project === 5);
        $address = (string) $this->door->listen('127.0.0.1:0');
        $this->port = (int) substr($address, (int) strrpos($address, ':') + 1);
        $lab = $this->machines->add($this->agentOwner->id, 5, 'lab', Machine::TYPE_MACHINE, 'SHA256:' . str_repeat('d', 64), 'k', ['os' => 'linux', 'arch' => 'amd64', 'host' => 'lab', 'user' => 'u'], Machine::ACTIVE, '42', null);
        $this->hub->attach($lab->id, $this->session);
        $this->net->allow($lab->id, 'project:5', 'db.corp', 5432, null);
        $password = bin2hex(random_bytes(16));
        $id = $this->net->addKey(hash('sha256', $password), $this->agentOwner->id, 'project:5', $lab->id, DoorCredentials::ROUTE, null, null, 'x', null);

        self::assertSame('ping', $this->echoThrough(MachineDoor::LOGIN_PREFIX . $id, $password, 'db.corp:5432'));
    }

    public function testTheMachinesRefusalIsJournalled(): void {
        $this->net->allow($this->machine->id, 'member:' . $this->agentOwner->id, 'db.corp', 9, null);
        [$login, $password] = $this->key();
        try {
            $this->echoThrough($login, $password, 'db.corp:9');
            self::fail('no refusal');
        } catch (\Throwable) {
        }
        self::assertSame(['refused'], array_column($this->audit->records, 'event'));
    }
}
