<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Machine;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Messenger\IncomingCallback;
use OpenCCK\App\Machine\MachineFiles;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\App\Machine\MachineSkillCards;
use OpenCCK\App\Machine\MachineSkills;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Test\Support\FakeMessenger;
use OpenCCK\Test\Support\InMemoryMachineRepository;
use OpenCCK\Test\Support\InMemoryMachineSkillRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use Psr\Log\NullLogger;

/**
 * spec: brief/skills-mcp.md#согласие-и-проверка — the holder of the machine, and only they, says yes to the skills of a
 *       folder, in their private chat
 */
final class MachineSkillCardsTest extends AsyncTestCase {
    private FakeMessenger $messenger;
    private InMemoryMachineSkillRepository $list;
    private MachineSkills $skills;
    private MachineSkillCards $cards;
    private Machine $machine;

    protected function setUp(): void {
        parent::setUp();
        $members = new InMemoryMemberRepository();
        $members->ensureAgentOwner('telegram', '42', 'Owner');
        $roman = $members->createVisitor('telegram', '77', 'Roman');
        $roman = $members->decideVisitor($roman->id, Role::user(), MemberStatus::Active) ?? $roman;
        $machines = new InMemoryMachineRepository();
        $info = ['os' => 'linux', 'arch' => 'amd64', 'host' => 'pc', 'user' => 'r'];
        $m = $machines->add($roman->id, 30, 'pc', Machine::TYPE_MACHINE, 'SHA256:' . str_repeat('c', 64), 'k', $info, Machine::ACTIVE, '-100', null);
        $machines->seen($m->id, 'c', $info, ['skills'], '/r/work', [30 => '/r/game']);
        $this->machine = $machines->byId($m->id) ?? self::fail();
        $this->list = new InMemoryMachineSkillRepository();
        $hub = new MachineHub();
        $this->skills = new MachineSkills($this->list, $machines, $hub, new MachineFiles($hub, new NullLogger()), new NullLogger());
        $this->messenger = new FakeMessenger();
        $this->cards = new MachineSkillCards($this->skills, $machines, $members, $this->messenger, 'telegram', new NullLogger());
    }

    private function data(string $folder, string $path, string $choice): string {
        return sprintf('mk:%d:%s:%s:%s', $this->machine->id, $folder, $choice, substr(MachineSkills::print($this->machine, $path), 0, 12));
    }

    private function press(string $user, string $data): IncomingCallback {
        return new IncomingCallback('telegram', 'cb' . random_int(1, 1_000_000), '77', $user, null, '100', $data, 'u1');
    }

    public function testTheCardGoesToThePrivateChatOfTheHolder(): void {
        $this->cards->ask($this->machine, 'project:30', ['build', 'test']);
        $sent = $this->messenger->log[0] ?? null;
        self::assertNotNull($sent);
        self::assertSame('77', $sent[1], 'the private chat, not the group of the project where the machine was connected');
        self::assertStringContainsString('build, test', $sent[2]);
        $buttons = $this->messenger->buttons['100'] ?? [];
        self::assertSame('mk:' . $this->machine->id . ':p30:y:' . substr(MachineSkills::print($this->machine, '/r/game'), 0, 12), $buttons[0][0]->data ?? null);
    }

    public function testOnlyTheHolderDecides(): void {
        $owner = $this->press('42', $this->data('w', '/r/work', 'y'));
        self::assertFalse($this->cards->ownPress($owner));
        $this->cards->handleCallback($owner);
        self::assertNull($this->skills->consent($this->machine, 'work'), 'the owner of the agent does not decide for the holder');

        $holder = $this->press('77', $this->data('w', '/r/work', 'y'));
        self::assertTrue($this->cards->ownPress($holder));
        $this->cards->handleCallback($holder);
        self::assertSame(MachineSkills::YES, $this->skills->consent($this->machine, 'work'));

        $this->cards->handleCallback($this->press('77', $this->data('w', '/r/work', 'n')));
        self::assertSame(MachineSkills::NO, $this->skills->consent($this->machine, 'work'), 'the button of the news turns the folder off');
    }

    /** a card sent for one path of a folder decides nothing once the folder moved */
    public function testACardOfAnOldPathDecidesNothing(): void {
        $this->cards->handleCallback($this->press('77', $this->data('p30', '/r/old-game', 'y')));
        self::assertNull($this->skills->consent($this->machine, 'project:30'));
    }

    public function testAFolderTheMachineDoesNotNameIsNotDecided(): void {
        $this->cards->handleCallback($this->press('77', $this->data('p99', '', 'y')));
        self::assertNull($this->skills->consent($this->machine, 'project:99'));
        self::assertSame([], $this->list->consents);
    }
}
