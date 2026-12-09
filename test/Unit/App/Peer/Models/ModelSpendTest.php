<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Peer\Models;

use Amp\Cancellation;
use Amp\PHPUnit\AsyncTestCase;
use DateTimeImmutable;
use OpenCCK\App\Agent\Model\AccountQuotas;
use OpenCCK\App\Agent\SpendGuard;
use OpenCCK\App\Agent\Trace\Tracer;
use OpenCCK\App\Peer\Models\PeerModelProviders;
use OpenCCK\App\Service\TraceReports;
use OpenCCK\Domain\Agent\SpendQuery;
use OpenCCK\Domain\Agent\TraceSpan;
use OpenCCK\Domain\Entity\LlmCallRecord;
use OpenCCK\Test\Support\FakeTraceReports;
use OpenCCK\Test\Support\InMemoryLlmCallRepository;
use OpenCCK\Test\Support\InMemoryTraceRepository;
use Psr\Log\NullLogger;

use function Mercurius\I18n\t;

/**
 * What a model of a neighbour costs: nothing here, what it cost the neighbour shown beside; what this agent gave to
 * its neighbours, in its own reports.
 *
 * spec: brief/network.md#расход-и-стоимость-моделей-соседа
 */
final class ModelSpendTest extends AsyncTestCase {
    public function testNeighbourCallIsFreeInCaps(): void {
        $calls = new InMemoryLlmCallRepository();
        $calls->record(new LlmCallRecord(null, 'agent', 'peer-bob:glm', 'stop', null, 1000, 200, 0, 0, 0, 0.0, 10, remoteUsd: 5.0, remoteTokens: 1200));

        self::assertNull((new SpendGuard($calls, 1.0, 0.0, new NullLogger()))->exceeded());
    }

    public function testRemoteIsShownEvenWhenZero(): void {
        $row = ['calls' => 2, 'input' => 1000, 'output' => 500, 'cost' => 0.0, 'remoteTokens' => 1500, 'remote' => 0.0];
        $figures = new FakeTraceReports(models: [['model' => 'peer-bob:glm', ...$row]]);
        $figures->breakdown = [['chat' => null, 'chatId' => null, 'thread' => '', 'project' => null, 'person' => null, 'label' => 'peer-bob:glm', ...$row]];
        $reports = new TraceReports($figures, new InMemoryTraceRepository());
        $part = sprintf(t('service.trace_reports.remote_part'), '1 500', '$0.0000');

        self::assertStringContainsString($part, $reports->usage(1));
        self::assertStringContainsString($part, $reports->breakdown(new SpendQuery('model', new DateTimeImmutable('-1 day'), new DateTimeImmutable()), ''));
    }

    public function testOwnModelHasNoRemotePart(): void {
        $figures = new FakeTraceReports(models: [['model' => 'openrouter:x/y', 'calls' => 1, 'input' => 10, 'output' => 5, 'cost' => 0.01]]);

        $text = (new TraceReports($figures, new InMemoryTraceRepository()))->usage(1);

        self::assertStringNotContainsString(explode('%', t('service.trace_reports.remote_part'))[0], $text);
    }

    public function testUnreadableRemoteUsageIsMarked(): void {
        $figures = new FakeTraceReports(models: [['model' => 'peer-bob:glm', 'calls' => 1, 'input' => 10, 'output' => 5, 'cost' => 0.0, 'remoteTokens' => 15, 'remote' => null]]);

        $text = (new TraceReports($figures, new InMemoryTraceRepository()))->usage(1);

        self::assertStringContainsString(sprintf(t('service.trace_reports.remote_part'), '15', '?'), $text);
    }

    public function testTraceShowsBothNumbers(): void {
        $traces = new InMemoryTraceRepository();
        $tracer = new Tracer($traces, new \OpenCCK\Test\Support\InMemoryModelStores(), new NullLogger());
        $usage = new \Mercurius\Llm\Usage(100, 20, 0, 0, 0, 0.0, 0.25);
        $tracer->modelCalled(7, 'agent', new \Mercurius\Llm\ChatRequest('peer-bob:glm', []), new \Mercurius\Llm\ChatResponse('ok', [], \Mercurius\Llm\FinishReason::Stop, $usage, 'peer-bob:glm', 'g1'), null, 1.0);
        $tracer->idle();

        $text = (new TraceReports(new FakeTraceReports(), $traces))->trace(7) ?? '';

        self::assertStringContainsString('$0.0000', $text);
        self::assertStringContainsString(sprintf(t('service.trace_reports.remote_step'), '$0.2500'), $text);
    }

    public function testQuotaListsNeighbourLimit(): void {
        $limited = PeerModelProviders::quotaLines(['period' => 'day', 'models' => [], 'limit' => ['usd' => 2.0, 'tokens' => 50000, 'period' => 'day', 'usedUsd' => 0.5, 'usedTokens' => 1200, 'resetsAt' => 1_796_256_000]]);
        $free = PeerModelProviders::quotaLines(['period' => 'day', 'models' => [], 'limit' => ['usd' => null, 'tokens' => null, 'period' => 'day', 'usedUsd' => 0.0, 'usedTokens' => 300, 'resetsAt' => null]]);

        self::assertSame([
            sprintf(t('quota.peer_usd'), '$2.0000', '$0.5000'),
            sprintf(t('quota.peer_tokens'), '50 000', '1 200'),
            sprintf(t('quota.peer_resets'), '2026-12-03 00:00 UTC'),
        ], $limited);
        self::assertSame([sprintf(t('quota.peer_free'), '300', '$0.0000')], $free);
        self::assertSame([t('quota.peer_down')], PeerModelProviders::quotaLines(null));
    }

    public function testQuotasAskTheNeighboursConnectedNow(): void {
        $neighbours = ['peer-bob' => static fn(Cancellation $c): array => ['предел']];
        $quotas = new AccountQuotas(['openrouter' => static fn(Cancellation $c): array => ['баланс']]);
        $quotas->useMore(static function () use (&$neighbours): array {
            return $neighbours;
        });

        self::assertSame(['openrouter', 'peer-bob'], $quotas->providers());
        self::assertSame(['предел'], $quotas->of('peer-bob')?->lines);
        $neighbours = [];
        self::assertSame(['openrouter'], $quotas->providers());
        self::assertNull($quotas->of('peer-bob'));
    }

    public function testGivenToNeighboursSection(): void {
        $reports = new TraceReports(new FakeTraceReports(), new InMemoryTraceRepository());
        $since = null;
        $reports->useGiven(static function (DateTimeImmutable $from) use (&$since): array {
            $since = $from;
            return [['peer' => 'north', 'model' => 'opus', 'calls' => 3, 'tokens' => 4200, 'usd' => 0.12]];
        });

        $text = $reports->usage(7);

        self::assertStringContainsString(t('service.trace_reports.given_head'), $text);
        self::assertStringContainsString(sprintf(t('service.trace_reports.given_row'), 'north', 'opus', 3, '4 200', '$0.1200'), $text);
        self::assertInstanceOf(DateTimeImmutable::class, $since);
    }

    public function testMetrics(): void {
        $figures = new class implements \OpenCCK\Domain\Repository\MetricsRepository {
            public function runs(): array { return []; }
            public function models(): array { return []; }
            public function tools(): array { return []; }
            public function approvals(): array { return []; }
            public function subagents(): array { return []; }
            public function durations(array $bounds): array { return []; }
            public function subagentsPerRun(array $bounds): array { return ['buckets' => [], 'sum' => 0, 'count' => 0]; }
        };
        $given = static fn(): array => [
            'calls' => [['state' => 'completed', 'error' => null, 'calls' => 3, 'tokens' => 4200], ['state' => 'failed', 'error' => 'rate_limited', 'calls' => 1, 'tokens' => 0]],
            'refusals' => ['limit' => 2, 'loop' => 1],
        ];

        $text = (new \OpenCCK\App\Service\MetricsText($figures, given: $given))->render();

        self::assertStringContainsString('mercurius_given_model_calls_total{state="completed",error=""} 3', $text);
        self::assertStringContainsString('mercurius_given_model_calls_total{state="failed",error="rate_limited"} 1', $text);
        self::assertStringContainsString('mercurius_given_model_tokens_total 4200', $text);
        self::assertStringContainsString('mercurius_given_model_refusals_total{reason="limit"} 2', $text);
        self::assertStringNotContainsString('mercurius_given_model', (new \OpenCCK\App\Service\MetricsText($figures))->render(), 'nothing given, no metrics');
    }

    public function testNoGivenSectionWithoutCalls(): void {
        $reports = new TraceReports(new FakeTraceReports(), new InMemoryTraceRepository());
        $reports->useGiven(static fn(DateTimeImmutable $from): array => []);

        self::assertStringNotContainsString(t('service.trace_reports.given_head'), $reports->usage(7));
    }
}
