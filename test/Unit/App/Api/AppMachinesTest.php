<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Api\AppChatError;
use OpenCCK\App\Api\AppMachines;
use OpenCCK\App\Machine\MachineSkills;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Test\Support\InMemoryMachineRepository;
use OpenCCK\Test\Support\InMemoryMachineSkillRepository;

/**
 * spec: brief/client-app.md#задания-и-службы-в-приложении — the machines of a context: on the line or not, what is
 *       shared, the folder only to its holder, the skills given and waiting
 */
final class AppMachinesTest extends AsyncTestCase {
    private InMemoryMachineRepository $machines;
    private InMemoryMachineSkillRepository $skills;
    private AppMachines $panel;
    private Member $agentOwner;
    private Member $roman;
    private Machine $desk;

    protected function setUp(): void {
        parent::setUp();
        $this->machines = new InMemoryMachineRepository();
        $this->skills = new InMemoryMachineSkillRepository();
        $this->agentOwner = new Member(1, MemberType::Human, Role::admin(), 'Owner');
        $this->roman = new Member(5, MemberType::Human, Role::user(), 'Roman');
        $info = ['os' => 'windows', 'arch' => 'amd64', 'host' => 'desk', 'user' => 'r'];
        $desk = $this->machines->add(5, null, 'desk', Machine::TYPE_MACHINE, 'SHA256:' . str_repeat('a', 64), 'k', $info, Machine::ACTIVE, '5', null);
        $this->machines->seen($desk->id, 'mercurius-connect/v0.6.0', $info, ['skills', 'screen', 'files'], 'C:\\work', [30 => 'D:\\game']);
        $this->desk = $this->machines->byId($desk->id) ?? self::fail();
        $this->machines->add(9, 30, 'build', Machine::TYPE_MACHINE, 'SHA256:' . str_repeat('b', 64), 'k', $info, Machine::ACTIVE, '-100', null);
        $online = [$desk->id => true];
        $this->panel = new AppMachines(
            $this->machines,
            $this->skills,
            static fn(int $id): bool => $online[$id] ?? false,
            static fn(Member $m, string $context): bool => $m->isAgentOwner() || $context === 'member:' . $m->id || $context === 'project:30',
            static fn(int $id): string => 'member ' . $id,
        );
    }

    public function testThePrivateContextListsTheOwnMachinesWithTheirFolder(): void {
        $this->skills->replace($this->desk->id, 'work', [
            ['folder' => 'work', 'name' => 'lint', 'description' => '', 'hint' => '', 'sha256' => '', 'size' => 1, 'files' => 1, 'state' => 'ok', 'reason' => ''],
            ['folder' => 'work', 'name' => 'evil', 'description' => '', 'hint' => '', 'sha256' => '', 'size' => 1, 'files' => 1, 'state' => 'quarantine', 'reason' => ''],
        ]);
        $rows = $this->panel->list($this->roman, 'member:5');
        self::assertCount(1, $rows);
        $row = $rows[0];
        self::assertSame(['desk', 'windows', true, 'C:\\work', '', 1, 1], [$row['name'], $row['os'], $row['online'], $row['folder'], $row['holder'], $row['skills'], $row['skillsWaiting']]);
        self::assertSame(['screen', 'skills'], $row['shares']);
    }

    public function testAMachineIsOfTheContextItWasConnectedInAndOfItsProjects(): void {
        $m = new Machine(1, 2, null, 'pc', Machine::TYPE_MACHINE, 'f', 'k', $this->desk->info, [], Machine::ACTIVE, '1', null, '', null, '/w', [3 => '/p', 4 => '/q']);
        self::assertSame(['member:2', 'project:3', 'project:4'], AppMachines::contextsOf($m));
        $m = new Machine(1, 2, 3, 'pc', Machine::TYPE_MACHINE, 'f', 'k', $this->desk->info, [], Machine::ACTIVE, '1', null, '', null, '/w', [3 => '/p']);
        self::assertSame(['project:3'], AppMachines::contextsOf($m));
    }

    public function testInAProjectAnotherMembersFolderIsNotShown(): void {
        $rows = $this->panel->list($this->roman, 'project:30');
        $byName = array_column($rows, null, 'name');
        self::assertSame('D:\\game', $byName['desk']['folder'] ?? null, 'the own machine with the folder of the project');
        self::assertSame('', $byName['build']['folder'] ?? null, 'a path of another member is not shown');
        self::assertSame('member 9', $byName['build']['holder'] ?? null);
        self::assertFalse($byName['build']['online'] ?? true);
    }

    public function testAReaderOfTheProjectSeesOnlyTheirOwnMachines(): void {
        $panel = new AppMachines($this->machines, $this->skills, static fn(int $id): bool => false, static fn(Member $m, string $c): bool => true, static fn(int $id): string => '', static fn(Member $m, int $p): bool => false);
        self::assertSame(['desk'], array_column($panel->list($this->roman, 'project:30'), 'name'));
    }

    public function testAContextTheMemberDoesNotSeeIsRefused(): void {
        $this->expectException(AppChatError::class);
        $this->panel->list($this->roman, 'member:9');
    }

    public function testTheGlobalContextListsTheMachinesOutsideProjects(): void {
        $rows = $this->panel->list($this->agentOwner, 'global');
        self::assertSame(['desk'], array_column($rows, 'name'));
        self::assertSame('', $rows[0]['folder'] ?? null, 'the owner of the agent does not see the path of a member either');
    }
}
