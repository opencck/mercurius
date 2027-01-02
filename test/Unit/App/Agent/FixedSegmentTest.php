<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\ChatResponse;
use OpenCCK\App\Agent\FixedSegment;
use OpenCCK\App\Agent\Trace\RequestObserver;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\ScriptedLlm;
use Psr\Log\NullLogger;

/** spec: brief/agent-loop.md#постоянная-часть-отрезком */
final class FixedSegmentTest extends AsyncTestCase {
    public function testTheFixedPartIsTheRequestLessItsMessages(): void {
        // 10 000 tokens stand, a character of the messages takes half a token
        $segment = FixedSegment::of([['tokens' => 30_000, 'chars' => 40_000], ['tokens' => 10_500, 'chars' => 1000], ['tokens' => 12_000, 'chars' => 4000]]);
        self::assertSame(10_000, $segment->tokens);
        self::assertTrue($segment->measured);
    }

    public function testRequestsOfOneSizeTellNothingOfTheWeightOfACharacter(): void {
        $segment = FixedSegment::of([['tokens' => 10_500, 'chars' => 1000], ['tokens' => 10_600, 'chars' => 1100]]);
        self::assertSame(10_250, $segment->tokens);
        self::assertFalse($segment->measured);
        self::assertFalse(FixedSegment::of([['tokens' => 500, 'chars' => 0], ['tokens' => 400, 'chars' => 5000]])->measured, 'more text and fewer tokens');
    }

    public function testItIsNeverLessThanNothingNorMoreThanTheRequest(): void {
        self::assertSame(0, FixedSegment::of([['tokens' => 10, 'chars' => 1000]])->tokens);
        self::assertSame(10, FixedSegment::of([['tokens' => 10, 'chars' => 0]])->tokens);
    }

    private static function took(int $tokens): ChatResponse {
        return ScriptedLlm::text('ок', $tokens);
    }

    /** @return list<?int> */
    private function fixed(bool $segment, ?string $key = 'key'): array {
        $stack = new AgentStack(new ScriptedLlm([self::took(10_010), self::took(12_510), self::took(40_000)]));
        $stack->loop->useRequestObserver(new RequestObserver($stack->calls, $key, new NullLogger()));
        if ($segment) {
            $stack->loop->useFixedSegment();
        }
        foreach (['раз', str_repeat('б', 5000), str_repeat('в', 9000)] as $text) {
            $stack->say($text);
            $stack->scheduler->awaitIdle();
        }
        return array_map(static fn(\OpenCCK\Domain\Entity\LlmCall $c): ?int => $c->fixedTokens, $stack->calls->calls);
    }

    public function testTheSegmentIsKeptWithTheCallsOfAConversation(): void {
        $fixed = $this->fixed(true);
        self::assertCount(3, $fixed);
        self::assertEqualsWithDelta(10_000, $fixed[0], 20, 'one request: four characters a token');
        self::assertEqualsWithDelta(10_000, $fixed[1], 20, 'the smallest request less its messages');
        self::assertGreaterThan(9000, $fixed[2]);
        self::assertLessThan(10_011, $fixed[2], 'the conversation grew, the prompt did not');
    }

    public function testWithTheSwitchOffOrWithoutFingerprintsTheShareIsKept(): void {
        $share = $this->fixed(false);
        self::assertNotSame($share, $this->fixed(true));
        self::assertSame($share, $this->fixed(true, null));
    }
}
