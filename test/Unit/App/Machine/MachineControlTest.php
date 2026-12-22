<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Machine;

use OpenCCK\App\Api\AppChatError;
use OpenCCK\App\Api\AppMachines;
use OpenCCK\App\Machine\MachineControl;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Test\Support\InMemoryMachineRepository;
use PHPUnit\Framework\TestCase;

/**
 * spec: brief/connections.md#список-машин-и-отзыв — the holder and the owner of the agent disconnect and forget a
 *       machine; the owner of a project only takes its folder away
 */
final class MachineControlTest extends TestCase {
    private const INFO = ['os' => 'windows', 'arch' => 'amd64', 'host' => 'desk', 'user' => 'r'];

    private InMemoryMachineRepository $machines;
    private MachineControl $control;
    private AppMachines $panel;
    private Member $agentOwner;
    private Member $holder;
    private Member $projectOwner;
    private Member $writer;
    private Machine $desk;
    /** @var list<string> */
    private array $told = [];
    /** @var list<int> */
    private array $changed = [];

    protected function setUp(): void {
        $this->machines = new InMemoryMachineRepository();
        $this->agentOwner = new Member(1, MemberType::Human, Role::admin(), 'Owner');
        $this->holder = new Member(5, MemberType::Human, Role::user(), 'Roman');
        $this->projectOwner = new Member(6, MemberType::Human, Role::user(), 'Vera');
        $this->writer = new Member(7, MemberType::Human, Role::user(), 'Ivan');
        $people = [1 => $this->agentOwner, 5 => $this->holder, 6 => $this->projectOwner, 7 => $this->writer];
        $desk = $this->machines->add(5, null, 'desk', Machine::TYPE_MACHINE, 'SHA256:' . str_repeat('a', 64), 'k', self::INFO, Machine::ACTIVE, '5', null);
        $this->machines->seen($desk->id, 'c', self::INFO, [], 'C:\\work', [30 => 'D:\\game', 40 => 'D:\\theirs']);
        $this->desk = $this->fresh($desk->id);
        $this->control = new MachineControl($this->machines, new MachineHub(), static fn(Member $m, int $p): bool => $m->id === 6 && $p === 30);
        $this->control->useTell(function (Machine $m, Member $by, string $action): void {
            $this->told[] = $m->memberId . ':' . $action . ':' . $by->id;
        });
        $this->control->onChange(function (Machine $m): void {
            $this->changed[] = $m->id;
        });
        $this->panel = new AppMachines(
            $this->machines,
            null,
            static fn(int $id): bool => false,
            static fn(Member $m, string $c): bool => $m->isAgentOwner() || $c === 'member:' . $m->id || str_starts_with($c, 'project:'),
            static fn(int $id): string => 'member ' . $id,
            static fn(Member $m, int $p): bool => $p === 30,
            $this->control,
            static fn(int $id): ?Member => $people[$id] ?? null,
        );
    }

    private function fresh(int $id): Machine {
        return $this->machines->byId($id) ?? self::fail('no machine');
    }

    public function testWhoMayDoWhat(): void {
        self::assertSame(['revoke'], $this->control->may($this->holder, $this->desk));
        self::assertSame(['revoke', 'unbind'], $this->control->may($this->agentOwner, $this->desk, 30));
        self::assertSame(['unbind'], $this->control->may($this->projectOwner, $this->desk, 30), 'the owner of a project never disconnects a machine of another');
        self::assertSame([], $this->control->may($this->writer, $this->desk, 30));
        self::assertNull($this->control->act($this->projectOwner, $this->desk->id, MachineControl::REVOKE, 30));
        self::assertNull($this->control->act($this->holder, $this->desk->id, MachineControl::DELETE), 'a working machine is not forgotten');
        self::assertSame(Machine::ACTIVE, $this->fresh($this->desk->id)->status);
    }

    public function testADisconnectedMachineIsRememberedAndThenForgotten(): void {
        self::assertNotNull($this->control->act($this->agentOwner, $this->desk->id, MachineControl::REVOKE));
        self::assertSame(['5:revoke:1'], $this->told, 'the holder hears that another person did it');
        $row = $this->panel->list($this->holder, 'member:5')[0];
        self::assertSame(['revoked', ['delete']], [$row['status'], $row['can']]);
        $seen = $this->panel->list($this->writer, 'project:30')[0];
        self::assertSame(['desk', '', '', null, []], [$seen['name'], $seen['os'], $seen['folder'], $seen['lastSeen'], $seen['can']], 'of another member only the name and the number');
        self::assertSame(['ok' => true], $this->panel->act($this->holder, 'member:5', $this->desk->id, 'delete'));
        self::assertNull($this->machines->byId($this->desk->id));
        self::assertSame(['5:revoke:1'], $this->told, 'nobody is told of what they did themselves');
        self::assertSame([$this->desk->id, $this->desk->id], $this->changed);
    }

    public function testAFolderTakenFromAProjectGivesItNothing(): void {
        self::assertCount(1, $this->machines->inContext(5, 30));
        self::assertSame(['ok' => true], $this->panel->act($this->projectOwner, 'project:30', $this->desk->id, 'unbind'));
        self::assertSame([], $this->machines->inContext(5, 30));
        $m = $this->fresh($this->desk->id);
        self::assertSame([[40 => 'D:\\theirs'], [30], 'C:\\work'], [$m->projectFolders, $m->blockedProjects, $m->defaultFolder(30)]);
        // the client comes again and names the folder again: it stays taken away
        $this->machines->seen($m->id, 'c', self::INFO, [], 'C:\\work', [30 => 'D:\\game']);
        self::assertSame([], $this->fresh($m->id)->projectFolders);
        $row = $this->panel->list($this->projectOwner, 'project:30')[0];
        self::assertSame([true, ['rebind']], [$row['blocked'], $row['can']]);
        $this->panel->act($this->projectOwner, 'project:30', $m->id, 'rebind');
        self::assertSame([30 => 'D:\\game'], $this->fresh($m->id)->projectFolders);
        self::assertSame(['5:unbind:6', '5:rebind:6'], $this->told);
    }

    public function testAProjectItsHolderDoesNotWriteInShowsNoMachine(): void {
        self::assertSame([], $this->panel->list($this->agentOwner, 'project:40'), 'the client names the numbers of projects itself');
    }

    public function testAMachineOfAnotherContextIsNotActedOn(): void {
        $this->expectException(AppChatError::class);
        $this->panel->act($this->projectOwner, 'project:40', $this->desk->id, 'unbind');
    }
}
