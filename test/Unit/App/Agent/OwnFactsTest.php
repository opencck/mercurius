<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Messenger\IncomingCallback;
use OpenCCK\App\Agent\CallbackRouter;
use OpenCCK\App\Agent\MemoryCards;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use Mercurius\Memory\App\Audience;
use Mercurius\Memory\App\MemoryProposals;
use Mercurius\Memory\Domain\ContentScreen;
use Mercurius\Memory\Domain\TextAnalyzer;
use OpenCCK\Test\Support\FakeMessenger;
use Mercurius\Memory\Infrastructure\InMemoryMemoryStore;
use OpenCCK\Test\Support\InMemoryMemberRepository;

/**
 * A member approves the facts of their own memory: the card goes to their private chat and their press decides
 * it; another member cannot, the owner still can. Facts of the owner's memory stay with the owner.
 *
 * spec: brief/participants.md#несколько-пользователей — a member approves their own facts
 */
final class OwnFactsTest extends AsyncTestCase {
    public function testAMemberDecidesAProposalOfTheirOwnMemory(): void {
        $members = new InMemoryMemberRepository();
        $agentOwner = $members->ensureAgentOwner('telegram', '42', 'Owner');
        $vasya = $members->createVisitor('telegram', '77', 'Вася');
        $members->decideVisitor($vasya->id, Role::user(), MemberStatus::Active);
        $petya = $members->createVisitor('telegram', '88', 'Петя');
        $members->decideVisitor($petya->id, Role::user(), MemberStatus::Active);
        $store = new InMemoryMemoryStore();
        $memoryProposals = new MemoryProposals($store, new TextAnalyzer(), new ContentScreen(), 'k');
        $messenger = new FakeMessenger(4096);
        $cards = new MemoryCards($memoryProposals, $store, $messenger, '42', $members);
        $router = new CallbackRouter($messenger, '42', [MemoryCards::PREFIX => $cards, MemoryCards::FORGET => $cards], openPrefixes: [MemoryCards::PREFIX, MemoryCards::FORGET]);

        // a new fact is written at once; the notice goes to the one whose memory it is, and they may forget it
        $own = $memoryProposals->propose('add', null, 'Вася пьёт чай без сахара', 'сказал сам', [Audience::member($vasya->id)], $vasya->id, null);
        $cards->show($own);
        self::assertSame('77', $messenger->log[0][1] ?? null, 'the notice goes to Vasya, not the owner');
        $factId = (int) $own->factId;
        $router->handleCallback(new IncomingCallback('telegram', 'cb0', '88', '88', 'Петя', '1', sprintf('mf:%d:f', $factId), 'u0'));
        self::assertNotNull($store->fact($factId), 'another member cannot forget it');
        $router->handleCallback(new IncomingCallback('telegram', 'cb1', '77', '77', 'Вася', '1', sprintf('mf:%d:f', $factId), 'u1'));
        self::assertNull($store->fact($factId), 'Vasya forgot it');

        // a change of a fact still waits for a decision: Vasya's own, not Petya's
        $fact = $store->addFact(Audience::member($vasya->id), 'knowledge', 'Вася живёт в Москве', ['моск'], 0.6, 'agent', null);
        $change = $memoryProposals->propose('change', $fact->id, 'Вася живёт в Казани', 'переехал', [Audience::member($vasya->id)], $vasya->id, null);
        $cards->show($change);
        $router->handleCallback(new IncomingCallback('telegram', 'cb2', '88', '88', 'Петя', '2', sprintf('mp:%d:a', $change->id), 'u2'));
        self::assertSame('pending', $store->proposal($change->id)?->status, 'another member cannot decide it');
        $router->handleCallback(new IncomingCallback('telegram', 'cb3', '77', '77', 'Вася', '2', sprintf('mp:%d:a', $change->id), 'u3'));
        self::assertNotContains($change->id, array_map(static fn($p): int => $p->id, $store->pending()), 'Vasya decided it');

        $agentOwnersFact = $store->addFact(Audience::AGENT_OWNER, 'knowledge', 'Владелец живёт в Паттайе', ['патт'], 0.6, 'agent', null);
        $agentOwners = $memoryProposals->propose('change', $agentOwnersFact->id, 'Владелец живёт в Бангкоке', 'сказал сам', [Audience::AGENT_OWNER], $agentOwner->id, null);
        $cards->show($agentOwners);
        self::assertSame('42', (array_slice($messenger->log, -1)[0] ?? ['', '', ''])[1], 'the owner\'s facts stay with the owner');
        $router->handleCallback(new IncomingCallback('telegram', 'cb4', '77', '77', 'Вася', '3', sprintf('mp:%d:a', $agentOwners->id), 'u4'));
        self::assertSame('pending', $store->proposal($agentOwners->id)?->status);
    }

    public function testAMemberOfSlackGetsTheCardOfTheirMemoryInSlack(): void {
        \OpenCCK\App\Service\HomeMessenger::usePrefixes(['slack' => 'slack:']);
        try {
            $members = new InMemoryMemberRepository();
            $members->ensureAgentOwner('telegram', '42', 'Owner');
            $boris = $members->createVisitor('slack', 'U9', 'Борис');
            $members->decideVisitor($boris->id, Role::user(), MemberStatus::Active);
            $store = new InMemoryMemoryStore();
            $memoryProposals = new MemoryProposals($store, new TextAnalyzer(), new ContentScreen(), 'k');
            $messenger = new FakeMessenger(4096);
            $cards = new MemoryCards($memoryProposals, $store, $messenger, '42', $members);

            $cards->show($memoryProposals->propose('add', null, 'Борис пьёт кофе', 'сказал сам', [Audience::member($boris->id)], $boris->id, null));

            self::assertSame('slack:U9', $messenger->log[0][1] ?? null, 'the notice goes to Boris in Slack, not to the owner');
        } finally {
            \OpenCCK\App\Service\HomeMessenger::usePrefixes([]);
        }
    }
}
