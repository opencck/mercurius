<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use Amp\PHPUnit\AsyncTestCase;
use DateTimeImmutable;
use OpenCCK\Domain\Agent\ApprovalStatus;
use OpenCCK\Domain\Repository\ApprovalRepository;

use function Amp\async;
use function Amp\Future\await;

/**
 * Behaviour of the approval store, run on the in-memory fake locally and on PostgreSQL on the server.
 */
abstract class ApprovalStoreContract extends AsyncTestCase {
    protected ApprovalRepository $approvals;
    protected int $runId;
    protected int $memberId;
    protected int $conversationId;

    private function create(string $callId = 'c1', string $expires = '+30 minutes'): int {
        return $this->approvals->create($this->runId, $callId, $this->memberId, 'run_command', 'git push', 'git-push:origin', new DateTimeImmutable($expires))->id;
    }

    public function testAnApprovalKnowsWhenItsCardWasAskedFor(): void {
        // spec: brief/operations.md#шаги-и-хранение — the approval step lasts from the card to the decision
        $before = time() - 5;
        $decided = $this->approvals->decide($this->create('c1'), ApprovalStatus::Approved, null, null);

        $created = $decided?->createdAt;
        self::assertNotNull($created);
        self::assertGreaterThanOrEqual($before, $created->getTimestamp());
        self::assertLessThanOrEqual(time() + 5, $created->getTimestamp());
    }

    public function testAReminderIsTakenOnceAndOnlyWhileTheCardWaits(): void {
        // spec: brief/agent-loop.md#напоминание-о-карточке — one reminder a card, none for a decided one
        $waits = $this->create('c1');
        $decided = $this->create('c2');
        $later = $this->create('c3');
        $rows = [[['Да', 'ap:1:a'], ['Нет', 'ap:1:d']]];
        $this->approvals->remindAt($waits, new DateTimeImmutable('-1 second'), 'текст карточки', $rows);
        $this->approvals->remindAt($decided, new DateTimeImmutable('-1 second'), 'x', []);
        $this->approvals->remindAt($later, new DateTimeImmutable('+5 minutes'), 'x', []);
        $this->approvals->decide($decided, ApprovalStatus::Denied, 'нет', $this->memberId);

        $due = $this->approvals->takeReminders(new DateTimeImmutable());

        self::assertCount(1, $due);
        self::assertSame([$waits, 'текст карточки', $rows], [$due[0][0]->id, $due[0][1], $due[0][2]]);
        self::assertSame([], $this->approvals->takeReminders(new DateTimeImmutable()), 'taken once');
    }

    public function testTheSentRemindersOfACardAreKept(): void {
        $id = $this->create('c1');
        self::assertSame([], $this->approvals->reminders($id));

        $this->approvals->addReminder($id, '42', '7');
        $this->approvals->addReminder($id, 'slack:U1', '1.2');

        self::assertSame([['42', '7'], ['slack:U1', '1.2']], $this->approvals->reminders($id));
    }

    public function testRefusalsInARowAreCountedUntilAnApproval(): void {
        $since = new DateTimeImmutable('-1 day');
        $first = $this->create('c1');
        $this->approvals->decide($first, ApprovalStatus::Approved, null, null);
        foreach (['c2', 'c3'] as $call) {
            $this->approvals->decide($this->create($call), ApprovalStatus::Denied, 'нет', $this->memberId);
        }
        $this->create('c4');

        self::assertSame(2, $this->approvals->deniedInARow($this->memberId, 'git push', $since), 'a pending one and the approval before do not count');
        self::assertSame(0, $this->approvals->deniedInARow($this->memberId, 'git push --force', $since), 'another action is another streak');
    }

    public function testOnlyRefusalsOfAPersonAreCounted(): void {
        $since = new DateTimeImmutable('-1 day');
        $this->approvals->decide($this->create('c1'), ApprovalStatus::Denied, 'нет', $this->memberId);
        // spec: brief/agent-loop.md#три-отказа-подряд — a card that did not reach the owner is not their refusal
        foreach (['c2', 'c3', 'c4'] as $call) {
            $this->approvals->decide($this->create($call), ApprovalStatus::Denied, 'карточка не дошла', null);
        }
        self::assertSame(1, $this->approvals->deniedInARow($this->memberId, 'git push', $since), 'automatic refusals neither count nor break the streak');
    }

    public function testCreatedApprovalIsPending(): void {
        $id = $this->create();
        $approval = $this->approvals->find($id);

        self::assertNotNull($approval);
        self::assertSame(ApprovalStatus::Pending, $approval->status);
        self::assertSame('git-push:origin', $approval->grantKey);
        self::assertSame($id, $this->approvals->forCall($this->runId, 'c1')?->id);
        self::assertSame($id, $this->approvals->pendingForRun($this->runId)?->id);
    }

    public function testDecisionIsTakenOnce(): void {
        $id = $this->create();
        $results = await([
            async(fn() => $this->approvals->decide($id, ApprovalStatus::Approved, null, $this->memberId)),
            async(fn() => $this->approvals->decide($id, ApprovalStatus::Denied, 'нет', $this->memberId)),
        ]);

        self::assertCount(1, array_filter($results, static fn($r) => $r !== null));
        self::assertNull($this->approvals->pendingForRun($this->runId));
    }

    public function testExpiredCardCannotBeApprovedOnlyExpired(): void {
        $id = $this->create('c1', '-1 minute');

        self::assertNull($this->approvals->decide($id, ApprovalStatus::Approved, null, $this->memberId));
        self::assertNull($this->approvals->decide($id, ApprovalStatus::Denied, 'нет', $this->memberId));
        self::assertSame(ApprovalStatus::Expired, $this->approvals->decide($id, ApprovalStatus::Expired, null, null)?->status);
    }

    public function testDueListsOnlyExpiredPending(): void {
        $old = $this->create('c1', '-1 minute');
        $this->create('c2', '+30 minutes');

        self::assertSame([$old], array_map(static fn($a) => $a->id, $this->approvals->due(new DateTimeImmutable())));
    }

    public function testCardIsKept(): void {
        $id = $this->create();
        $this->approvals->setCard($id, '42', '100');

        self::assertSame('100', $this->approvals->find($id)?->cardMessageId);
    }

    public function testGrantsAreAddedOnceAndRevoked(): void {
        self::assertFalse($this->approvals->hasGrant($this->memberId, 'git-push:origin'));
        $this->approvals->addGrant($this->memberId, 'git-push:origin');
        $this->approvals->addGrant($this->memberId, 'git-push:origin');

        self::assertTrue($this->approvals->hasGrant($this->memberId, 'git-push:origin'));
        $grants = $this->approvals->grants($this->memberId);
        self::assertCount(1, $grants);
        self::assertSame('git-push:origin', $this->approvals->revokeGrant($grants[0]->id)?->key);
        self::assertFalse($this->approvals->hasGrant($this->memberId, 'git-push:origin'));
        self::assertNull($this->approvals->revokeGrant($grants[0]->id));
    }

    public function testAGrantHasATermAndALevel(): void {
        // spec: brief/agent-loop.md#разрешения-навсегда — for a conversation or for good; after outside data only a grant given for that
        $this->approvals->addGrant($this->memberId, 'http:POST a.example.com');
        self::assertNotNull($this->approvals->grantFor($this->memberId, ['x', 'http:POST a.example.com'], null, false));
        self::assertNull($this->approvals->grantFor($this->memberId, ['http:POST a.example.com'], null, true), 'an ordinary grant does not work after outside data');

        $this->approvals->addGrant($this->memberId, 'http:POST a.example.com', null, true);
        $grant = $this->approvals->grantFor($this->memberId, ['http:POST a.example.com'], null, true);
        self::assertNotNull($grant, 'the same grant was widened');
        self::assertCount(1, $this->approvals->grants($this->memberId));
        $this->approvals->useGrant($grant->id);
        self::assertSame(1, $this->approvals->grants($this->memberId)[0]->uses);
        // spec: brief/agent-loop.md#список-разрешений — the words of a grant are kept once and stay
        $this->approvals->addGrant($this->memberId, 'ssh:v2:base:abc', null, false, 'ssh base: docker ps');
        $this->approvals->addGrant($this->memberId, 'ssh:v2:base:abc', null, false, 'other words');
        $kept = $this->approvals->grantFor($this->memberId, ['ssh:v2:base:abc'], null, false);
        self::assertNotNull($kept);
        self::assertSame('ssh base: docker ps', $kept->label);
        self::assertNotNull($kept->createdAt);
        self::assertSame(1, $this->approvals->revokeGrants('ssh:'));

        self::assertSame(1, $this->approvals->revokeGrants('http:POST'));
        self::assertSame([], $this->approvals->grants($this->memberId));
    }

    public function testTheListOfLackingGrantsOfAnAreaIsOneAndDecidedOnce(): void {
        // spec: brief/scheduler.md#разрешения-задания
        $this->approvals->noteNeed('job:5', $this->memberId, 'http:POST a.example.com', 'POST a.example.com');
        $this->approvals->noteNeed('job:5', $this->memberId, 'http:POST a.example.com', 'POST a.example.com');
        $this->approvals->noteNeed('job:5', $this->memberId, 'ssh-any:base', 'команды на base');

        $needs = $this->approvals->needs('job:5');
        self::assertNotNull($needs);
        self::assertSame(['http:POST a.example.com', 'ssh-any:base'], array_column($needs->items, 'key'));
        $this->approvals->setNeedsCard($needs->id, '42', '7', 2);
        $carded = $this->approvals->findNeeds($needs->id);
        self::assertNotNull($carded);
        self::assertSame('7', $carded->cardMessageId);
        self::assertSame(2, $carded->shown);
        self::assertSame('granted', $this->approvals->closeNeeds($needs->id, 'granted')?->status);
        self::assertNull($this->approvals->closeNeeds($needs->id, 'denied'));
        self::assertNull($this->approvals->needs('job:5'));
    }

    public function testABanIsKeptOnceAndLifted(): void {
        // spec: brief/agent-loop.md#запреты
        $ban = $this->approvals->addBan($this->memberId, '', 'ssh:v1:prod:*', 'команды на prod', $this->memberId);
        $again = $this->approvals->addBan($this->memberId, '', 'ssh:v1:prod:*', null, null);
        $scope = $this->approvals->addBan(null, 'project:4', 'tool:push', null, null);

        self::assertSame($ban->id, $again->id, 'the same ban is kept once');
        self::assertSame(['ssh:v1:prod:*', 'tool:push'], array_map(static fn(\OpenCCK\Domain\Agent\Ban $b): string => $b->key, $this->approvals->bans()));
        self::assertSame('команды на prod', $this->approvals->bans()[0]->label);
        self::assertSame('project:4', $scope->scope);
        self::assertSame($ban->id, $this->approvals->removeBan($ban->id)?->id);
        self::assertNull($this->approvals->removeBan($ban->id), 'lifted once');
        self::assertCount(1, $this->approvals->bans());
    }
}
