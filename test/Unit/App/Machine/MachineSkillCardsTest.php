<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Machine;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Messenger\IncomingCallback;
use OpenCCK\App\Machine\MachineSkillCards;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Test\Support\FakeMessenger;
use OpenCCK\Test\Support\InMemoryMachineRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use Psr\Log\NullLogger;

/**
 * spec: brief/skills-mcp.md#согласие-и-проверка — no card asks the holder: they are told of skills that came, in their
 *       private chat, with where to turn them off; a button of a card of before only answers that it is old
 */
final class MachineSkillCardsTest extends AsyncTestCase {
    private FakeMessenger $messenger;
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
        $machines->seen($m->id, 'mercurius-connect/v0.6.0', $info, ['skills'], '/r/work', [30 => '/r/game']);
        $this->machine = $machines->byId($m->id) ?? self::fail();
        $this->messenger = new FakeMessenger();
        $this->cards = new MachineSkillCards($members, $this->messenger, 'telegram', new NullLogger());
    }

    public function testTheNewsGoesToThePrivateChatOfTheHolderWithoutButtons(): void {
        $this->cards->changed($this->machine, 'project:30', ['build', 'test']);
        $sent = array_values(array_filter($this->messenger->log, static fn(array $l): bool => $l[0] === 'send'));
        self::assertCount(1, $sent);
        self::assertSame('77', $sent[0][1], 'the private chat of the holder, not the group of the machine');
        self::assertStringContainsString('build, test', $sent[0][2]);
        self::assertStringContainsString('/skill', $sent[0][2], 'says where to turn a skill off');
        self::assertSame([], array_merge(...array_values($this->messenger->buttons)), 'no card');
    }

    public function testAButtonOfACardOfBeforeOnlySaysItIsOld(): void {
        $old = sprintf('mk:%d:w:y:%s', $this->machine->id, str_repeat('a', 12));
        self::assertTrue($this->cards->ownPress(new IncomingCallback('telegram', 'cb1', '77', 'u', null, '100', $old, 'u1')));
        $this->cards->handleCallback(new IncomingCallback('telegram', 'cb1', '77', 'u', null, '100', $old, 'u1'));
        self::assertSame('cb1', $this->messenger->answers[0][0]);
        self::assertStringContainsString('устарела', (string) $this->messenger->answers[0][1]);
        self::assertFalse($this->cards->ownPress(new IncomingCallback('telegram', 'cb2', '77', 'u', null, '100', 'mk:bad', 'u1')));
    }
}
