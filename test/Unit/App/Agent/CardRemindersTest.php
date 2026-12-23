<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent;

use OpenCCK\App\Agent\CardReminders;
use OpenCCK\App\Service\AgentOwnersBroadcast;
use OpenCCK\Domain\Agent\Approval;
use OpenCCK\Domain\Agent\ApprovalStatus;
use OpenCCK\Test\Support\InMemoryAgentOwnerCardRepository;
use PHPUnit\Framework\TestCase;

/** Where the reminder of a card goes: to the people whose card is in the client app, in a messenger of theirs. */
final class CardRemindersTest extends TestCase {
    private InMemoryAgentOwnerCardRepository $copies;

    protected function setUp(): void {
        $this->copies = new InMemoryAgentOwnerCardRepository();
        \OpenCCK\App\Service\HomeMessenger::usePrefixes(['ws' => 'ws:', 'slack' => 'slack:']);
    }

    protected function tearDown(): void {
        \OpenCCK\App\Service\HomeMessenger::usePrefixes([]);
    }

    /**
     * @param list<string> $connected
     * @return list<string>
     */
    private function chats(?string $cardChat, ?string $cardMessage = '1', array $connected = ['telegram', 'ws', 'slack'], string $home = 'telegram'): array {
        $accounts = [1 => ['ws' => 'p1', 'telegram' => '42', 'slack' => 'U1', 'mcp' => 'm'], 2 => ['ws' => 'p2'], 3 => ['ws' => 'p3', 'slack' => 'U3']];
        $reminders = new CardReminders(
            static fn(int $member): array => $accounts[$member] ?? [],
            static fn(string $account): ?int => ['p1' => 1, 'p2' => 2, 'p3' => 3][$account] ?? null,
            $this->copies,
            $home,
            $connected,
        );
        return $reminders->chats(new Approval(5, 9, 'c1', 1, 'push', 'x', null, ApprovalStatus::Pending, null, $cardChat, $cardMessage));
    }

    public function testACardInAChatOfTheAppIsRemindedInTheHomeMessenger(): void {
        self::assertSame(['42'], $this->chats('ws:c5'));
        self::assertSame(['slack:U1'], $this->chats('ws:c5', home: 'slack'));
    }

    public function testAMessengerThatIsOffIsPassedOver(): void {
        self::assertSame(['slack:U1'], $this->chats('ws:c5', connected: ['ws', 'slack']));
        self::assertSame([], $this->chats('ws:c5', connected: ['ws']), 'mcp and the agent network are not where people read');
    }

    public function testACardThatIsAlreadyInAMessengerIsNotReminded(): void {
        self::assertSame([], $this->chats('42'));
        self::assertSame([], $this->chats(null));
    }

    public function testOfTheOwnersOnlyThoseWhoseCopyIsInTheAppAreReminded(): void {
        $card = $this->copies->create([['ws:p1', '3'], ['ws:p2', '4'], ['ws:p3', '5'], ['77', '6']]);

        self::assertSame(['42', 'slack:U3'], $this->chats(AgentOwnersBroadcast::AGENT_OWNERS, (string) $card));
    }
}
