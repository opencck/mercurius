<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Service\SenderResolver;
use OpenCCK\App\Service\ChatService;
use OpenCCK\App\Service\MemoryCommands;
use Mercurius\Memory\App\MemoryContext;
use Mercurius\Memory\App\MemoryProposals;
use Mercurius\Memory\App\Recall;
use Mercurius\Memory\Domain\ContentScreen;
use Mercurius\Memory\Domain\Fact;
use Mercurius\Memory\Domain\MemoryProposal;
use Mercurius\Memory\Domain\TextAnalyzer;
use OpenCCK\Test\Support\AgentStack;
use Mercurius\Memory\Infrastructure\InMemoryMemoryStore;

final class MemoryCommandsTest extends AsyncTestCase {
    private AgentStack $stack;
    private InMemoryMemoryStore $store;
    private MemoryProposals $memoryProposals;
    private ChatService $chat;
    /** @var list<MemoryProposal> cards shown */
    private array $asked = [];
    private \Mercurius\Memory\Infrastructure\InMemoryProbes $probes;

    protected function setUp(): void {
        parent::setUp();
        $this->stack = new AgentStack();
        $this->store = new InMemoryMemoryStore();
        $analyzer = new TextAnalyzer();
        $this->memoryProposals = new MemoryProposals($this->store, $analyzer, new ContentScreen(), 'k');
        $wordAliases = new \Mercurius\Memory\App\WordAliases(new \Mercurius\Memory\Infrastructure\InMemoryWordAliasStore(), $analyzer, $this->store, new ContentScreen());
        $this->probes = new \Mercurius\Memory\Infrastructure\InMemoryProbes();
        $commands = new MemoryCommands($this->store, $this->memoryProposals, new MemoryContext($this->store, new Recall($this->store, $analyzer)), null, $wordAliases, probes: $this->probes, card: function (MemoryProposal $p): bool {
            $this->asked[] = $p;
            return true;
        });
        $this->chat = new ChatService(new SenderResolver($this->stack->members, 'telegram', '42', $this->stack->visitors), $this->stack->conversations, $this->stack->scheduler, $this->stack->messenger, memory: $commands);
    }

    private function lastReply(): string {
        $sent = $this->stack->messenger->texts('send');
        return (string) end($sent);
    }

    public function testOverviewShowsFactsCoreAndPending(): void {
        $fact = $this->store->addFact('owner', Fact::KNOWLEDGE, 'Сервер pve-01 в Хельсинки', ['pve-01'], 0.8, Fact::AGENT_OWNER_SAID, null);
        $this->store->addFact('member:9', Fact::KNOWLEDGE, 'Чужой факт', ['чуж'], 0.8, Fact::AGENT_OWNER_SAID, null);
        $this->store->setCore('member_profile', 'Любит короткие ответы');
        // a new fact is written at once: what waits is a change
        $this->memoryProposals->propose(MemoryProposal::CHANGE, $fact->id, 'Кофе без сахара', 'сказал', ['owner'], null, null);

        $this->chat->handle($this->stack->message('/memory'));

        $reply = $this->lastReply();
        self::assertStringContainsString(sprintf('#%d Сервер pve-01 в Хельсинки', $fact->id), $reply);
        self::assertStringContainsString('Любит короткие ответы', $reply);
        self::assertStringContainsString('№1 change: Кофе без сахара', $reply);
        self::assertStringNotContainsString('Чужой факт', $reply);
    }

    public function testFactsGoByPagesAndByWords(): void {
        // spec: brief/memory.md#как-сделано-области-и-факты — /memory <words> and pages; every fact shows where it came from
        for ($i = 1; $i <= 25; $i++) {
            $this->store->addFact('owner', Fact::KNOWLEDGE, 'Заметка номер ' . $i, ['заметк', 'н' . $i], 0.6, Fact::AGENT, null);
        }
        $coffee = $this->store->addFact('owner', Fact::KNOWLEDGE, 'Пьёт кофе без сахара', ['пьёт', 'коф', 'сахар'], 0.7, Fact::AGENT_OWNER_SAID, null);

        $this->chat->handle($this->stack->message('/memory 2'));
        $second = $this->lastReply();
        $this->chat->handle($this->stack->message('/memory кофе'));
        $found = $this->lastReply();

        self::assertStringContainsString(sprintf(\Mercurius\I18n\t('service.memory_commands.page'), 2, 2), $second);
        self::assertStringContainsString('Заметка номер 1', $second, 'the oldest are on the last page');
        self::assertStringNotContainsString('Пьёт кофе', $second);
        self::assertStringContainsString(sprintf('#%d Пьёт кофе без сахара', $coffee->id), $found);
        self::assertStringContainsString(\Mercurius\I18n\t('memory.provenance.owner_said'), $found);
        self::assertStringNotContainsString('Заметка номер', $found);
    }

    public function testForgetRemovesTheFact(): void {
        $fact = $this->store->addFact('owner', Fact::KNOWLEDGE, 'Секретный план', ['план'], 0.8, Fact::AGENT_OWNER_SAID, null);

        $this->chat->handle($this->stack->message('/forget ' . $fact->id));

        self::assertSame(sprintf(\Mercurius\I18n\t('service.memory_commands.forgotten_report'), $fact->id, 1, 0), $this->lastReply());
        // spec: brief/memory.md#забывание — the answer names what stays
        self::assertStringContainsString('Осталось: переписка', $this->lastReply());
        self::assertNull($this->store->fact($fact->id));
        self::assertNotSame([], $this->store->tombstones);
    }

    public function testTheAgentOwnerEditsTheTableOfWords(): void {
        // spec: brief/memory.md#словари — the owner sees and edits the table
        $this->chat->handle($this->stack->message('/aliases + прокс, Proxmox'));
        self::assertStringContainsString('#1: прокс, proxmox', $this->lastReply());

        $this->chat->handle($this->stack->message('/words'));
        self::assertStringContainsString('#1: прокс, proxmox', $this->lastReply());

        $this->chat->handle($this->stack->message('/words - 1'));
        $this->chat->handle($this->stack->message('/words'));
        self::assertStringContainsString(\Mercurius\I18n\t('app.aliases.none'), $this->lastReply());
    }

    public function testTheAgentOwnerKeepsProbesOfMemory(): void {
        // spec: brief/memory.md#пробы-владельца-агента
        $fact = $this->store->addFact('owner', Fact::KNOWLEDGE, 'Владелец пьёт кофе без сахара', (new TextAnalyzer())->keys('Владелец пьёт кофе без сахара'), 0.8, Fact::AGENT_OWNER_SAID, null);

        $this->chat->handle($this->stack->message(sprintf('/probe + какой кофе пьёт владелец #%d', $fact->id)));
        self::assertSame(sprintf(\Mercurius\I18n\t('service.memory_commands.probe_added'), 1, 'какой кофе пьёт владелец', $fact->id), $this->lastReply());

        $this->chat->handle($this->stack->message('/probe + где стоит сервер #999'));
        self::assertSame(sprintf(\Mercurius\I18n\t('service.memory_commands.probe_no_fact'), 999), $this->lastReply());
        $this->chat->handle($this->stack->message('/probe + о чём-то другом совсем #' . $fact->id));
        self::assertStringContainsString(\Mercurius\I18n\t('service.memory_commands.probe_not_found_now'), $this->lastReply(), 'added, with a word that it is not found now');

        $this->chat->handle($this->stack->message('/probe'));
        self::assertStringContainsString(sprintf('#1 «какой кофе пьёт владелец» → #%d', $fact->id), $this->lastReply());

        $this->chat->handle($this->stack->message('/probe - 1'));
        self::assertCount(1, $this->probes->all());
        $this->chat->handle($this->stack->message('/probe - 1'));
        self::assertSame(sprintf(\Mercurius\I18n\t('service.memory_commands.probe_none_such'), 1), $this->lastReply());
    }

    public function testDreamWithoutAModelOfSleepSaysSoAndStillGuards(): void {
        // spec: brief/memory.md#страж-потерь — /sleep runs the guard; without a model of sleep there is no sleep
        $analyzer = new TextAnalyzer();
        $commands = new MemoryCommands($this->store, $this->memoryProposals, new MemoryContext($this->store, new Recall($this->store, $analyzer)), null, null,
            new \Mercurius\Memory\App\LossGuard($this->store, $journal = new \Mercurius\Memory\Infrastructure\InMemoryGuardJournal(), static fn(string $t): bool => true),
            static fn(): bool => false);

        self::assertSame(\Mercurius\I18n\t('service.memory_commands.sleep_off'), $commands->consolidate());
        self::assertCount(1, $journal->checks, 'the guard took its snapshot');
    }

    public function testDreamUndoTakesBackAnEditOfSleep(): void {
        // spec: brief/memory.md#постоянное-разрешение — /sleep undo <n>
        $analyzer = new TextAnalyzer();
        $consolidation = new \Mercurius\Memory\App\Consolidation($this->store, $this->memoryProposals, new \Mercurius\Memory\Infrastructure\InMemoryConsolidationJournal(), static fn(MemoryProposal $p): bool => true, static fn(string $t): bool => true);
        $consolidation->useStandingPermission(static fn(): array => ['copy'], $edits = new \Mercurius\Memory\Infrastructure\InMemorySleepEdits());
        $copy = $this->store->addFact('owner', Fact::KNOWLEDGE, 'Кофе без сахара', ['кофе'], 0.8, Fact::AGENT_OWNER_SAID, null);
        $this->store->endFact($copy->id, 'копия');
        $kept = $this->store->addFact('owner', Fact::KNOWLEDGE, 'Пьёт кофе без сахара', ['кофе'], 0.8, Fact::AGENT_OWNER_SAID, null);
        $edits->record('copy', $kept->id, null, $copy->id, 15);
        $commands = new MemoryCommands($this->store, $this->memoryProposals, new MemoryContext($this->store, new Recall($this->store, $analyzer)), $consolidation);

        self::assertSame(\Mercurius\I18n\t('service.memory_commands.dream_undo_usage'), $commands->consolidate(' undo'));
        self::assertSame(sprintf(\Mercurius\I18n\t('app.consolidation.undone'), 1), $commands->consolidate(' undo 1'));
        self::assertTrue($this->store->fact($copy->id)?->active);
    }

    public function testOnlyTheAgentOwnerAndOnlyInPrivate(): void {
        $this->chat->handle($this->stack->message('/memory', '42', false));
        self::assertSame(\Mercurius\I18n\t(ChatService::MEMORY_PRIVATE), $this->lastReply());
    }

    private function member(string $chat): int {
        $member = $this->stack->members->createVisitor('telegram', $chat, 'Вера');
        $this->stack->members->decideVisitor($member->id, \OpenCCK\Domain\Entity\Role::user(), \OpenCCK\Domain\Entity\MemberStatus::Active);
        return $member->id;
    }

    /** spec: brief/memory.md#участник-и-факты-о-себе */
    public function testAMemberSeesAndForgetsOnlyTheFactsAboutThemselves(): void {
        $vera = $this->member('77');
        $own = $this->store->addFact('member:' . $vera, Fact::KNOWLEDGE, 'Вера пьёт кофе', ['коф'], 0.8, Fact::AGENT, null);
        $others = [
            $this->store->addFact('owner', Fact::KNOWLEDGE, 'Тайна владельца', ['тайн'], 0.8, Fact::AGENT, null),
            $this->store->addFact('chat:telegram:77', Fact::KNOWLEDGE, 'Факт чата', ['чат'], 0.8, Fact::AGENT, null),
            $this->store->addFact('member:999', Fact::KNOWLEDGE, 'Чужое кофе', ['коф'], 0.8, Fact::AGENT, null),
        ];
        $this->memoryProposals->propose(MemoryProposal::CHANGE, $others[0]->id, 'Новая тайна', 'r', ['owner'], null, null);

        foreach (['/memory', '/memory 1', '/memory кофе'] as $command) {
            $this->chat->handle($this->stack->message($command, '77'));
            self::assertStringContainsString(sprintf('#%d Вера пьёт кофе', $own->id), $this->lastReply(), $command);
            foreach (['айна', 'Факт чата', 'Чужое'] as $foreign) {
                self::assertStringNotContainsString($foreign, $this->lastReply(), $command);
            }
        }
        foreach ($others as $fact) {
            $this->chat->handle($this->stack->message('/forget ' . $fact->id, '77'));
            self::assertSame(sprintf(\Mercurius\I18n\t('service.memory_commands.fakta_net'), $fact->id), $this->lastReply(), 'the same answer as for no fact');
            self::assertNotNull($this->store->fact($fact->id));
        }
        $this->chat->handle($this->stack->message('/forget ' . $own->id, '77'));
        self::assertNull($this->store->fact($own->id));

        $this->chat->handle($this->stack->message('/memory', '77'));
        self::assertSame(\Mercurius\I18n\t('service.memory_commands.own_none'), $this->lastReply());
        $this->chat->handle($this->stack->message('/sleep', '77'));
        self::assertSame(\Mercurius\I18n\t(ChatService::AGENT_OWNER_ONLY), $this->lastReply(), 'the rest of memory is the owner\'s');
        $this->chat->handle($this->stack->message('/memory', '77', false));
        self::assertSame(\Mercurius\I18n\t(ChatService::MEMORY_PRIVATE), $this->lastReply());
    }

    public function testForgettingEverythingAsksFirst(): void {
        $vera = $this->member('77');
        $this->store->addFact('member:' . $vera, Fact::KNOWLEDGE, 'Вера пьёт кофе', ['коф'], 0.8, Fact::AGENT, null);
        $this->store->addFact('owner', Fact::KNOWLEDGE, 'Факт владельца', ['факт'], 0.8, Fact::AGENT, null);

        $this->chat->handle($this->stack->message('/forget Всё', '77'));
        self::assertSame(\Mercurius\I18n\t('service.memory_commands.forget_all_asked'), $this->lastReply());
        $this->chat->handle($this->stack->message('/forget all'));

        self::assertSame(['member:' . $vera, 'owner'], array_map(static fn(MemoryProposal $p): string => $p->scope, $this->asked));
        self::assertCount(2, $this->store->facts, 'nothing goes before the press');
    }

    /** spec: brief/memory.md#чувствительные-сведения */
    public function testTheAgentOwnerDoesNotSeeWhatWaitsForAnotherPerson(): void {
        $this->memoryProposals->propose(MemoryProposal::ADD, null, 'У Веры диабет', 'r', ['member:7'], 7, null);

        $this->chat->handle($this->stack->message('/memory'));

        self::assertStringNotContainsString('диабет', $this->lastReply());
    }
}
