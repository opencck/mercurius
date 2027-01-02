<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Machine;

use OpenCCK\App\Machine\MachineHub;
use OpenCCK\App\Machine\MachineTarget;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Test\Support\InMemoryMachineRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\MemoryDeviceTransport;
use PHPUnit\Framework\TestCase;

/**
 * spec: brief/connections.md#рабочий-каталог-машины — the default folder of a run on a machine and a relative path
 *       taken from it
 */
final class MachineTargetTest extends TestCase {
    /** @return iterable<string, array{string, ?string, ?string}> */
    public static function paths(): iterable {
        yield 'absolute posix' => ['/etc/hosts', '/home/me', '/etc/hosts'];
        yield 'absolute windows' => ['D:\\x\\y.txt', 'C:\\Users\\me', 'D:\\x\\y.txt'];
        yield 'home of the user' => ['~/notes.md', '/home/me', '~/notes.md'];
        yield 'network path stays for the client to refuse' => ['\\\\host\\share', 'C:\\Users\\me', '\\\\host\\share'];
        yield 'relative posix' => ['game/index.html', '/home/me/work', '/home/me/work/game/index.html'];
        yield 'relative windows' => ['game/index.html', 'C:\\Users\\me\\work', 'C:\\Users\\me\\work\\game\\index.html'];
        yield 'dot parts are dropped' => ['./game/./a.js', '/home/me/', '/home/me/game/a.js'];
        yield 'the folder itself' => ['.', '/home/me', '/home/me'];
        yield 'no way up' => ['../secret', '/home/me', null];
        yield 'no way up in the middle' => ['a/../../b', '/home/me', null];
        yield 'relative without a folder' => ['game', null, null];
    }

    /** @dataProvider paths */
    public function testAPathIsTakenFromTheDefaultFolder(string $path, ?string $folder, ?string $expected): void {
        self::assertSame($expected, MachineTarget::resolve($path, $folder));
    }

    public function testTheProjectFolderComesBeforeTheWorkingFolder(): void {
        $repo = new InMemoryMachineRepository();
        $agentOwner = (new InMemoryMemberRepository())->ensureAgentOwner('telegram', '42', 'Owner');
        $m = $repo->add($agentOwner->id, null, 'desk', Machine::TYPE_MACHINE, 'SHA256:' . bin2hex(random_bytes(32)), 'k', ['os' => 'windows', 'arch' => 'amd64', 'host' => 'desk', 'user' => 'u'], Machine::ACTIVE, '42', null);
        $repo->seen($m->id, 'c', $m->info, [], 'C:\\Users\\u', [5 => 'D:\\game']);
        $hub = new MachineHub();
        [$server] = MemoryDeviceTransport::pair();
        $hub->attach($m->id, new \Mercurius\Device\Session($server, new \Mercurius\Device\LinkParams(), static fn() => null));
        $target = new MachineTarget($repo, $hub);
        $policy = static fn(string $context): MemberPolicy => (new MemberPolicy(null, new RunLimits(10, 1000, 60, 30), null, true))->withMcpContext($context);

        $inProject = $target->fix([], 'desk', $agentOwner, $policy('project:5'));
        self::assertIsArray($inProject, 'a private machine with a folder of the project serves its holder there');
        self::assertSame('D:\\game', $inProject['machine_folder']);
        $own = $target->fix([], 'desk', $agentOwner, $policy('member:' . $agentOwner->id));
        self::assertIsArray($own);
        self::assertSame('C:\\Users\\u', $own['machine_folder']);
        self::assertIsString($target->fix([], 'desk', $agentOwner, $policy('project:6')), 'no folder for that project — not there');
    }

    /** a computer joined again keeps its name: of the machines of one name, the only one on the line is meant */
    public function testOfMachinesOfOneNameTheOneOnTheLineIsTaken(): void {
        $repo = new InMemoryMachineRepository();
        $agentOwner = (new InMemoryMemberRepository())->ensureAgentOwner('telegram', '42', 'Owner');
        $add = static fn(): Machine => $repo->add($agentOwner->id, null, 'DESK', Machine::TYPE_MACHINE, 'SHA256:' . bin2hex(random_bytes(32)), 'k', ['os' => 'windows', 'arch' => 'amd64', 'host' => 'DESK', 'user' => 'u'], Machine::ACTIVE, '42', null);
        $old = $add();
        $now = $add();
        $hub = new MachineHub();
        [$server] = MemoryDeviceTransport::pair();
        $hub->attach($now->id, new \Mercurius\Device\Session($server, new \Mercurius\Device\LinkParams(), static fn() => null));
        $policy = (new MemberPolicy(null, new RunLimits(10, 1000, 60, 30), null, true))->withMcpContext('member:' . $agentOwner->id);
        $target = new MachineTarget($repo, $hub);

        $fixed = $target->fix([], 'desk', $agentOwner, $policy);
        self::assertIsArray($fixed);
        self::assertSame($now->id, $fixed['machine_id']);

        [$second] = MemoryDeviceTransport::pair();
        $hub->attach($old->id, new \Mercurius\Device\Session($second, new \Mercurius\Device\LinkParams(), static fn() => null));
        self::assertIsString($target->fix([], 'desk', $agentOwner, $policy), 'two on the line: the number is asked');
    }

    /** the lists and the answers of the tools write a machine as "#28": the model hands the number back in that form */
    public function testANumberIsTakenWithItsSign(): void {
        $repo = new InMemoryMachineRepository();
        $agentOwner = (new InMemoryMemberRepository())->ensureAgentOwner('telegram', '42', 'Owner');
        $m = $repo->add($agentOwner->id, null, 'desk', Machine::TYPE_MACHINE, 'SHA256:' . bin2hex(random_bytes(32)), 'k', ['os' => 'windows', 'arch' => 'amd64', 'host' => 'desk', 'user' => 'u'], Machine::ACTIVE, '42', null);
        $hub = new MachineHub();
        [$server] = MemoryDeviceTransport::pair();
        $hub->attach($m->id, new \Mercurius\Device\Session($server, new \Mercurius\Device\LinkParams(), static fn() => null));
        $policy = (new MemberPolicy(null, new RunLimits(10, 1000, 60, 30), null, true))->withMcpContext('member:' . $agentOwner->id);

        $fixed = (new MachineTarget($repo, $hub))->fix([], ' #' . $m->id, $agentOwner, $policy);
        self::assertIsArray($fixed);
        self::assertSame($m->id, $fixed['machine_id']);
    }
}
