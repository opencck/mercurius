<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Web;

use Amp\Cancellation;
use Amp\NullCancellation;
use Mercurius\Search\SearchProvider;
use Mercurius\Search\SearchResult;
use Mercurius\Search\SearchUsage;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\Web\WebSearchTool;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\InMemoryLlmCallRepository;
use OpenCCK\Test\Support\InMemoryRunRepository;
use PHPUnit\Framework\TestCase;

/**
 * spec: brief/internet.md#как-сделано-поиск-чтение-и-браузер — a search that calls a model is a model call of the run: in llm_calls and the budget
 */
final class WebSearchToolTest extends TestCase {
    private static function provider(?SearchUsage $usage): SearchProvider {
        return new class($usage) implements SearchProvider {
            public function __construct(private readonly ?SearchUsage $usage) {}

            public function name(): string {
                return 'openrouter';
            }

            public function search(string $query, int $limit = 5, ?Cancellation $cancellation = null): SearchResult {
                return new SearchResult('openrouter', [], 'Ответ.', $this->usage);
            }
        };
    }

    public function testASearchThroughAModelIsCountedToTheRun(): void {
        $runs = new InMemoryRunRepository();
        $run = $runs->start(5, 1, 'm', new RunLimits(30, 100_000, 900, 120));
        self::assertNotNull($run);
        $calls = new InMemoryLlmCallRepository();
        $tool = new WebSearchTool(self::provider(new SearchUsage('perplexity/sonar', 1200, 300, 0.0123)));
        $tool->useAccounting($calls, $runs);

        $result = $tool->execute(['query' => 'php 8.6'], new ToolContext($run->id, 5, new Member(1, MemberType::Human, Role::admin(), null), new NullCancellation()));

        self::assertFalse($result->isError);
        self::assertCount(1, $calls->calls);
        $call = $calls->calls[0];
        self::assertSame(['web_search', 'openrouter:perplexity/sonar', 1200, 300, 0.0123, $run->id, 5], [$call->purpose, $call->model, $call->inputTokens, $call->outputTokens, $call->costUsd, $call->runId, $call->conversationId]);
        self::assertSame(1500, $runs->find($run->id)?->tokensUsed, 'in the budget of the run');
    }

    /** spec: brief/operations.md#расход-что-знает-агент */
    public function testASearchWhoseProviderNamesNoPriceIsEstimated(): void {
        $runs = new InMemoryRunRepository();
        $run = $runs->start(5, 1, 'm', new RunLimits(30, 100_000, 900, 120));
        self::assertNotNull($run);
        $calls = new InMemoryLlmCallRepository();
        $catalog = new \OpenCCK\Test\Support\InMemoryModelStores();
        $catalog->replace('openrouter', [new \Mercurius\Llm\ModelCatalog\ModelInfo('perplexity/sonar', 'Sonar', 1000, 0.001, 0.01)]);
        $tool = new WebSearchTool(self::provider(new SearchUsage('perplexity/sonar', 100, 10, null, 4)));
        $tool->useAccounting($calls, $runs, new \OpenCCK\App\Agent\Model\CallCost($catalog));

        $tool->execute(['query' => 'php 8.6'], new ToolContext($run->id, 5, new Member(1, MemberType::Human, Role::admin(), null), new NullCancellation()));

        self::assertEqualsWithDelta(0.2, $calls->calls[0]->costUsd, 1e-9);
        self::assertSame(4, $calls->calls[0]->reasoningTokens);
    }

    public function testACutSearchTellsTheAgentFirstAndAFailedPaidAttemptIsAccounted(): void {
        $usage = new SearchUsage('perplexity/sonar', 100, 10, 0.01);
        foreach ([
            new SearchResult('openrouter', [], 'Полов', $usage, true, [['gemini', $usage]]),
            new \Mercurius\Search\SearchException('оборван', [['gemini', $usage]]),
        ] as $outcome) {
            $runs = new InMemoryRunRepository();
            $run = $runs->start(5, 1, 'm', new RunLimits(30, 100_000, 900, 120));
            self::assertNotNull($run);
            $calls = new InMemoryLlmCallRepository();
            $tool = new WebSearchTool(new class($outcome) implements SearchProvider {
                public function __construct(private readonly SearchResult|\Mercurius\Search\SearchException $outcome) {}

                public function name(): string {
                    return 'openrouter';
                }

                public function search(string $query, int $limit = 5, ?Cancellation $cancellation = null): SearchResult {
                    return $this->outcome instanceof SearchResult ? $this->outcome : throw $this->outcome;
                }
            });
            $tool->useAccounting($calls, $runs);

            $result = $tool->execute(['query' => 'php'], new ToolContext($run->id, 5, new Member(1, MemberType::Human, Role::admin(), null), new NullCancellation()));

            $answered = $outcome instanceof SearchResult;
            self::assertSame(['gemini:perplexity/sonar', 'length', 'empty'], [$calls->calls[0]->model, $calls->calls[0]->finishReason, $calls->calls[0]->errorKind]);
            self::assertSame($answered ? 'length' : null, $calls->calls[1]->finishReason ?? null);
            self::assertSame($answered ? \Mercurius\I18n\t('tool.web_search.cut_note') : null, $result->notice);
            self::assertSame($answered ? 220 : 110, $runs->find($run->id)?->tokensUsed, 'all of it in the budget of the run');
        }
    }

    public function testASearchWithoutAModelCostsTheRunNothing(): void {
        $runs = new InMemoryRunRepository();
        $run = $runs->start(5, 1, 'm', new RunLimits(30, 100_000, 900, 120));
        self::assertNotNull($run);
        $calls = new InMemoryLlmCallRepository();
        $tool = new WebSearchTool(self::provider(null));
        $tool->useAccounting($calls, $runs);

        $tool->execute(['query' => 'php 8.6'], new ToolContext($run->id, 5, new Member(1, MemberType::Human, Role::admin(), null), new NullCancellation()));

        self::assertSame([], $calls->calls);
        self::assertSame(0, $runs->find($run->id)?->tokensUsed);
    }
}
