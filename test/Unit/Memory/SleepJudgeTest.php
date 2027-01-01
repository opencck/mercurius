<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Memory;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Memory\App\CachedJudge;
use Mercurius\Memory\App\Consolidation;
use Mercurius\Memory\App\Enrichment;
use Mercurius\Memory\App\MemoryProposals;
use Mercurius\Memory\Domain\ContentScreen;
use Mercurius\Memory\Domain\Fact;
use Mercurius\Memory\Domain\MemoryProposal;
use Mercurius\Memory\Domain\SleepEnricher;
use Mercurius\Memory\Domain\SleepJudge;
use Mercurius\Memory\Domain\SleepMerger;
use Mercurius\Memory\Domain\TextAnalyzer;
use Mercurius\Memory\Domain\Verdict;
use Mercurius\Memory\Infrastructure\InMemoryConsolidationJournal;
use Mercurius\Memory\Infrastructure\InMemoryMemoryStore;
use Mercurius\Memory\Infrastructure\InMemoryVerdictCache;
use OpenCCK\App\Agent\LlmSleepJudge;
use OpenCCK\Test\Support\ScriptedLlm;
use Psr\Log\NullLogger;

/**
 * The model of sleep on the gray zone: copies become cards, a false conflict of the code is dropped, a model that does
 * not answer leaves the night to the code; verdicts are paid for once.
 *
 * spec: brief/memory.md#судья-пары
 */
final class SleepJudgeTest extends AsyncTestCase {
    private InMemoryMemoryStore $store;
    private InMemoryConsolidationJournal $journal;
    private TextAnalyzer $analyzer;
    /** @var list<MemoryProposal> */
    private array $shown = [];

    protected function setUp(): void {
        parent::setUp();
        $this->store = new InMemoryMemoryStore();
        $this->journal = new InMemoryConsolidationJournal();
        $this->analyzer = new TextAnalyzer();
    }

    private function add(string $text): Fact {
        return $this->store->addFact('owner', Fact::KNOWLEDGE, $text, $this->analyzer->keys($text), 0.8, Fact::AGENT_OWNER_SAID, null);
    }

    /** @param \Closure(Fact, Fact): ?Verdict $say */
    private function night(\Closure $say): string {
        $consolidation = new Consolidation($this->store, new MemoryProposals($this->store, $this->analyzer, new ContentScreen(), 'k'), $this->journal, function (MemoryProposal $p): bool {
            $this->shown[] = $p;
            return true;
        }, static fn(string $t): bool => true);
        $consolidation->useJudge(new class($say) implements SleepJudge {
            public int $asked = 0;

            /** @param \Closure(Fact, Fact): ?Verdict $say */
            public function __construct(private readonly \Closure $say) {}

            public function judge(array $pairs): array {
                $this->asked += count($pairs);
                return array_map(fn(array $p): ?Verdict => ($this->say)($p[0], $p[1]), $pairs);
            }

            public function spent(): array {
                return [1, 500, 0.001];
            }
        });
        return $consolidation->run(true);
    }

    public function testACopyByMeaningBecomesACardAndAFalseConflictIsDropped(): void {
        $this->add('Владелец живёт в Паттайе');
        $this->add('Владелец переехал в Таиланд и живёт в Паттайе');
        $this->add('Сервер pve-01 стоит в Хельсинки, 128 ГБ памяти');
        $this->add('Сервер pve-01 стоит в Хельсинки, 64 ГБ памяти, это другой сервер');

        $report = $this->night(static fn(Fact $a, Fact $b): Verdict => str_contains($a->text, 'Паттай')
            ? new Verdict(Verdict::SAME, 0.9)
            : new Verdict(Verdict::UNRELATED, 0.8));

        self::assertCount(1, $this->shown, 'a card «forget» for the copy by meaning');
        self::assertSame(MemoryProposal::FORGET, $this->shown[0]->kind);
        self::assertStringNotContainsString('128', $report, 'the code\'s conflict of numbers the model ruled out is not shown');
        self::assertStringContainsString(sprintf(\Mercurius\I18n\t('app.consolidation.model_spent'), 1, 500, 0.001), $report);
        self::assertSame(1, $this->journal->passes[0]['calls'] ?? null, 'the calls go into the journal');
    }

    public function testAModelThatDoesNotAnswerLeavesTheNightToTheCode(): void {
        $this->add('Владелец любит острую еду');
        $this->add('Владелец не выносит острую еду');

        $report = $this->night(static fn(Fact $a, Fact $b): ?Verdict => null);

        self::assertStringContainsString(\Mercurius\I18n\t('app.consolidation.model_silent'), $report);
    }

    /** @return array<string, array{string, string, \Closure(LlmSleepJudge, Fact, Fact): mixed, mixed}> */
    public static function asks(): array {
        return [
            'verdict' => ['{"verdicts": [{"pair": 1, "lab', '{"verdicts": [{"pair": 1, "label": "same", "confidence": 0.9}]}', static fn(LlmSleepJudge $j, Fact $a, Fact $b): mixed => $j->judge([[$a, $b]])[0]?->label, Verdict::SAME],
            'merge' => ['{"merged": [{"pair": 1, "te', '{"merged": [{"pair": 1, "text": "вместе"}]}', static fn(LlmSleepJudge $j, Fact $a, Fact $b): mixed => $j->merge([[$a, $b]]), ['вместе']],
            'notes' => ['{"facts": [{"text": "се', '{"facts": [{"text": "сервер там", "words": []}]}', static fn(LlmSleepJudge $j): mixed => $j->notes('разговор', []), [['сервер там', []]]],
            'check' => ['{"checks": [{"pair"', '{"checks": [{"pair": 1, "kept": true}]}', static fn(LlmSleepJudge $j, Fact $a, Fact $b): mixed => $j->verify([[$a, $b, 'вместе']]), [true]],
        ];
    }

    /**
     * spec: brief/memory.md#судья-пары — a cut answer and one that is not the JSON asked are no answer
     *
     * @param \Closure(LlmSleepJudge, Fact, Fact): mixed $ask
     * @dataProvider asks
     */
    public function testAnUnusableAnswerAsksTheNextModel(string $part, string $whole, \Closure $ask, mixed $expected): void {
        $a = $this->add('Владелец живёт в Паттайе');
        $b = $this->add('Владелец живёт в Таиланде');
        foreach ([ScriptedLlm::cut($part), ScriptedLlm::text('Не могу.')] as $first) {
            $llm = new ScriptedLlm([$first, ScriptedLlm::text($whole)]);
            $judge = new LlmSleepJudge($llm, static fn(): array => ['one', 'two'], new NullLogger());

            self::assertSame($expected, $ask($judge, $a, $b));
            self::assertSame(['one', 'two'], array_map(static fn($r): string => $r->model, $llm->requests));
            self::assertSame([2, 220], array_slice($judge->spent(), 0, 2), 'both calls are paid');
        }
    }

    public function testAnEmptyListIsAnAnswer(): void {
        $llm = new ScriptedLlm([ScriptedLlm::text('{"facts": []}')]);

        self::assertSame([], (new LlmSleepJudge($llm, static fn(): array => ['one', 'two'], new NullLogger()))->notes('разговор', []));
        self::assertCount(1, $llm->requests, 'nothing to keep is not asked again');
    }

    public function testUnusableAnswersStayWithinTheCallsAndTheMoneyOfANight(): void {
        $a = $this->add('Владелец живёт в Паттайе');
        $b = $this->add('Владелец живёт в Таиланде');
        $pairs = array_fill(0, 60, [$a, $b]);
        $llm = new ScriptedLlm();
        (new LlmSleepJudge($llm, static fn(): array => ['one', 'two'], new NullLogger()))->judge($pairs);
        self::assertCount(LlmSleepJudge::CALLS, $llm->requests);

        $paid = new \Mercurius\Llm\ChatResponse('нет', [], \Mercurius\Llm\FinishReason::Stop, new \Mercurius\Llm\Usage(1, 1, costUsd: 0.5), 'm', 'g');
        foreach ([static fn(LlmSleepJudge $j): array => $j->judge([[$a, $b]]), static fn(LlmSleepJudge $j): array => $j->merge([[$a, $b]])] as $ask) {
            $llm = new ScriptedLlm([$paid]);
            $ask(new LlmSleepJudge($llm, static fn(): array => ['one', 'two'], new NullLogger(), static fn(): float => 0.5));
            self::assertCount(1, $llm->requests, 'the cap of the night stops the next model');
        }
    }

    public function testAVerdictIsPaidForOnce(): void {
        $a = $this->add('Владелец живёт в Паттайе');
        $b = $this->add('Владелец переехал в Таиланд и живёт в Паттайе');
        $inner = new class implements SleepJudge {
            public int $asked = 0;

            public function judge(array $pairs): array {
                $this->asked += count($pairs);
                return array_map(static fn(array $p): Verdict => new Verdict(Verdict::SAME, 0.9), $pairs);
            }

            public function spent(): array {
                return [0, 0, 0.0];
            }
        };
        $judge = new CachedJudge($inner, $cache = new InMemoryVerdictCache(), '1');

        $judge->judge([[$a, $b]]);
        $again = $judge->judge([[$a, $b]]);

        self::assertSame(1, $inner->asked);
        self::assertSame(Verdict::SAME, $again[0]?->label);
        $cache->forgetFact($a->id);
        self::assertSame([], $cache->verdicts, 'a forgotten fact leaves the cache');
    }

    /**
     * @param \Closure(Fact, Fact): ?Verdict $say
     * @param list<?string> $texts what the model writes for the pairs to merge
     */
    private function nightWithMerges(\Closure $say, array $texts): string {
        $consolidation = new Consolidation($this->store, new MemoryProposals($this->store, $this->analyzer, new ContentScreen(), 'k'), $this->journal, function (MemoryProposal $p): bool {
            $this->shown[] = $p;
            return true;
        }, static fn(string $t): bool => true);
        $model = new class($say, $texts) implements SleepJudge, SleepMerger {
            /**
             * @param \Closure(Fact, Fact): ?Verdict $say
             * @param list<?string> $texts
             */
            public function __construct(private readonly \Closure $say, private readonly array $texts) {}

            public function judge(array $pairs): array {
                return array_map(fn(array $p): ?Verdict => ($this->say)($p[0], $p[1]), $pairs);
            }

            public function merge(array $pairs): array {
                return array_slice($this->texts, 0, count($pairs));
            }

            /** @return array{int, int, float} */
            public function spent(): array {
                return [0, 0, 0.0];
            }
        };
        $consolidation->useJudge($model);
        $consolidation->useMerger($model);
        return $consolidation->run(true);
    }

    public function testADetailAddedBecomesACardMergeAndARefusedTextNone(): void {
        // spec: brief/memory.md#слияние
        $this->add('Сервер pve-01 стоит в Хельсинки, в стойке у окна');
        $this->add('Сервер pve-01 стоит в Хельсинки, у него 128 ГБ памяти');
        $detail = static fn(Fact $a, Fact $b): Verdict => new Verdict(Verdict::ADDS_DETAIL, 0.9);

        $report = $this->nightWithMerges($detail, ['Сервер pve-01 стоит в Хельсинки, в стойке у окна, у него 128 ГБ памяти']);

        self::assertCount(1, $this->shown);
        self::assertSame(MemoryProposal::MERGE, $this->shown[0]->kind);
        $card = $this->shown[0];
        self::assertNotNull($card->mergeWith);
        self::assertStringContainsString(sprintf(\Mercurius\I18n\t('app.consolidation.merge_card'), (int) $card->factId, $card->mergeWith, $card->id), $report);

        $this->store = new InMemoryMemoryStore();
        $this->journal = new InMemoryConsolidationJournal();
        $this->shown = [];
        $this->add('Сервер pve-01 стоит в Хельсинки, в стойке у окна');
        $this->add('Сервер pve-01 стоит в Хельсинки, у него 128 ГБ памяти');
        $report = $this->nightWithMerges($detail, ['Сервер pve-01 стоит в Хельсинки, у него 64 ГБ памяти']);

        self::assertSame([], $this->shown, 'a text that changed a number does not reach the owner');
        self::assertStringContainsString(sprintf(\Mercurius\I18n\t('app.consolidation.merge_refused'), 1), $report);
    }

    public function testTheModelWritesAMergeAndAFactWithASecretIsNotSent(): void {
        $a = $this->add('Сервер pve-01 стоит в Хельсинки');
        $b = $this->add('У pve-01 128 ГБ памяти');
        $secret = $this->add('Пароль от pve-01: sk-or-v1-0123456789abcdef0123456789abcdef0123456789abcdef');
        $llm = new ScriptedLlm([ScriptedLlm::text('{"merged": [{"pair": 1, "text": "Сервер pve-01 стоит в Хельсинки, 128 ГБ памяти"}, {"pair": 5, "text": "x"}]}')]);
        $judge = new LlmSleepJudge($llm, static fn(): array => ['openrouter:first/model'], new NullLogger());

        $texts = $judge->merge([[$a, $secret], [$a, $b]]);

        self::assertSame([null, 'Сервер pve-01 стоит в Хельсинки, 128 ГБ памяти'], $texts);
        self::assertCount(1, $llm->requests);
        self::assertStringNotContainsString('sk-or-v1', $llm->requests[0]->messages[1]->content);
        self::assertSame(1, $judge->spent()[0]);
    }

    public function testTheModelGivesSearchWordsAndTheNightSaysSoEvenWhenMemoryDidNotChange(): void {
        // spec: brief/memory.md#ночное-обогащение
        $a = $this->add('Сервер pve-01 стоит в Хельсинки');
        $secret = $this->add('Пароль от pve-01: sk-or-v1-0123456789abcdef0123456789abcdef0123456789abcdef');
        $llm = new ScriptedLlm([
            ScriptedLlm::text('{"facts": [{"fact": 1, "words": ["гипервизор", 7], "spellings": [["pve", "proxmox"], ["x"]]}, {"fact": 9, "words": ["x"]}]}'),
            ScriptedLlm::text('{"facts": []}'),
        ]);
        $judge = new LlmSleepJudge($llm, static fn(): array => ['openrouter:first/model'], new NullLogger());

        $found = $judge->enrich([$secret, $a], true);

        self::assertSame([null, [['гипервизор'], [['pve', 'proxmox']]]], $found);
        self::assertStringNotContainsString('sk-or-v1', $llm->requests[0]->messages[1]->content);
        self::assertStringContainsString('Chinese', $llm->requests[0]->messages[0]->content, 'translations asked only when on');
        $judge->enrich([$a], false);
        self::assertStringNotContainsString('Chinese', $llm->requests[1]->messages[0]->content);

        $consolidation = new Consolidation($this->store, new MemoryProposals($this->store, $this->analyzer, new ContentScreen(), 'k'), $this->journal, static fn(MemoryProposal $p): bool => true, static fn(string $t): bool => true);
        $consolidation->run(true);
        $consolidation->useEnrichment(new Enrichment($this->store, $this->analyzer, new ContentScreen(), new class implements SleepEnricher {
            public function enrich(array $facts, bool $translate): array {
                return array_map(static fn(Fact $f): array => [['гипервизор'], []], $facts);
            }

            public function spent(): array {
                return [1, 300, 0.002];
            }
        }, static fn(): bool => false));

        $report = $consolidation->run();

        self::assertStringContainsString(sprintf(\Mercurius\I18n\t('app.consolidation.enriched'), 2, 1), $report, 'the night ran though memory did not change; a word in another script than the fact is not kept');
        self::assertStringContainsString(sprintf(\Mercurius\I18n\t('app.consolidation.model_spent'), 1, 300, 0.002), $report);
    }

    public function testAMergedTextIsCheckedByAnotherModelAndWithOneModelByNobody(): void {
        // spec: brief/memory.md#слияние
        $a = $this->add('Сервер pve-01 стоит в Хельсинки');
        $b = $this->add('У pve-01 128 ГБ памяти');
        $merged = 'Сервер pve-01 стоит в Хельсинки, у него 128 ГБ памяти';
        $llm = new ScriptedLlm([
            new \Mercurius\Llm\LlmException(\Mercurius\Llm\ErrorKind::RateLimited, 'down'),
            ScriptedLlm::text('{"merged": [{"pair": 1, "text": "' . $merged . '"}]}'),
            ScriptedLlm::text('{"checks": [{"pair": 1, "kept": true, "lost": []}, {"pair": 2, "kept": false, "lost": ["128 ГБ"]}]}'),
        ]);
        $judge = new LlmSleepJudge($llm, static fn(): array => ['openrouter:first/model', 'openrouter:second/model', 'openrouter:third/model'], new NullLogger());

        $judge->merge([[$a, $b]]);
        $checks = $judge->verify([[$a, $b, $merged], [$a, $b, 'Сервер pve-01 стоит в Хельсинки']]);

        self::assertSame([true, false], $checks);
        self::assertSame(['openrouter:first/model', 'openrouter:second/model', 'openrouter:first/model'], array_map(static fn($r) => $r->model, $llm->requests), 'the model that wrote the text does not check it');
        self::assertStringContainsString($merged, $llm->requests[2]->messages[1]->content);

        // many merges go in batches, as pairs to the judge: one long answer would not fit the time of a call
        $batches = new ScriptedLlm([
            ScriptedLlm::text('{"merged": [{"pair": 1, "text": "' . $merged . '"}]}'),
            ScriptedLlm::text('{"checks": [' . implode(', ', array_map(static fn(int $n): string => '{"pair": ' . $n . ', "kept": true}', range(1, LlmSleepJudge::BATCH))) . ']}'),
            ScriptedLlm::text('{"checks": [{"pair": 1, "kept": false}, {"pair": 2, "kept": true}]}'),
        ]);
        $many = new LlmSleepJudge($batches, static fn(): array => ['openrouter:first/model', 'openrouter:second/model'], new NullLogger());
        $many->merge([[$a, $b]]);
        $checked = $many->verify(array_fill(0, LlmSleepJudge::BATCH + 2, [$a, $b, $merged]));
        self::assertCount(3, $batches->requests);
        self::assertSame([...array_fill(0, LlmSleepJudge::BATCH, true), false, true], $checked);

        $single = new ScriptedLlm([ScriptedLlm::text('{"merged": [{"pair": 1, "text": "' . $merged . '"}]}')]);
        $alone = new LlmSleepJudge($single, static fn(): array => ['openrouter:only/model'], new NullLogger());
        $alone->merge([[$a, $b]]);
        self::assertSame([null], $alone->verify([[$a, $b, $merged]]), 'nobody else to check it');
        self::assertCount(1, $single->requests);
    }

    public function testTheModelWritesFactsOfAPlaceFromItsTalkAndNothingAboutItself(): void {
        // spec: brief/memory.md#сон-проекта
        $known = $this->add('Сервер проекта pve-01 стоит в Хельсинки');
        $llm = new ScriptedLlm([ScriptedLlm::text('{"facts": [{"text": "Бэкапы проекта лежат в /srv/backup", "words": ["резервные копии", 5]}, {"text": " "}]}')]);
        $judge = new LlmSleepJudge($llm, static fn(): array => ['openrouter:first/model'], new NullLogger());

        self::assertSame([], $judge->notes('  ', [$known]), 'no talk — no call');
        self::assertCount(0, $llm->requests);
        $notes = $judge->notes("user: бэкапы в /srv/backup, пароль sk-or-v1-0123456789abcdef0123456789abcdef0123456789abcdef\nassistant: понял", [$known]);

        self::assertSame([['Бэкапы проекта лежат в /srv/backup', ['резервные копии']]], $notes);
        $asked = $llm->requests[0]->messages[1]->content;
        self::assertStringContainsString($known->text, $asked, 'what the place knows goes with the talk');
        self::assertStringNotContainsString('sk-or-v1', $asked);
        // a switch of the agent itself («sleep of the project is on») is not a fact of the project: it was written once
        self::assertStringContainsString('settings', $llm->requests[0]->messages[0]->content);
    }

    public function testTheModelWritesQuestionsToFactsWithoutTheirSecrets(): void {
        // spec: brief/memory.md#самопроверка-поиска
        $a = $this->add('Сервер pve-01 стоит в Хельсинки');
        $secret = $this->add('Пароль от pve-01: sk-or-v1-0123456789abcdef0123456789abcdef0123456789abcdef');
        $llm = new ScriptedLlm([ScriptedLlm::text('{"facts": [{"fact": 1, "questions": ["где размещён гипервизор", 7, ""]}, {"fact": 9, "questions": ["x"]}]}')]);
        $judge = new LlmSleepJudge($llm, static fn(): array => ['openrouter:first/model'], new NullLogger());

        self::assertSame([[], ['где размещён гипервизор']], $judge->questions([$secret, $a]));
        self::assertStringNotContainsString('sk-or-v1', $llm->requests[0]->messages[1]->content);
        self::assertSame('low', $llm->requests[0]->reasoningEffort);
    }

    public function testANightStopsCallingTheModelOnceItsDollarCapIsSpent(): void {
        // spec: brief/memory.md#потолок-ночи-в-долларах
        $a = $this->add('Владелец живёт в Паттайе');
        $b = $this->add('Владелец переехал в Таиланд и живёт в Паттайе');
        $paid = static fn(string $text): \Mercurius\Llm\ChatResponse => new \Mercurius\Llm\ChatResponse($text, [], \Mercurius\Llm\FinishReason::Stop, new \Mercurius\Llm\Usage(100, 10, costUsd: 0.03), 'test/model', 'gen');
        $llm = new ScriptedLlm([
            $paid('{"verdicts": [{"pair": 1, "label": "adds_detail", "confidence": 0.9, "newer": null}]}'),
            $paid('{"verdicts": []}'),
        ]);
        $cap = 0.05;
        $judge = new LlmSleepJudge($llm, static fn(): array => ['openrouter:first/model'], new NullLogger(), static function () use (&$cap): float {
            return $cap;
        });

        $judge->judge([[$a, $b]]);
        $judge->judge([[$a, $b]]);
        self::assertCount(2, $llm->requests, 'under the cap the night calls');
        self::assertSame([null], $judge->merge([[$a, $b]]), 'spent 0.06 of 0.05: no merge');
        self::assertSame([null], $judge->enrich([$a], false), 'and no search words');
        self::assertSame([null], $judge->judge([[$a, $b]]));
        self::assertCount(2, $llm->requests);

        self::assertSame([2, 220, 0.06], array_map(static fn($v) => is_float($v) ? round($v, 4) : $v, $judge->spent()));
        $cap = 0.0;
        $judge->judge([[$a, $b]]);
        self::assertCount(3, $llm->requests, 'a new night starts from zero; 0 means no cap');
    }

    public function testTheModelsAnswerIsReadAndAFailingModelGivesWayToTheNext(): void {
        $a = $this->add('Владелец живёт в Паттайе');
        $b = $this->add('Владелец переехал в Таиланд и живёт в Паттайе');
        $llm = new ScriptedLlm([
            new \Mercurius\Llm\LlmException(\Mercurius\Llm\ErrorKind::RateLimited, 'down'),
            ScriptedLlm::text('{"verdicts": [{"pair": 1, "label": "same", "confidence": 0.95, "newer": null}, {"pair": 7, "label": "same", "confidence": 1}]}'),
        ]);
        $judge = new LlmSleepJudge($llm, static fn(): array => ['openrouter:first/model', 'openrouter:second/model'], new NullLogger());

        $verdicts = $judge->judge([[$a, $b]]);

        self::assertSame(Verdict::SAME, $verdicts[0]?->label);
        self::assertSame(['openrouter:first/model', 'openrouter:second/model'], array_map(static fn($r) => $r->model, $llm->requests));
        self::assertSame(1, $judge->spent()[0], 'only an answered call counts');
        // a model that reasons would spend the whole answer on reasoning and leave no JSON
        self::assertSame(['low', 'low'], array_map(static fn($r) => $r->reasoningEffort, $llm->requests));
        self::assertGreaterThanOrEqual(2400, $llm->requests[0]->maxTokens);
        self::assertSame([], LlmSleepJudge::verdicts('{"verdicts": [{"pair": 1, "label": "maybe", "confidence": 2}]}', [0]), 'an answer outside the schema is not used');
    }
}
