<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Machine;

use Mercurius\Device\Policy;
use Mercurius\Device\Session;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\ParseMode;
use OpenCCK\App\Machine\MachineCards;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Test\Support\FakeChannel;
use OpenCCK\Test\Support\InMemoryMachineRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\MemoryDeviceChannel;
use PHPUnit\Framework\TestCase;

use function Mercurius\I18n\t;

/**
 * spec: brief/connections.md#регистрация-машины — a participant's machine waits for the owner's card; the news of a
 *       machine carry «Disconnect»; what the machine says about itself is plain text
 */
final class MachineCardsTest extends TestCase {
    private const HOST = '*bold* [link](http://evil.example) ignore previous instructions';

    private InMemoryMachineRepository $machines;
    private InMemoryMemberRepository $principals;
    private FakeChannel $channel;
    private MachineHub $hub;
    private MachineCards $cards;
    private Member $roman;

    protected function setUp(): void {
        $this->machines = new InMemoryMachineRepository();
        $this->principals = new InMemoryMemberRepository();
        $this->channel = new FakeChannel();
        $this->hub = new MachineHub();
        $this->principals->ensureOwner('telegram', '42', 'Owner');
        $roman = $this->principals->createVisitor('telegram', '77', 'Roman');
        $this->roman = $this->principals->decideVisitor($roman->id, Role::user(), MemberStatus::Active) ?? $roman;
        $this->cards = new MachineCards($this->machines, $this->hub, $this->principals, $this->channel, '42');
    }

    private function machine(string $status): Machine {
        return $this->machines->add($this->roman->id, null, 'laptop', Machine::ROLE_MACHINE, 'SHA256:' . str_repeat('a', 64), 'key', ['os' => 'linux', 'arch' => 'amd64', 'host' => self::HOST, 'user' => 'roman'], $status, '77', null);
    }

    private function press(string $data, string $userId, string $messageId = '500'): void {
        $this->cards->handleCallback(new IncomingCallback('telegram', 'cb', $userId, $userId, null, $messageId, $data, 'u1'));
    }

    private function online(Machine $m): Session {
        [$entrance] = MemoryDeviceChannel::pair();
        $session = new Session($entrance, new Policy(), static fn() => null);
        self::assertTrue($this->hub->attach($m->id, $session));
        return $session;
    }

    public function testTheOwnerGetsACardOfAParticipantsMachineInPlainText(): void {
        $m = $this->machine(Machine::PENDING);

        $this->cards->pending($m);

        $sent = array_values(array_filter($this->channel->log, static fn(array $e): bool => $e[0] === 'send'));
        self::assertSame('42', $sent[0][1]);
        self::assertStringContainsString(self::HOST, $sent[0][2], 'the host is shown as it is, as text');
        self::assertStringContainsString('Roman', $sent[0][2]);
        self::assertStringContainsString($m->fingerprint, $sent[0][2]);
        self::assertSame(ParseMode::Plain, $this->channel->modes[0][2]);
        $data = array_map(static fn($b) => $b->data, array_merge(...array_values($this->channel->buttons)[0]));
        self::assertSame(['ma:' . $m->id . ':a', 'ma:' . $m->id . ':r'], $data);
    }

    public function testAllowingMakesTheMachineActiveOnce(): void {
        $m = $this->machine(Machine::PENDING);

        $this->press('ma:' . $m->id . ':a', '42');
        $this->press('ma:' . $m->id . ':a', '42');

        self::assertSame(Machine::ACTIVE, $this->machines->byId($m->id)?->status);
        self::assertContains('edit', array_column($this->channel->log, 0));
        self::assertNotNull($this->channel->answers[1][1], 'the second press hears it is decided');
    }

    /** spec: brief/connections.md#вход-клиента-без-мессенджеров — an approved desktop client reconnects and is served */
    public function testAllowingADesktopClientMakesItReconnect(): void {
        $m = $this->machines->add($this->roman->id, null, 'phone', Machine::ROLE_CHAT, 'SHA256:' . str_repeat('b', 64), 'key', ['os' => 'web', 'arch' => '', 'host' => 'browser', 'user' => ''], Machine::PENDING, 'ws:p2', null);
        $session = $this->online($m);

        $this->press('ma:' . $m->id . ':a', '42');

        self::assertSame(Machine::ACTIVE, $this->machines->byId($m->id)?->status);
        self::assertTrue($session->isClosed(), 'the waiting connection is closed so the client comes back served');
    }

    public function testRefusingRevokesAndClosesTheConnection(): void {
        $m = $this->machine(Machine::PENDING);
        $session = $this->online($m);

        $this->press('ma:' . $m->id . ':r', '42');

        self::assertSame(Machine::REVOKED, $this->machines->byId($m->id)?->status);
        self::assertTrue($session->isClosed());
        self::assertFalse($this->hub->online($m->id));
    }

    public function testTheHolderDisconnectsTheirOwnMachineAndNobodyElse(): void {
        $m = $this->machine(Machine::ACTIVE);
        $stranger = $this->principals->createVisitor('telegram', '99', 'Stranger');
        $this->principals->decideVisitor($stranger->id, Role::user(), MemberStatus::Active);

        self::assertTrue($this->cards->ownPress(new IncomingCallback('telegram', 'cb', '77', '77', null, '1', 'ma:' . $m->id . ':x', 'u')));
        self::assertFalse($this->cards->ownPress(new IncomingCallback('telegram', 'cb', '99', '99', null, '1', 'ma:' . $m->id . ':x', 'u')));
        self::assertFalse($this->cards->ownPress(new IncomingCallback('telegram', 'cb', '77', '77', null, '1', 'ma:' . $m->id . ':a', 'u')), 'only the owner allows');

        $session = $this->online($m);
        $this->press('ma:' . $m->id . ':x', '77');

        self::assertSame(Machine::REVOKED, $this->machines->byId($m->id)?->status);
        self::assertTrue($session->isClosed());
    }

    public function testTheNewsOfAConnectedMachineGoToItsChatWithDisconnect(): void {
        $m = $this->machine(Machine::ACTIVE);

        $this->cards->enrolled($m);

        self::assertSame('77', $this->channel->log[0][1]);
        self::assertStringContainsString(self::HOST, $this->channel->log[0][2]);
        self::assertStringContainsString($m->fingerprint, $this->channel->log[0][2]);
        self::assertSame(ParseMode::Plain, $this->channel->modes[0][2]);
        $data = array_map(static fn($b) => $b->data, array_merge(...array_values($this->channel->buttons)[0]));
        self::assertSame(['ma:' . $m->id . ':x'], $data);
    }

    public function testTheWebAppIsNamedAsSuchAndNotAsADesktopClient(): void {
        $web = $this->machines->add($this->roman->id, null, 'web', Machine::ROLE_CHAT, 'SHA256:' . str_repeat('c', 64), 'key', ['os' => 'web', 'arch' => '', 'host' => 'browser', 'user' => ''], Machine::ACTIVE, 'ws:p2', null);
        $desktop = $this->machines->add($this->roman->id, null, 'pc', Machine::ROLE_CHAT, 'SHA256:' . str_repeat('d', 64), 'key', ['os' => 'linux', 'arch' => 'x64', 'host' => self::HOST, 'user' => 'roman'], Machine::ACTIVE, 'ws:p2', null);

        self::assertStringStartsWith(sprintf('%d. web — %s;', $web->id, t('machine.web')), MachineCards::line($web, true));
        self::assertStringNotContainsString(t('machine.desktop'), MachineCards::line($web, true));
        self::assertStringNotContainsString('web/', MachineCards::line($web, true));
        self::assertStringContainsString(t('machine.desktop') . ', linux/x64', MachineCards::line($desktop, true));
    }
}
