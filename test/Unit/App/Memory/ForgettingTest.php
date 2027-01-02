<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Memory;

use Mercurius\Llm\Message;
use Mercurius\Memory\Domain\Fact;
use Mercurius\Memory\Domain\ForgettingJob;
use Mercurius\Memory\Domain\MemoryProposal;
use Mercurius\Memory\Infrastructure\InMemoryConsolidationJournal;
use Mercurius\Memory\Infrastructure\InMemoryMemoryStore;
use OpenCCK\App\Agent\ContextMemory;
use OpenCCK\App\Agent\Sandbox\SandboxFailure;
use OpenCCK\App\Memory\FactForgetting;
use OpenCCK\App\Memory\ForgottenTexts;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Agent\StoredToolCall;
use OpenCCK\Domain\Agent\ToolCallStatus;
use OpenCCK\Test\Support\FakeSandbox;
use OpenCCK\Test\Support\InMemoryConversationRepository;
use OpenCCK\Test\Support\InMemoryExperienceRepository;
use OpenCCK\Test\Support\InMemoryForgetMarkRepository;
use OpenCCK\Test\Support\InMemoryMemoryRuleRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use OpenCCK\Test\Support\InMemoryTraceRepository;
use OpenCCK\Test\Support\InMemoryTranscriptRepository;
use PHPUnit\Framework\TestCase;

use function Mercurius\I18n\t;

/**
 * A forgotten fact leaves the stored conversations in every wording it had.
 *
 * spec: brief/memory.md#забывание
 */
final class ForgettingTest extends TestCase {
    private InMemoryConversationRepository $conversations;
    private InMemoryTranscriptRepository $transcript;
    private ForgottenTexts $forgotten;
    private FactForgetting $forgetting;
    private InMemoryTraceRepository $traces;
    private InMemoryMemoryStore $store;
    private InMemoryMemoryRuleRepository $rules;
    private InMemoryForgetMarkRepository $marks;
    private FakeSandbox $sandbox;

    /** @param non-empty-list<string> $wordings */
    private function clean(Fact $fact, array $wordings, bool $asked = true): void {
        foreach ($this->forgetting->steps() as $step) {
            $step(new ForgettingJob(1, $fact->id, $fact->scope, $wordings, ['any'], $asked));
        }
    }

    protected function setUp(): void {
        parent::setUp();
        $this->conversations = new InMemoryConversationRepository();
        $this->transcript = new InMemoryTranscriptRepository();
        $this->forgotten = new ForgottenTexts();
        $this->traces = new InMemoryTraceRepository();
        $this->store = new InMemoryMemoryStore();
        $this->rules = new InMemoryMemoryRuleRepository();
        $this->marks = new InMemoryForgetMarkRepository($this->transcript);
        $this->sandbox = new FakeSandbox();
        $this->forgetting = new FactForgetting(
            $this->transcript,
            $this->conversations,
            $this->forgotten,
            $this->traces,
            new InMemoryExperienceRepository(),
            new InMemoryConsolidationJournal(),
            $this->store,
            $this->marks,
            $this->rules,
            new ContextMemory($this->sandbox, static fn(int $id): SandboxLimits => new SandboxLimits(100_000_000, 64, 60, 1_000_000_000, 4), new InMemoryProjectRepository(), static fn(): int => 1),
        );
    }

    private static function fact(string $text): Fact {
        return (new InMemoryMemoryStore())->addFact('owner', Fact::KNOWLEDGE, $text, ['сейф'], 0.8, Fact::AGENT_OWNER_SAID, null);
    }

    public function testAnEarlierWordingIsCleanedFromTheSummary(): void {
        $fact = self::fact('Сейф открывается кодом 22');
        $this->conversations->saveSummary(1, 'Узнали: Сейф открывается кодом 11.', 5, 'Справка. Узнали: Сейф открывается кодом 11.');
        $this->transcript->appendUser(1, null, sprintf('[#%d] Сейф открывается кодом 11', $fact->id));

        $this->clean($fact, ['Сейф открывается кодом 22', 'Сейф открывается кодом 11']);

        $saved = $this->conversations->compaction(1);
        self::assertSame('Узнали: ' . t('memory.forgotten') . '.', $saved->summary);
        self::assertSame('Справка. Узнали: ' . t('memory.forgotten') . '.', $saved->message);
        self::assertSame(sprintf('[#%d] %s', $fact->id, t('memory.forgotten')), array_map(static fn(\OpenCCK\Domain\Agent\UserLine $l): string => $l->content, $this->transcript->userMessages(1, 0, 10))[0]);
        self::assertSame(t('memory.forgotten') . '!', $this->forgotten->apply('Сейф открывается кодом 11!'), 'and from a summary being written now');
    }

    /** the summaries of every conversation are looked through: a short text stands there for other reasons */
    public function testAShortTextGoesOnlyWithTheNumberOfItsFact(): void {
        $fact = self::fact('чай');
        $this->conversations->saveSummary(1, sprintf('Спросил: чайник? Факты: [#%d] чай', $fact->id), 5);

        $this->clean($fact, ['чай']);

        self::assertSame(sprintf('Спросил: чайник? Факты: [#%d] %s', $fact->id, t('memory.forgotten')), $this->conversations->compaction(1)->summary);
        self::assertSame('чайник', $this->forgotten->apply('чайник'));
    }

    public function testForgottenTextsAreKeptForAShortTime(): void {
        /** @var \ArrayObject<string, int> $time */
        $time = new \ArrayObject(['now' => 1000]);
        $forgotten = new ForgottenTexts(static fn(): int => $time['now'] ?? 0);
        $forgotten->remember('длинный текст факта', '—');
        self::assertSame('—', $forgotten->apply('длинный текст факта'));

        $time['now'] = 1900;

        self::assertSame('длинный текст факта', $forgotten->apply('длинный текст факта'));
    }

    /** the line of a fact someone quoted goes from their words as from the text of the message */
    public function testAForgottenTextLeavesTheWordsOfMessages(): void {
        $fact = self::fact('Сейф в кабинете на втором этаже открывается кодом 11');
        $this->transcript->appendUser(1, null, 'привет', null, null, sprintf('Вера: а это верно? [#%d] Сейф в кабинете на втором этаже открывается кодом 11', $fact->id));

        $this->clean($fact, ['Сейф в кабинете на втором этаже открывается кодом 11']);

        self::assertSame(sprintf('Вера: а это верно? [#%d] %s', $fact->id, t('memory.forgotten')), $this->transcript->words[1]);
    }

    public function testThePreviewOfAToolResultAndALineWithoutBracketsAreCleaned(): void {
        $fact = self::fact('Сейф открывается кодом 11');
        $line = sprintf('#%d Сейф открывается кодом 11 (0.80)', $fact->id);
        $this->transcript->appendAssistant(1, 1, '', [new StoredToolCall('c1', 0, 'memory_search', [], '{}', DangerClass::Read, ToolCallStatus::Running)]);
        $this->transcript->appendToolResult(1, 1, 'c1', ToolCallStatus::Done, $line);

        $this->clean($fact, ['Сейф открывается кодом 11']);

        $clean = sprintf('#%d %s (0.80)', $fact->id, t('memory.forgotten'));
        self::assertSame($clean, $this->transcript->previews['c1'] ?? null);
        self::assertSame($clean, $this->transcript->runMessages(1)[1]->content ?? null);
    }

    /** the conversation is the person's: what they said stays, and the report says so */
    public function testTheWordsOfThePersonStay(): void {
        $fact = self::fact('Сейф открывается кодом 11');
        $this->transcript->appendUser(1, null, 'Запомни: Сейф открывается кодом 11');

        $this->clean($fact, ['Сейф открывается кодом 11']);

        self::assertSame('Запомни: Сейф открывается кодом 11', $this->transcript->userMessages(1, 0, 10)[0]->content ?? null);
        self::assertSame(1, $this->marks->last(['owner']), 'and the collector reads from here on');
    }

    public function testTidyingCleansOnlyTheLinesWithTheNumber(): void {
        $fact = self::fact('Сейф открывается кодом 11');
        $this->conversations->saveSummary(1, sprintf('Сейф открывается кодом 11. [#%d] Сейф открывается кодом 11', $fact->id), 5);
        $this->store->setCore(MemoryProposal::SUMMARY, 'Сейф открывается кодом 11');

        $this->clean($fact, ['Сейф открывается кодом 11'], false);

        self::assertSame(sprintf('Сейф открывается кодом 11. [#%d] %s', $fact->id, t('memory.forgotten')), $this->conversations->compaction(1)->summary);
        self::assertSame('Сейф открывается кодом 11', $this->store->core(MemoryProposal::SUMMARY));
        self::assertSame(0, $this->marks->last(['owner']));
    }

    public function testTheMemoryFileLosesTheLineAndNoButtonBringsItBack(): void {
        $this->sandbox->files[1]['MEMORY.md'] = "## Заметки\n- Сейф открывается кодом 11\n- Дочь — Аня\n";
        $this->rules->keep('1:MEMORY.md', '- Сейф открывается кодом 11');
        $change = $this->rules->record(1, 'MEMORY.md', 'person', null, '- Сейф открывается кодом 11', '');
        $this->store->setCore(MemoryProposal::SUMMARY, 'Дела. Сейф открывается кодом 11');

        $this->clean(self::fact('Сейф открывается кодом 11'), ['Сейф открывается кодом 11']);

        self::assertSame("## Заметки\n- Дочь — Аня\n", $this->sandbox->files[1]['MEMORY.md'] ?? null);
        self::assertNull($this->rules->snapshot('1:MEMORY.md'));
        self::assertNull($this->rules->change($change));
        self::assertSame('Дела. ' . t('memory.forgotten'), $this->store->core(MemoryProposal::SUMMARY));
    }

    public function testAMissingFileIsDoneAndASandboxThatIsAwayIsTriedAgain(): void {
        $this->clean(self::fact('Сейф открывается кодом 11'), ['Сейф открывается кодом 11']);
        self::assertSame([], $this->sandbox->files);

        $this->sandbox->unreachable = true;
        $this->expectException(SandboxFailure::class);
        $this->clean(self::fact('Сейф открывается кодом 11'), ['Сейф открывается кодом 11']);
    }
}
