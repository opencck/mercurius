<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Memory;

use Mercurius\Llm\Message;
use Mercurius\Memory\Domain\Fact;
use Mercurius\Memory\Infrastructure\InMemoryMemoryStore;
use OpenCCK\App\Memory\FactForgetting;
use OpenCCK\App\Memory\ForgottenTexts;
use OpenCCK\Test\Support\InMemoryConversationRepository;
use OpenCCK\Test\Support\InMemoryTranscriptRepository;
use PHPUnit\Framework\TestCase;

use function Mercurius\I18n\t;

/**
 * A forgotten fact leaves the stored conversations in every wording it had.
 *
 * spec: brief/memory.md#запись-сведения-о-людях-и-забывание
 */
final class ForgettingTest extends TestCase {
    private InMemoryConversationRepository $conversations;
    private InMemoryTranscriptRepository $transcript;
    private ForgottenTexts $forgotten;
    private FactForgetting $forgetting;

    protected function setUp(): void {
        parent::setUp();
        $this->conversations = new InMemoryConversationRepository();
        $this->transcript = new InMemoryTranscriptRepository();
        $this->forgotten = new ForgottenTexts();
        $this->forgetting = new FactForgetting($this->transcript, $this->conversations, $this->forgotten);
    }

    private static function fact(string $text): Fact {
        return (new InMemoryMemoryStore())->addFact('owner', Fact::KNOWLEDGE, $text, ['сейф'], 0.8, Fact::AGENT_OWNER_SAID, null);
    }

    public function testAnEarlierWordingIsCleanedFromTheSummary(): void {
        $fact = self::fact('Сейф открывается кодом 22');
        $this->conversations->saveSummary(1, 'Узнали: Сейф открывается кодом 11.', 5, 'Справка. Узнали: Сейф открывается кодом 11.');
        $this->transcript->appendUser(1, null, sprintf('[#%d] Сейф открывается кодом 11', $fact->id));

        $this->forgetting->clean($fact, ['Сейф открывается кодом 22', 'Сейф открывается кодом 11']);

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

        $this->forgetting->clean($fact, ['чай']);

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

        $this->forgetting->clean($fact, ['Сейф в кабинете на втором этаже открывается кодом 11']);

        self::assertSame(sprintf('Вера: а это верно? [#%d] %s', $fact->id, t('memory.forgotten')), $this->transcript->words[1]);
    }
}
