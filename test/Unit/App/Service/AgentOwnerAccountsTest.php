<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use OpenCCK\App\Service\HomeMessenger;
use OpenCCK\App\Service\AgentOwnerAccounts;
use OpenCCK\App\Service\AgentOwnerDirectory;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryMemberMerge;
use PHPUnit\Framework\TestCase;

/**
 * spec: brief/participants.md#связь-аккаунтов — the accounts from .env are the owner's; the owner is reached
 * through any linked account
 */
final class AgentOwnerAccountsTest extends TestCase {
    protected function tearDown(): void {
        HomeMessenger::usePrefixes([]);
    }

    public function testEachAccountIsAnAgentOwnerOfItsOwnUntilLinked(): void {
        $members = new InMemoryMemberRepository();
        $agentOwner = (new AgentOwnerAccounts(['telegram' => '42', 'slack' => 'U1', 'ws' => '']))->ensure($members, new InMemoryMemberMerge($members));

        self::assertNotNull($agentOwner);
        self::assertSame(['telegram' => '42'], $members->messengerAccounts($agentOwner->id), 'the first account is the member returned');
        $second = $members->findByMessengerAccount('slack', 'U1');
        self::assertNotNull($second);
        self::assertNotSame($agentOwner->id, $second->id, 'two accounts are two owners until /link joins them');
        self::assertTrue($second->isAgentOwner());
    }

    public function testAVisitorHoldingTheAccountBecomesAnAgentOwner(): void {
        $members = new InMemoryMemberRepository();
        $visitor = $members->createVisitor('slack', 'U1', 'Кто-то');
        $merge = new InMemoryMemberMerge($members);

        (new AgentOwnerAccounts(['telegram' => '42', 'slack' => 'U1']))->ensure($members, $merge);

        self::assertSame([], $merge->merged);
        $holder = $members->findByMessengerAccount('slack', 'U1');
        self::assertNotNull($holder);
        self::assertSame($visitor->id, $holder->id);
        self::assertTrue($holder->isAgentOwner());
    }

    public function testAnAgentOwnerIsWrittenToWhereTheyWroteLast(): void {
        HomeMessenger::usePrefixes(['slack' => 'slack:']);
        $members = new InMemoryMemberRepository();
        $agentOwner = $members->ensureAgentOwner('telegram', '42', 'Owner');
        $members->moveMessengerAccount('slack', 'U1', $agentOwner->id);
        $directory = new AgentOwnerDirectory($members, 'telegram', '42');
        self::assertSame(['42'], $directory->chatIds(), 'before anyone wrote — the home channel');

        $members->seen('slack', 'U1', new \DateTimeImmutable('2026-12-05 11:00 UTC'));
        self::assertSame(['slack:U1'], $directory->chatIds());
        self::assertSame('slack:U1', $directory->chatId());

        $members->seen('telegram', '42', new \DateTimeImmutable('2026-12-05 12:00 UTC'));
        self::assertSame(['42'], $directory->chatIds());
    }

    public function testTwoAgentOwnersAreEachWrittenToInTheirOwnMessenger(): void {
        HomeMessenger::usePrefixes(['slack' => 'slack:']);
        $members = new InMemoryMemberRepository();
        (new AgentOwnerAccounts(['telegram' => '42', 'slack' => 'U1']))->ensure($members, new InMemoryMemberMerge($members));

        self::assertSame(['42', 'slack:U1'], (new AgentOwnerDirectory($members, 'telegram', '42'))->chatIds());
    }

    public function testAnAgentOwnerPressFromAnyMessenger(): void {
        $members = new InMemoryMemberRepository();
        $agentOwner = $members->ensureAgentOwner('telegram', '42', 'Owner');
        $members->moveMessengerAccount('slack', 'U1', $agentOwner->id);
        $directory = new AgentOwnerDirectory($members, 'telegram', '42');

        self::assertTrue($directory->isAgentOwnerAccount('U1'));
        self::assertTrue($directory->isAgentOwnerAccount('42'));
        self::assertFalse($directory->isAgentOwnerAccount('U2'));
        self::assertSame('Owner', $directory->nameOf('U1'));
    }

    public function testTheHomeChatFollowsTheHomeChannel(): void {
        HomeMessenger::usePrefixes(['ws' => 'ws:']);
        $members = new InMemoryMemberRepository();
        $agentOwner = $members->ensureAgentOwner('telegram', '42', 'Owner');
        $members->moveMessengerAccount('ws', 'p' . $agentOwner->id, $agentOwner->id);
        $directory = new AgentOwnerDirectory($members, 'telegram', '42');

        $directory->useHome('ws', null);
        self::assertSame('ws:p' . $agentOwner->id, $directory->chatId());
        self::assertSame(['ws:p' . $agentOwner->id], $directory->chatIds());

        $members->unbindMessengerAccount($agentOwner->id, 'ws');
        self::assertSame('42', $directory->chatId(), 'no account at home — the configured one');
    }
}
