<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Trace;

use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\Message;
use Mercurius\Llm\ToolDefinition;
use Mercurius\Llm\Usage;
use OpenCCK\App\Agent\Trace\RequestObserver;
use OpenCCK\Domain\Agent\CacheMissCause;
use OpenCCK\Domain\Agent\RequestKind;
use OpenCCK\Domain\Agent\RequestObservation;
use OpenCCK\Domain\Agent\RequestPart;
use OpenCCK\Domain\Agent\RequestShape;
use OpenCCK\Domain\Entity\LlmCall;
use OpenCCK\Test\Support\InMemoryLlmCallRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** spec: brief/operations.md#наблюдение-запроса-и-причина-промаха-кеша */
final class RequestObserverTest extends TestCase {
    private InMemoryLlmCallRepository $calls;
    private RequestObserver $observer;
    private float $now = 1000.0;

    protected function setUp(): void {
        $this->calls = new InMemoryLlmCallRepository();
        $this->observer = $this->observer();
    }

    private function observer(?string $key = 'a key of a test'): RequestObserver {
        return new RequestObserver($this->calls, $key, new NullLogger(), fn(): float => $this->now);
    }

    /** @param list<string> $messages */
    private static function request(array $messages = ['one', 'two'], string $tool = 'Reads', string $system = 'prompt', string $model = 'a/one', ?string $effort = null): ChatRequest {
        return new ChatRequest($model, [Message::system($system), ...array_map(Message::user(...), $messages)], [new ToolDefinition('read', $tool, ['type' => 'object'])], reasoningEffort: $effort);
    }

    /** A call as the loop makes it: observed, then recorded. */
    private function call(ChatRequest $request, ?Usage $usage = null, RequestShape $shape = new RequestShape(head: 1), int $conversation = 1): RequestObservation {
        $usage ??= new Usage(inputTokens: 100, cacheReadTokens: 0, cacheWriteTokens: 9900);
        $seen = $this->observer->observe($conversation, $request, $shape, $usage, 1.0);
        self::assertNotNull($seen);
        $this->calls->record(new LlmCall($conversation, 'agent', $request->model, 'stop', null, max(0, $usage->inputTokens), 1, max(0, $usage->cacheReadTokens), max(0, $usage->cacheWriteTokens), 0, null, 5, observation: $seen));
        $this->now += 10.0;
        return $seen;
    }

    public function testTheFirstCallOfAConversation(): void {
        $seen = $this->call(self::request());
        self::assertSame(CacheMissCause::First, $seen->miss);
        self::assertNull($seen->diff);
        self::assertSame(['openrouter:a/one', 2, 1], [$seen->requestModel, $seen->messages, $seen->headMessages]);
        self::assertNotNull($seen->fpAll);
    }

    public function testARequestThatIsOnlyLongerHasNoDiffAndNoMiss(): void {
        $this->call(self::request());
        $seen = $this->call(self::request(['one', 'two', 'three']), new Usage(inputTokens: 50, cacheReadTokens: 10_000));
        self::assertSame([], $seen->diff);
        self::assertSame(-1, $seen->divergedAt);
        self::assertNull($seen->miss);
        self::assertSame([], $seen->notes());
    }

    public function testAChangedDescriptionOfAToolIsNamed(): void {
        $this->call(self::request());
        $seen = $this->call(self::request(tool: 'Reads, in other words'));
        self::assertSame([RequestPart::Tools], $seen->diff);
        self::assertSame(CacheMissCause::Tools, $seen->miss);
        self::assertSame(['cache_miss' => 'tools', 'request_diff' => 'tools', 'idle_ms' => 9000], $seen->notes());
    }

    public function testADiffIsToldWithoutAMissToo(): void {
        $this->call(self::request());
        $seen = $this->call(self::request(['one', 'two changed']), new Usage(inputTokens: 100, cacheReadTokens: 9_900));
        self::assertSame([RequestPart::Tail], $seen->diff);
        self::assertSame(2, $seen->divergedAt);
        self::assertNull($seen->miss);
    }

    public function testThePlaceOfTheFirstChangeNamesTheCause(): void {
        $shape = new RequestShape(head: 2, summary: true);
        $base = ['summary', 'history', 'run'];
        $this->call(self::request($base), shape: $shape);
        $seen = $this->call(self::request(['another summary', 'history', 'run']), shape: $shape);
        self::assertSame([CacheMissCause::Summary, 1, [RequestPart::Head]], [$seen->miss, $seen->divergedAt, $seen->diff]);

        $seen = $this->call(self::request(['another summary', 'moved', 'run']), shape: $shape);
        self::assertSame([CacheMissCause::Window, 2], [$seen->miss, $seen->divergedAt]);

        $seen = $this->call(self::request(['another summary', 'moved', 'run changed']), shape: $shape);
        self::assertSame([CacheMissCause::Tail, 3, [RequestPart::Tail]], [$seen->miss, $seen->divergedAt, $seen->diff]);

        $seen = $this->call(self::request(['another summary', 'moved', 'run changed'], system: 'new prompt'), shape: $shape);
        self::assertSame([CacheMissCause::System, 0], [$seen->miss, $seen->divergedAt]);

        $seen = $this->call(self::request(['another summary', 'moved', 'run changed'], system: 'new prompt', effort: 'high'), shape: $shape);
        self::assertSame(CacheMissCause::Effort, $seen->miss);
    }

    public function testTheHistoryOfTheNextRunTakesInTheRunBefore(): void {
        $this->call(self::request(['old', 'run']), shape: new RequestShape(head: 1));
        $seen = $this->call(self::request(['old', 'run', 'answer', 'next']), new Usage(inputTokens: 10, cacheReadTokens: 10_000), new RequestShape(head: 3));
        self::assertSame([[], -1], [$seen->diff, $seen->divergedAt]);
    }

    public function testAnAnnouncedCompactionWinsOverTheDiffAndIsToldOnce(): void {
        $this->call(self::request());
        $this->observer->announce(1, CacheMissCause::Prune);
        $this->observer->announce(1, CacheMissCause::Compaction);
        $seen = $this->call(self::request(['summary', 'two']));
        self::assertSame(CacheMissCause::Prune, $seen->miss, 'the first cause names the break');
        self::assertSame([RequestPart::Head], $seen->diff);
        self::assertSame(CacheMissCause::Window, $this->call(self::request(['other', 'two']))->miss);
    }

    public function testACallNothingRepeatsIsNotComparedWithLater(): void {
        $this->call(self::request());
        $closing = new ChatRequest('a/one', [...self::request()->messages, Message::user('sum up')]);
        self::assertSame(CacheMissCause::Closing, $this->call($closing, shape: new RequestShape(RequestKind::Closing, 1, 1))->miss);
        $once = $this->call(self::request(['one', 'two', 'a note'], effort: 'low'), new Usage(inputTokens: 100, cacheReadTokens: 9_900), new RequestShape(RequestKind::Once, 1, 1));
        self::assertSame([RequestPart::Effort], $once->diff, 'the one-off note is not a part of the request');
        self::assertSame([], $this->call(self::request(['one', 'two', 'three']), new Usage(inputTokens: 100, cacheReadTokens: 9_900))->diff);
    }

    public function testEachModelIsComparedWithItsOwnLastCall(): void {
        $this->call(self::request());
        self::assertSame(CacheMissCause::Model, $this->call(self::request(model: 'b/two'))->miss);
        $back = $this->call(self::request(['one', 'two', 'three']), new Usage(inputTokens: 100, cacheReadTokens: 9_900));
        self::assertSame([[], null], [$back->diff, $back->miss]);
    }

    public function testNothingChangedIsExpiredAfterALongPauseAndTheProviderAfterAShortOne(): void {
        $this->call(self::request());
        self::assertSame(CacheMissCause::Provider, $this->call(self::request())->miss);
        $this->now += 600.0;
        $seen = $this->call(self::request());
        self::assertSame(CacheMissCause::Expired, $seen->miss);
        self::assertSame(609_000, $seen->idleMs);
    }

    public function testAProviderWithoutACacheHasNoMisses(): void {
        $plain = new Usage(inputTokens: 10_000);
        $this->call(self::request(), $plain);
        self::assertNull($this->call(self::request(['one', 'changed']), $plain)->miss);
    }

    public function testASmallLossIsNotAMiss(): void {
        $this->call(self::request(), new Usage(inputTokens: 1_500, cacheWriteTokens: 300));
        self::assertNull($this->call(self::request(['one', 'changed']), new Usage(inputTokens: 1_800))->miss);
    }

    public function testAfterARestartTheStoreTellsTheRequestBefore(): void {
        $this->call(self::request());
        $this->observer = $this->observer();
        $seen = $this->call(self::request(tool: 'New words'));
        self::assertSame([CacheMissCause::Tools, [RequestPart::Tools]], [$seen->miss, $seen->diff]);

        $this->observer = $this->observer();
        $seen = $this->call(self::request(['one', 'two changed', 'three'], tool: 'New words'));
        self::assertSame([[RequestPart::Tail], 2], [$seen->diff, $seen->divergedAt], 'the place is known to the part');
    }

    public function testCallsFromBeforeTheObservationAreUnknown(): void {
        $this->calls->record(new LlmCall(1, 'agent', 'a/one', 'stop', null, 100, 1, 0, 0, 0, null, 5));
        self::assertSame(CacheMissCause::Unknown, $this->call(self::request())->miss);
    }

    public function testWithoutAKeyNothingIsWrittenAndTheComparisonStillWorks(): void {
        $this->observer = $this->observer(null);
        $first = $this->call(self::request());
        self::assertSame([null, null, null, null], [$first->fpTools, $first->fpSystem, $first->fpHead, $first->fpAll]);
        self::assertSame(CacheMissCause::Tools, $this->call(self::request(tool: 'New words'))->miss);
    }

    public function testAFailedCallIsMeasuredAndNotJudged(): void {
        $this->call(self::request());
        $seen = $this->observer->observe(1, self::request(['changed']), new RequestShape(head: 1, predicted: 77, anchored: true), null, 1.0);
        self::assertNotNull($seen);
        self::assertSame([null, null, 77, true], [$seen->miss, $seen->diff, $seen->predicted, $seen->anchored]);
        self::assertSame([], $this->call(self::request(['one', 'two', 'three']), new Usage(cacheReadTokens: 9_900))->diff, 'the next one is compared with the call that went through');
    }

    public function testTheSizeIsToldInCharactersOfTwoKinds(): void {
        $seen = $this->call(new ChatRequest('a/one', [Message::system('Правила ab'), Message::user('привет'), Message::assistant('', [new \Mercurius\Llm\ToolCall('c', 'read', '{"q":"я"}')])], [new ToolDefinition('read', 'Читает', [])]));
        self::assertSame([3 + 4 + 2, 7 + 6], [$seen->fixedAscii, $seen->fixedOther]);
        self::assertSame([4 + 8, 6 + 1], [$seen->msgAscii, $seen->msgOther]);
    }

    public function testAFailureOfTheStoreDoesNotReachTheRun(): void {
        $this->calls->failObserved = true;
        self::assertSame(CacheMissCause::Unknown, $this->call(self::request())->miss);
    }

    public function testOnlyTheLatestConversationsAreKeptInMemory(): void {
        $observer = $this->observer(null);
        $look = static fn(int $conversation): ?RequestObservation => $observer->observe($conversation, self::request(), new RequestShape(head: 1), new Usage(cacheWriteTokens: 9_900), 1.0);
        for ($i = 1; $i <= 300; $i++) {
            $look($i);
        }
        self::assertSame(CacheMissCause::Provider, $look(300)?->miss, 'compared with the call before');
        self::assertSame(CacheMissCause::First, $look(1)?->miss, 'forgotten');
    }
}
