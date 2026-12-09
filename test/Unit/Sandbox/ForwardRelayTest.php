<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Sandbox;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Connectors\Socks5Connector;
use Mercurius\Device\LinkParams;
use Mercurius\Device\Session;
use OpenCCK\App\Machine\MachineDoor;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Machine\DoorCredentials;
use OpenCCK\Sandbox\ForwardRelay;
use OpenCCK\Test\Support\InMemoryCommandAuditRepository;
use OpenCCK\Test\Support\InMemoryMachineNetRepository;
use OpenCCK\Test\Support\InMemoryMachineRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\MemoryDeviceTransport;
use Psr\Log\NullLogger;

use function Amp\async;
use function Amp\delay;
use function Amp\Socket\connect;

/**
 * spec: brief/connections.md#сеть-через-машину — a forward is a private Unix socket in the member's folder that
 *       goes through the door to one direction of the machine
 */
final class ForwardRelayTest extends AsyncTestCase {
    public function testASocketInTheFolderReachesTheMachine(): void {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Unix sockets');
        }
        $this->setTimeout(10_000);
        $net = new InMemoryMachineNetRepository();
        $machines = new InMemoryMachineRepository();
        $members = new InMemoryMemberRepository();
        $agentOwner = $members->ensureAgentOwner('telegram', '42', 'Owner');
        $machine = $machines->add($agentOwner->id, null, 'desk', Machine::TYPE_MACHINE, 'SHA256:' . str_repeat('b', 64), 'k', ['os' => 'linux', 'arch' => 'amd64', 'host' => 'desk', 'user' => 'u'], Machine::ACTIVE, '42', null);
        $hub = new MachineHub();
        [$server, $device] = MemoryDeviceTransport::pair();
        $session = new Session($server, new LinkParams(), static fn() => null);
        $fake = new Session($device, new LinkParams(), static function (string $method, mixed $params, Session $s): mixed {
            self::assertIsArray($params);
            self::assertIsInt($params['stream']);
            $stream = $s->openStream($params['stream']);
            async(static function () use ($stream): void {
                while (($chunk = $stream->read()) !== null) {
                    $stream->write(strtoupper($chunk));
                }
                $stream->closeWrite();
            })->ignore();
            return [];
        });
        async($session->run(...))->ignore();
        async($fake->run(...))->ignore();
        $hub->attach($machine->id, $session);
        $door = new MachineDoor($net, $machines, $hub, $members, new InMemoryCommandAuditRepository(), new NullLogger());
        $address = (string) $door->listen('127.0.0.1:0');
        $context = 'member:' . $agentOwner->id;
        $net->allow($machine->id, $context, 'db.corp', 5432, null);
        $password = bin2hex(random_bytes(16));
        $id = $net->addKey(hash('sha256', $password), $agentOwner->id, $context, $machine->id, DoorCredentials::FORWARD, 'db.corp', 5432, 'desk-5432', 3600);

        $home = sys_get_temp_dir() . '/relay-' . bin2hex(random_bytes(4));
        mkdir($home, 0700);
        $relay = new ForwardRelay(new Socks5Connector('127.0.0.1', (int) substr($address, (int) strrpos($address, ':') + 1), MachineDoor::LOGIN_PREFIX . $id, $password), 'db.corp', 5432);
        $path = $relay->open($home, 'desk-5432');
        self::assertSame(0700, (int) fileperms($home . '/.machines') & 0777);
        self::assertSame(0600, (int) fileperms($path) & 0777);
        $running = async(static fn() => $relay->run($path, 2));

        $client = connect('unix://' . $path);
        $client->write('ping');
        $client->end();
        $got = '';
        while (($chunk = $client->read()) !== null) {
            $got .= $chunk;
        }
        self::assertSame('PING', $got);

        $running->await();
        delay(0.05);
        self::assertFileDoesNotExist($path, 'the socket goes when the time is up');
        $door->stop();
        @rmdir($home . '/.machines');
        @rmdir($home);
    }
}
