<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Messenger\IncomingCallback;
use OpenCCK\App\Agent\CallbackRouter;
use OpenCCK\App\Agent\ConversationAudience;
use OpenCCK\App\Agent\MemoryCards;
use OpenCCK\App\Agent\Tool\Memory\MemoryProposeTool;
use OpenCCK\App\Agent\Tool\Memory\MemorySearchTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use Mercurius\Memory\App\Audience;
use Mercurius\Memory\App\MemoryProposals;
use Mercurius\Memory\App\Recall;
use Mercurius\Memory\Domain\ContentScreen;
use Mercurius\Memory\Domain\Fact;
use Mercurius\Memory\Domain\TextAnalyzer;
use OpenCCK\Test\Support\FakeMessenger;
use Mercurius\Memory\Infrastructure\InMemoryMemoryStore;
use OpenCCK\Test\Support\InMemoryConversationRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;

use function Mercurius\I18n\t;

/**
 * A member approves the facts of their own memory: the card goes to their private chat and their press decides
 * it; another member cannot, the owner still can. Facts of the owner's memory stay with the owner.
 *
 * spec: brief/members.md#несколько-пользователей — a member approves their own facts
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

    private InMemoryMemberRepository $members;
    private InMemoryMemoryStore $store;
    private MemoryProposals $memoryProposals;
    private FakeMessenger $messenger;
    private MemoryCards $cards;
    private InMemoryConversationRepository $conversations;
    private MemoryProposeTool $propose;
    private MemorySearchTool $search;
    private Member $agentOwner;
    private Member $vera;
    /** @var list<int> runs that read outside data */
    private array $outside = [];

    private function open(): void {
        $this->members = new InMemoryMemberRepository();
        $this->agentOwner = $this->members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->vera = $this->member('77', 'Вера');
        $this->store = new InMemoryMemoryStore();
        $this->memoryProposals = new MemoryProposals($this->store, new TextAnalyzer(), new ContentScreen(), 'k');
        $this->messenger = new FakeMessenger(4096);
        $this->cards = new MemoryCards($this->memoryProposals, $this->store, $this->messenger, '42', $this->members);
        $clean = fn(int $run): bool => !in_array($run, $this->outside, true);
        $this->cards->useClean($clean);
        $this->conversations = new InMemoryConversationRepository();
        $audience = new ConversationAudience($this->conversations);
        $this->propose = new MemoryProposeTool($this->memoryProposals, $this->cards, $audience, $clean);
        $this->search = new MemorySearchTool(new Recall($this->store, new TextAnalyzer()), $audience, $this->store);
    }

    private function member(string $account, string $name): Member {
        $member = $this->members->createVisitor('telegram', $account, $name);
        return $this->members->decideVisitor($member->id, Role::user(), MemberStatus::Active) ?? $member;
    }

    private function context(Member $member, bool $private = true, int $run = 1): ToolContext {
        $conversation = $this->conversations->openConversation($member->id, 'telegram', $private ? '77' : '-100');
        $this->conversations->setPrivateChat($conversation, $private);
        return new ToolContext($run, $conversation, $member, new NullCancellation());
    }

    private function press(string $account, string $data): void {
        $this->cards->handleCallback(new IncomingCallback('telegram', 'cb', $account, $account, 'x', '100', $data, 'u'));
    }

    /** @return list<string> */
    private function facts(): array {
        return array_map(static fn(Fact $f): string => $f->text, $this->store->active(100));
    }

    /** @return list<string> the chats messages were sent to */
    private function chats(): array {
        return array_values(array_map(static fn(array $l): string => $l[1], array_filter($this->messenger->log, static fn(array $l): bool => $l[0] === 'send')));
    }

    /** spec: brief/memory.md#чувствительные-сведения */
    public function testSensitiveDetailsAreThePersonsToDecideWhereverTheyWereSaid(): void {
        $this->open();
        foreach ([true, false] as $private) {
            $text = $private ? 'У Веры диабет' : 'Вера лечит астму';
            $answer = $this->propose->execute(['kind' => 'add', 'text' => $text, 'reason' => 'сказала'], $this->context($this->vera, $private));
            self::assertSame(t('tool.memory_propose.sensitive_card'), $answer->content);
            self::assertSame([], $this->facts());
            self::assertSame('77', array_slice($this->chats(), -1)[0] ?? null, 'to Vera in private, not to the owner and not to the group');

            $id = $this->store->pending()[0]->id ?? 0;
            $this->press('42', "mp:$id:a");
            self::assertSame([], $this->facts(), 'the owner does not decide for her');
            self::assertSame([t('agent.memory_cards.only_person'), true], array_slice($this->messenger->answers[array_key_last($this->messenger->answers) ?? 0] ?? [], 1));

            $this->press('77', "mp:$id:r");
            self::assertNull($this->store->proposal($id), 'the refused text is not kept');
            self::assertSame(t('app.proposals.not_kept'), array_slice($this->messenger->texts('edit'), -1)[0] ?? null, 'and leaves the chat');
        }

        $this->propose->execute(['kind' => 'add', 'text' => 'У Веры диабет второго типа', 'reason' => 'сказала'], $this->context($this->vera));
        $this->press('77', sprintf('mp:%d:a', $this->store->pending()[0]->id ?? 0));
        self::assertSame(['У Веры диабет второго типа'], $this->facts());
        self::assertNotContains('42', $this->chats());
    }

    public function testWithoutAPrivateChatNothingIsKept(): void {
        $this->open();
        $this->messenger->sendResults = [\Mercurius\Messenger\SendResult::failed(\Mercurius\Messenger\SendErrorKind::Forbidden)];

        $answer = $this->propose->execute(['kind' => 'add', 'text' => 'У Веры диабет', 'reason' => 'сказала'], $this->context($this->vera, false));

        self::assertSame([true, t('tool.memory_propose.no_private_chat')], [$answer->isError, $answer->content]);
        self::assertSame([], $this->store->pending());
    }

    /** spec: brief/memory.md#участник-и-факты-о-себе */
    public function testAMemberForgetsAFactAboutThemselvesWithoutACardUnlessTheRunReadOutsideData(): void {
        $this->open();
        $own = $this->store->addFact(Audience::member($this->vera->id), Fact::KNOWLEDGE, 'Вера пьёт кофе', ['коф'], 0.8, Fact::AGENT, null);
        $args = ['kind' => 'forget', 'fact_id' => $own->id, 'reason' => 'просит'];
        $this->outside = [2];

        $this->propose->execute($args, $this->context($this->vera, true, 2));
        self::assertNotNull($this->store->fact($own->id), 'an outside page may have asked');
        $this->propose->execute($args, $this->context($this->vera, false));
        self::assertNotNull($this->store->fact($own->id), 'not from a group');

        self::assertSame(sprintf(t('tool.memory_propose.forgot_own'), $own->id), $this->propose->execute($args, $this->context($this->vera))->content);
        self::assertNull($this->store->fact($own->id));

        $chat = $this->store->addFact('chat:telegram:77', Fact::KNOWLEDGE, 'Факт чата о погоде', ['погод'], 0.8, Fact::AGENT, null);
        $this->propose->execute(['kind' => 'forget', 'fact_id' => $chat->id, 'reason' => 'просит'], $this->context($this->vera));
        self::assertNotNull($this->store->fact($chat->id), 'a fact of a chat is not theirs alone: a card');
    }

    public function testOnlyTheHolderDecidesTheCardForgetEverything(): void {
        $this->open();
        $this->store->addFact(Audience::member($this->vera->id), Fact::KNOWLEDGE, 'Вера пьёт кофе', ['коф'], 0.8, Fact::AGENT, null);
        $this->store->addFact(Audience::AGENT_OWNER, Fact::KNOWLEDGE, 'Владелец пьёт чай', ['чай'], 0.8, Fact::AGENT, null);
        $this->member('88', 'Петя');
        $this->outside = [2];

        $answer = $this->propose->execute(['kind' => 'forget_all', 'reason' => 'просит'], $this->context($this->vera, true, 2));
        self::assertSame(sprintf(t('tool.memory_propose.forget_all_card'), 1), $answer->content);
        self::assertStringContainsString(t('agent.memory_cards.outside'), array_slice($this->messenger->texts('send'), -1)[0] ?? '');
        $card = sprintf('mp:%d:a', $this->store->pending()[0]->id ?? 0);
        $this->press('42', $card);
        $this->press('88', $card);
        self::assertCount(2, $this->facts());

        $this->press('77', $card);
        self::assertSame(['Владелец пьёт чай'], $this->facts());
        self::assertTrue($this->memoryProposals->isForgotten('Вера пьёт кофе'));
        self::assertSame(sprintf(t('agent.memory_cards.forgot_all'), 1), array_slice($this->messenger->texts('edit'), -1)[0] ?? null);
    }

    public function testEverythingAboutThePersonIsListedOnlyInTheirPrivateChat(): void {
        $this->open();
        $this->store->addFact(Audience::member($this->vera->id), Fact::KNOWLEDGE, 'Вера пьёт кофе', ['коф'], 0.8, Fact::AGENT, null);
        $this->store->addFact(Audience::AGENT_OWNER, Fact::KNOWLEDGE, 'Владелец пьёт чай', ['чай'], 0.8, Fact::AGENT, null);

        $here = $this->search->execute(['mine' => true], $this->context($this->vera));
        self::assertStringContainsString('Вера пьёт кофе', $here->content);
        self::assertStringNotContainsString('чай', $here->content);
        foreach ([$this->vera, $this->agentOwner] as $member) {
            $group = $this->search->execute(['mine' => true], $this->context($member, false));
            self::assertSame([true, t('tool.memory_search.mine_private')], [$group->isError, $group->content]);
        }
    }

    /** spec: brief/memory.md#забывание */
    public function testAForgottenFactComesBackOnlyByThePersonsOwnWordsAndPress(): void {
        $this->open();
        $fact = $this->store->addFact(Audience::member($this->vera->id), Fact::KNOWLEDGE, 'Вера пьёт кофе', ['коф'], 0.8, Fact::AGENT, null);
        $this->memoryProposals->forget($fact->id);
        $this->outside = [2];
        $said = ['kind' => 'add', 'text' => 'Вера пьёт кофе', 'reason' => 'сказала', 'source' => 'owner'];

        foreach ([[['source' => 'inferred'] + $said, $this->context($this->vera)], [$said, $this->context($this->vera, true, 2)], [$said, $this->context($this->vera, false)]] as [$args, $context]) {
            self::assertTrue($this->propose->execute($args, $context)->isError);
            self::assertSame([], $this->store->pending());
        }
        self::assertSame(t('tool.memory_propose.again_card'), $this->propose->execute($said, $this->context($this->vera))->content);
        self::assertSame([], $this->facts());

        $this->press('77', sprintf('mp:%d:a', $this->store->pending()[0]->id ?? 0));
        self::assertSame(['Вера пьёт кофе'], $this->facts());
    }

    public function testAnOverdueCardLosesItsText(): void {
        $this->open();
        $this->propose->execute(['kind' => 'add', 'text' => 'У Веры диабет', 'reason' => 'сказала'], $this->context($this->vera));

        $this->cards->expired($this->memoryProposals->expire(0));

        self::assertSame([t('agent.memory_cards.expired')], $this->messenger->texts('edit'));
        self::assertSame([], $this->store->pending());
    }

    public function testAnAcceptedCardToForgetDoesNotKeepTheText(): void {
        $this->open();
        $fact = $this->store->addFact(Audience::AGENT_OWNER, Fact::KNOWLEDGE, 'Сейф открывается кодом 11', ['сейф'], 0.8, Fact::AGENT, null);
        $card = $this->memoryProposals->propose('forget', $fact->id, '', 'просит', [Audience::AGENT_OWNER], null, null);
        $this->cards->show($card);

        $this->press('42', sprintf('mp:%d:a', $card->id));

        $last = array_slice($this->messenger->texts('edit'), -1)[0] ?? '';
        self::assertStringStartsWith(sprintf(t('agent.memory_cards.pamyat_fakt_zabyt_vladeltsem'), $fact->id), $last);
        self::assertStringNotContainsString('кодом 11', $last);
    }
}
