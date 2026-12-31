<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Messenger\IncomingCallback;
use OpenCCK\App\Service\AgentOwnerDirectory;
use OpenCCK\App\Service\AgentOwnershipTransfer;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\FakeMessenger;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use Psr\Log\NullLogger;

/**
 * /owner <number> shows a card; the press passes ownership on, the card can be cancelled and goes stale.
 *
 * spec: brief/members.md#несколько-пользователей
 */
final class AgentOwnershipTransferTest extends AsyncTestCase {
    private InMemoryMemberRepository $members;
    private FakeMessenger $messenger;
    private AgentOwnerDirectory $agentOwner;
    private AgentOwnershipTransfer $transfer;
    private int $now = 1_000_000;

    protected function setUp(): void {
        parent::setUp();
        $this->members = new InMemoryMemberRepository();
        $this->members->ensureAgentOwner('telegram', '100', 'Первый');
        $next = $this->members->createVisitor('telegram', '200', 'Второй');
        $this->members->decideVisitor($next->id, Role::user(), MemberStatus::Active);
        $this->messenger = new FakeMessenger();
        $this->agentOwner = new AgentOwnerDirectory($this->members, 'telegram', '100');
        $this->transfer = new AgentOwnershipTransfer($this->members, $this->messenger, $this->agentOwner, new NullLogger(), fn(): int => $this->now);
    }

    /** The data of the last button of the given text on the card. */
    private function button(string $label): string {
        $last = end($this->messenger->buttons);
        foreach ($last === false ? [] : $last as $row) {
            foreach ($row as $button) {
                if ($button->text === $label) {
                    return $button->data;
                }
            }
        }
        self::fail('no button ' . $label);
    }

    private function press(string $data): void {
        $this->transfer->handleCallback(new IncomingCallback('telegram', 'cb', '100', '100', null, '7', $data, 'u'));
    }

    public function testAgentOwnerCommandAddsAdmin(): void {
        $first = $this->agentOwner->member();
        self::assertNotNull($first);
        self::assertSame(\Mercurius\I18n\t('agent_ownership.usage'), $this->transfer->ask($first, '100', ''));
        self::assertSame(\Mercurius\I18n\t('agent_ownership.not_eligible'), $this->transfer->ask($first, '100', (string) $first->id));
        self::assertNull($this->transfer->ask($first, '100', '2'));

        $this->press($this->button(\Mercurius\I18n\t('agent_ownership.confirm')));

        self::assertSame(Role::admin(), $this->members->find(2)?->role);
        self::assertSame(Role::admin(), $this->members->find($first->id)?->role, 'the one who asked stays an owner');
        self::assertSame(\Mercurius\I18n\t('agent_ownership.not_eligible'), $this->transfer->ask($first, '100', '2'), 'already an owner');
        self::assertContains(['200', \Mercurius\I18n\t('agent_ownership.welcome')], array_map(static fn(array $e): array => [$e[1], $e[2]], array_filter($this->messenger->log, static fn(array $e): bool => $e[0] === 'send')));
    }

    public function testAnAgentBecomesAnOwnerAndItsNameOpensNothingToAPersonWithTheSameId(): void {
        $agent = $this->members->createAgent('300', Role::user());
        $first = $this->agentOwner->member();
        self::assertNotNull($first);
        self::assertNull($this->transfer->ask($first, '100', (string) $agent->id));
        self::assertStringContainsString(sprintf(\Mercurius\I18n\t('agent_ownership.card_agent'), $agent->id, '300'), $this->messenger->log[array_key_last($this->messenger->log)][2]);

        $this->press($this->button(\Mercurius\I18n\t('agent_ownership.confirm')));

        self::assertTrue($this->members->find($agent->id)?->isAgentOwner());
        self::assertTrue($this->agentOwner->isAgentOwnerAccount('p' . $agent->id));
        self::assertFalse($this->agentOwner->isAgentOwnerAccount('300'), 'a person of a messenger whose id is the name of the agent');
        self::assertSame($first->id, $this->agentOwner->member()?->id, 'what belongs to the first owner stays with a person');
    }

    public function testANewAgentOwnerOfSlackIsWelcomedInTheirSlackChat(): void {
        \OpenCCK\App\Service\HomeMessenger::usePrefixes(['slack' => 'slack:']);
        try {
            $next = $this->members->createVisitor('slack', 'U300', 'Третий');
            $this->members->decideVisitor($next->id, Role::user(), MemberStatus::Active);
            $first = $this->agentOwner->member();
            self::assertNotNull($first);
            self::assertNull($this->transfer->ask($first, '100', (string) $next->id));

            $this->press($this->button(\Mercurius\I18n\t('agent_ownership.confirm')));

            self::assertSame(Role::admin(), $this->members->find($next->id)?->role);
            self::assertContains(['slack:U300', \Mercurius\I18n\t('agent_ownership.welcome')], array_map(static fn(array $e): array => [$e[1], $e[2]], array_filter($this->messenger->log, static fn(array $e): bool => $e[0] === 'send')));
        } finally {
            \OpenCCK\App\Service\HomeMessenger::usePrefixes([]);
        }
    }

    public function testTheCommandIsTheAgentOwnersAndOnlyInTheirPrivateChat(): void {
        $stack = new \OpenCCK\Test\Support\AgentStack();
        $agentOwner = $stack->members->ensureAgentOwner('telegram', '42', 'Владелец');
        $directory = new AgentOwnerDirectory($stack->members, 'telegram', '42');
        $stack->chat->useAgentOwnership(new AgentOwnershipTransfer($stack->members, $stack->messenger, $directory, new NullLogger()));

        $stack->sayInGroup('/owner 2');
        $stack->say('/owner');

        $sent = $stack->messenger->texts('send');
        self::assertContains(\Mercurius\I18n\t(\OpenCCK\App\Service\ChatService::PRIVATE_ONLY), $sent);
        self::assertContains(\Mercurius\I18n\t('agent_ownership.usage'), $sent);
        self::assertSame($agentOwner->id, $stack->members->agentOwner()?->id);
    }

    public function testACancelledOrStaleCardPassesNothing(): void {
        $first = $this->agentOwner->member();
        self::assertNotNull($first);
        $this->transfer->ask($first, '100', '2');
        $this->press($this->button(\Mercurius\I18n\t('agent_ownership.cancel')));
        $this->transfer->ask($first, '100', '2');
        $confirm = $this->button(\Mercurius\I18n\t('agent_ownership.confirm'));
        $this->now += 601;
        $this->press($confirm);

        self::assertSame($first->id, $this->members->agentOwner()?->id);
        self::assertSame([\Mercurius\I18n\t('agent_ownership.cancelled'), \Mercurius\I18n\t('agent_ownership.expired')], array_column($this->messenger->answers, 1));
    }

    public function testAnAgentOwnerGetsTheRoleThatHoldsAgentOwner(): void {
        Role::define('chief', '', 5, [\OpenCCK\Domain\Entity\Permission::Owner]);
        Role::define('admin', '', 10, [\OpenCCK\Domain\Entity\Permission::Tools]);
        try {
            self::assertTrue($this->members->addAgentOwner(2));
            self::assertTrue($this->members->find(2)?->isAgentOwner(), 'admin without owner is not enough');
        } finally {
            Role::reset();
        }
    }

}
