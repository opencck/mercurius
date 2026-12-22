<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Machine;

use Mercurius\Device\LinkParams;
use Mercurius\Device\Session;
use OpenCCK\App\Machine\MachineCommands;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Test\Support\InMemoryMachineRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\MemoryDeviceTransport;
use PHPUnit\Framework\TestCase;

use function Mercurius\I18n\t;

/**
 * spec: brief/connections.md#регистрация-машины — /machine closes the live connection and forbids the key
 */
final class MachineCommandsTest extends TestCase {
    private InMemoryMachineRepository $machines;
    private MachineHub $hub;
    private MachineCommands $commands;
    private Member $agentOwner;
    private Member $roman;

    protected function setUp(): void {
        $this->machines = new InMemoryMachineRepository();
        $this->hub = new MachineHub();
        $members = new InMemoryMemberRepository();
        $this->agentOwner = $members->ensureAgentOwner('telegram', '42', 'Owner');
        $roman = $members->createVisitor('telegram', '77', 'Roman');
        $this->roman = $members->decideVisitor($roman->id, Role::user(), MemberStatus::Active) ?? $roman;
        $this->commands = new MachineCommands($this->machines, $this->hub, new \OpenCCK\App\Machine\MachineControl($this->machines, $this->hub, static fn(Member $m, int $p): bool => false));
    }

    public function testADisconnectedMachineIsForgottenByItsNumber(): void {
        // spec: brief/connections.md#список-машин-и-отзыв
        $m = $this->add($this->roman, 'desk');
        self::assertSame(\Mercurius\I18n\t('machine.usage'), $this->commands->handle($this->roman, 'delete ' . $m->id), 'a working one is disconnected first');
        $this->commands->handle($this->roman, '- ' . $m->id);
        $this->add($this->roman, 'other');
        self::assertStringContainsString('desk (' . $m->id . ')', $this->commands->handle($this->roman, ''));
        self::assertStringContainsString('desk', $this->commands->handle($this->roman, 'delete ' . $m->id));
        self::assertNull($this->machines->byId($m->id));
    }

    private function add(Member $holder, string $name): Machine {
        return $this->machines->add($holder->id, null, $name, Machine::TYPE_MACHINE, 'SHA256:' . bin2hex(random_bytes(32)), 'k', ['os' => 'linux', 'arch' => 'amd64', 'host' => $name, 'user' => 'u'], Machine::ACTIVE, '42', null);
    }

    public function testTheListShowsStateAndLine(): void {
        $desk = $this->add($this->agentOwner, 'desk');
        $this->add($this->roman, 'laptop');
        [$entrance] = MemoryDeviceTransport::pair();
        $this->hub->attach($desk->id, new Session($entrance, new LinkParams(), static fn() => null));

        $mine = $this->commands->handle($this->roman, '');
        $all = $this->commands->handle($this->agentOwner, '');

        self::assertStringContainsString('laptop', $mine);
        self::assertStringNotContainsString('desk', $mine, 'a member sees their own machines');
        self::assertStringContainsString('desk', $all);
        self::assertStringContainsString('laptop', $all, 'the owner sees every machine');
    }

    public function testADesktopClientIsListedAsOne(): void {
        $this->machines->add($this->agentOwner->id, null, 'pc', Machine::TYPE_CHAT, 'SHA256:' . bin2hex(random_bytes(32)), 'k', ['os' => 'windows', 'arch' => 'amd64', 'host' => 'pc', 'user' => 'u'], Machine::ACTIVE, 'ws:p1', null);

        self::assertStringContainsString(t('machine.desktop'), $this->commands->handle($this->agentOwner, ''));
    }

    public function testRevokingClosesTheConnection(): void {
        $desk = $this->add($this->roman, 'desk');
        [$entrance] = MemoryDeviceTransport::pair();
        $session = new Session($entrance, new LinkParams(), static fn() => null);
        $this->hub->attach($desk->id, $session);

        $this->commands->handle($this->roman, '- ' . $desk->id);

        self::assertSame(Machine::REVOKED, $this->machines->byId($desk->id)?->status);
        self::assertTrue($session->isClosed());
    }

    public function testSomeoneElsesMachineIsNotTouched(): void {
        $desk = $this->add($this->agentOwner, 'desk');

        $this->commands->handle($this->roman, '- ' . $desk->id);
        $this->commands->handle($this->roman, 'name ' . $desk->id . ' mine');

        $kept = $this->machines->byId($desk->id);
        self::assertNotNull($kept);
        self::assertSame(Machine::ACTIVE, $kept->status);
        self::assertSame('desk', $kept->name);
    }

    public function testRenaming(): void {
        $desk = $this->add($this->roman, 'desk');

        $this->commands->handle($this->roman, 'name ' . $desk->id . ' work-pc');

        self::assertSame('work-pc', $this->machines->byId($desk->id)?->name);
        self::assertStringContainsString('/machine', $this->commands->handle($this->roman, 'name ' . $desk->id . ' "; drop'), 'a bad name gets the usage');
    }
}
