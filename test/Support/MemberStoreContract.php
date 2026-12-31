<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Repository\MemberRepository;

/**
 * Behaviour of the member store, run on the in-memory fake locally and on PostgreSQL on the server.
 */
abstract class MemberStoreContract extends AsyncTestCase {
    protected MemberRepository $members;
    /** A channel identity unique to the test run, so PostgreSQL rows of earlier runs do not interfere. */
    protected string $externalId;

    public function testVisitorIsCreatedPendingAndOnlyOnce(): void {
        $visitor = $this->members->createVisitor('telegram', $this->externalId, 'Гость');

        self::assertSame(Role::reader(), $visitor->role);
        self::assertSame(MemberStatus::Pending, $visitor->status);
        self::assertSame($visitor->id, $this->members->createVisitor('telegram', $this->externalId, 'Гость')->id);
        self::assertSame($visitor->id, $this->members->findByMessengerAccount('telegram', $this->externalId)?->id);
        self::assertSame($this->externalId, $this->members->externalId($visitor->id, 'telegram'));
        self::assertNull($this->members->externalId($visitor->id, 'slack'));
    }

    /** spec: brief/client-app.md#места-мессенджеров-в-клиентском-приложении — a member writing into a place from the client app */
    public function testAMemberOfTheClientAppIsFoundInAPlaceOfTelegramOrSlack(): void {
        $member = $this->members->createVisitor('telegram', $this->externalId, 'Гость');
        $this->members->bindMessengerAccount($member->id, 'ws', 'p' . $member->id);
        $relayed = 'ws:p' . $member->id;

        self::assertSame($member->id, $this->members->findByMessengerAccount('telegram', $relayed)?->id);
        self::assertSame($member->id, $this->members->findByMessengerAccount('slack', $relayed)?->id);
        self::assertNull($this->members->findByMessengerAccount('ws', $relayed), 'the ws channel has its own accounts');
        self::assertNull($this->members->findByMessengerAccount('matrix', $relayed), 'only messengers whose ids cannot hold a colon');
        foreach (['ws:p0' . $member->id, 'ws:p' . $member->id . 'x', 'WS:p' . $member->id, ' ws:p' . $member->id, 'ws:p' . $member->id . "
"] as $forged) {
            self::assertNull($this->members->findByMessengerAccount('telegram', $forged), $forged);
        }
    }

    public function testAnotherActivePersonBecomesAnAgentOwner(): void {
        $agentOwner = $this->members->ensureAgentOwner('telegram', 'owner-' . $this->externalId, 'Владелец');
        $next = $this->members->createVisitor('telegram', $this->externalId, 'Второй');
        $this->members->decideVisitor($next->id, Role::user(), MemberStatus::Active);
        $agent = $this->members->createAgent('agent-' . $this->externalId, Role::user());
        $before = $this->members->countActivePeople(Role::agentOwnerRoles());
        try {
            self::assertFalse($this->members->addAgentOwner($agentOwner->id), 'already an owner');

            self::assertTrue($this->members->addAgentOwner($next->id));

            self::assertTrue($this->members->find($next->id)?->isAgentOwner());
            self::assertTrue($this->members->find($agentOwner->id)?->isAgentOwner(), 'nobody stops being an owner by it');
            self::assertSame($before + 1, $this->members->countActivePeople(Role::agentOwnerRoles()));

            self::assertTrue($this->members->addAgentOwner($agent->id), 'a member that is an agent owns as well');
            self::assertTrue($this->members->find($agent->id)?->isAgentOwner());
            self::assertContains($agent->id, array_map(static fn(\OpenCCK\Domain\Entity\Member $m): int => $m->id, $this->members->agentOwners()));
            self::assertSame($before + 1, $this->members->countActivePeople(Role::agentOwnerRoles()), 'the count is of people: an agent never stands for the last one');
        } finally {
            $this->members->setRole($agent->id, Role::user(), MemberStatus::Active);
            // the store is shared with other tests on the server
            $this->members->setRole($next->id, Role::user(), MemberStatus::Active);
        }
    }

    public function testTheLastAgentOwnerKeepsTheRole(): void {
        $agentOwner = $this->members->ensureAgentOwner('telegram', 'owner-' . $this->externalId, 'Владелец');
        $agent = $this->members->createAgent('agent-' . $this->externalId, Role::user());
        if ($this->members->countActivePeople(Role::agentOwnerRoles()) > 1) {
            self::markTestSkipped('the shared store has other owners');
        }

        self::assertNull($this->members->setRole($agentOwner->id, Role::user(), MemberStatus::Active));
        self::assertNull($this->members->setRole($agent->id, Role::admin(), MemberStatus::Active), 'a role alone makes no agent an owner: only /owner does');
        self::assertTrue($this->members->find($agentOwner->id)?->isAgentOwner());
    }

    public function testMembersAreFoundTogetherByTheirIds(): void {
        $one = $this->members->createVisitor('telegram', $this->externalId, 'Один');
        $two = $this->members->createVisitor('telegram', $this->externalId . '-2', 'Два');

        $found = $this->members->findMany([$two->id, $one->id, $one->id, 999_999_999]);

        self::assertSame([$one->id, $two->id], self::sortedKeys($found));
        self::assertSame('Два', $found[$two->id]->displayName);
        self::assertSame([], $this->members->findMany([]));
    }

    /**
     * @param array<int, mixed> $found
     * @return list<int>
     */
    private static function sortedKeys(array $found): array {
        $keys = array_keys($found);
        sort($keys);
        return $keys;
    }

    public function testVisitorIsDecidedOnce(): void {
        $visitor = $this->members->createVisitor('telegram', $this->externalId, 'Гость');

        $decided = $this->members->decideVisitor($visitor->id, Role::user(), MemberStatus::Active);
        self::assertNotNull($decided);
        self::assertSame(Role::user(), $decided->role);
        self::assertSame(MemberStatus::Active, $decided->status);
        self::assertNull($this->members->decideVisitor($visitor->id, Role::admin(), MemberStatus::Active));
        self::assertSame(Role::user(), $this->members->find($visitor->id)?->role);
    }

    public function testRejectedVisitorStaysRejected(): void {
        $visitor = $this->members->createVisitor('telegram', $this->externalId, null);

        $this->members->decideVisitor($visitor->id, Role::reader(), MemberStatus::Rejected);

        self::assertSame(MemberStatus::Rejected, $this->members->findByMessengerAccount('telegram', $this->externalId)?->status);
    }

    public function testMessengerAccountsAreOnePerChannel(): void {
        $visitor = $this->members->createVisitor('telegram', $this->externalId, 'Гость');
        $this->members->moveMessengerAccount('ws', 'w-' . $this->externalId, $visitor->id);

        self::assertSame(['telegram' => $this->externalId, 'ws' => 'w-' . $this->externalId], $this->members->messengerAccounts($visitor->id));
    }

    public function testMoveMessengerAccountTakesItFromAnother(): void {
        $first = $this->members->createVisitor('telegram', $this->externalId, 'Первый');
        $second = $this->members->createVisitor('telegram', 'second-' . $this->externalId, 'Второй');
        $this->members->moveMessengerAccount('ws', 'w-' . $this->externalId, $first->id);

        $this->members->moveMessengerAccount('ws', 'w-' . $this->externalId, $second->id);

        self::assertSame($second->id, $this->members->findByMessengerAccount('ws', 'w-' . $this->externalId)?->id);
        self::assertSame(['telegram' => $this->externalId], $this->members->messengerAccounts($first->id));
    }

    public function testTheMessengerWrittenFromLastComesFirst(): void {
        // spec: brief/channels.md#домашний-мессенджер — the main messenger of a person is the one they wrote from last
        $visitor = $this->members->createVisitor('telegram', $this->externalId, 'Гость');
        $this->members->moveMessengerAccount('slack', 's-' . $this->externalId, $visitor->id);
        self::assertSame([], $this->members->lastSeen($visitor->id), 'nobody wrote yet');

        $this->members->seen('telegram', $this->externalId, new \DateTimeImmutable('2026-12-05 10:00 UTC'));
        $this->members->seen('slack', 's-' . $this->externalId, new \DateTimeImmutable('2026-12-05 11:00 UTC'));
        self::assertSame(['slack', 'telegram'], $this->members->lastSeen($visitor->id));

        $this->members->seen('telegram', $this->externalId, new \DateTimeImmutable('2026-12-05 12:00 UTC'));
        self::assertSame(['telegram', 'slack'], $this->members->lastSeen($visitor->id));
        $this->members->seen('slack', 'nobody-' . $this->externalId, new \DateTimeImmutable('2026-12-05 13:00 UTC'));
        self::assertSame(['telegram', 'slack'], $this->members->lastSeen($visitor->id), 'an unknown account changes nothing');
    }

    public function testTheNameFollowsTheOnlyAccountOfAPerson(): void {
        // spec: brief/members.md#имя-участника
        $visitor = $this->members->createVisitor('telegram', $this->externalId, 'Кузнецов Александр');
        $at = new \DateTimeImmutable('2026-12-05 10:00 UTC');

        $this->members->seen('telegram', $this->externalId, $at, 'Александр Изотов');
        self::assertSame('Александр Изотов', $this->members->find($visitor->id)?->displayName);
        $this->members->seen('telegram', $this->externalId, $at, '  ');
        $this->members->seen('telegram', $this->externalId, $at);
        self::assertSame('Александр Изотов', $this->members->find($visitor->id)?->displayName, 'no name changes nothing');

        $this->members->moveMessengerAccount('slack', 's-' . $this->externalId, $visitor->id);
        $this->members->seen('slack', 's-' . $this->externalId, $at, 'aizotov');
        self::assertSame('Александр Изотов', $this->members->find($visitor->id)?->displayName, 'with two accounts no one of them names the person');
    }

    public function testTheLastMessengerAccountIsNotUnbound(): void {
        $visitor = $this->members->createVisitor('telegram', $this->externalId, 'Гость');
        $this->members->moveMessengerAccount('ws', 'w-' . $this->externalId, $visitor->id);

        self::assertFalse($this->members->unbindMessengerAccount($visitor->id, 'slack'), 'none there');
        self::assertTrue($this->members->unbindMessengerAccount($visitor->id, 'ws'));
        self::assertNull($this->members->findByMessengerAccount('ws', 'w-' . $this->externalId));
        self::assertFalse($this->members->unbindMessengerAccount($visitor->id, 'telegram'), 'the last one stays');
        self::assertSame($visitor->id, $this->members->findByMessengerAccount('telegram', $this->externalId)?->id);
    }
}
