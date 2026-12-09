<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Domain\Agent;

use OpenCCK\Domain\Agent\TraceStep;
use PHPUnit\Framework\TestCase;

/**
 * How sure a cost is: OpenRouter reports it, for other providers it is an estimate by catalog prices, without either
 * it is unknown. The same rule for traces and for llm_calls.
 *
 * spec: brief/models.md#провайдеры-моделей-openrouter-и-openai
 */
final class CostStatusTest extends TestCase {
    public function testTheProviderTellsWhetherACostIsReportedOrEstimated(): void {
        self::assertSame(TraceStep::COST_ACTUAL, TraceStep::costStatusOf('z-ai/glm-5.3', 0.01));
        self::assertSame(TraceStep::COST_ACTUAL, TraceStep::costStatusOf('openrouter:z-ai/glm-5.3', 0.01));
        self::assertSame(TraceStep::COST_ESTIMATED, TraceStep::costStatusOf('openai:gpt-5.5', 0.01));
        self::assertSame(TraceStep::COST_UNKNOWN, TraceStep::costStatusOf('openai:gpt-5.5', null));
    }

    /** spec: brief/network.md#принимающая-сторона — a peer's model costs nothing here: its cost is the peer's */
    public function testAModelOfAPeerHasItsOwnStatus(): void {
        self::assertSame(TraceStep::COST_PEER, TraceStep::costStatusOf('peer-north:openrouter:a/opus', 0.0));
        self::assertSame(TraceStep::COST_PEER, TraceStep::costStatusOf('peer-north:opus', null));
    }
}
