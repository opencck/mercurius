<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent;

use OpenCCK\App\Agent\ToolUseGuidance;
use PHPUnit\Framework\TestCase;

/**
 * spec: brief/agent-loop.md#инструменты — models that tend to answer in prose get the rule to act through tools
 */
final class ToolUseGuidanceTest extends TestCase {
    public function testFamiliesThatAnswerInProseGetTheRuleByDefault(): void {
        $auto = new ToolUseGuidance('auto');

        self::assertTrue($auto->applies('openrouter:z-ai/glm-5.3-flash'));
        self::assertTrue($auto->applies('openrouter:qwen/qwen3.8-flash'));
        self::assertTrue($auto->applies('openai:gpt-6-luna'));
        self::assertFalse($auto->applies('openrouter:nvidia/nemotron-3.5-super-vl:free'), 'nemotron is left out as in hermes');
        self::assertFalse($auto->applies('anthropic:claude-opus-5'));
        // spec: brief/models.md#провайдер-nvidia — the rule follows the family of the model, not the provider that hosts it
        self::assertTrue($auto->applies('nvidia:z-ai/glm-5.3-flash'));
        self::assertTrue($auto->applies('nvidia:moonshotai/kimi-k3.1-pro'));
        self::assertFalse($auto->applies('nvidia:nvidia/nemotron-3.5-super-vl-120b-a12b'));
        self::assertFalse($auto->applies('nvidia:nvidia/nemotron-3-ultra-550b-a55b'));
    }

    public function testKimiModelsGetTheRuleOnEveryProvider(): void {
        $auto = new ToolUseGuidance('auto');

        self::assertTrue($auto->applies('kimi:kimi-for-coding'));
        self::assertTrue($auto->applies('kimi:k3'), 'a subscription model is named by its provider only');
        self::assertTrue($auto->applies('moonshot:kimi-k3.1-pro'));
        self::assertTrue($auto->applies('openrouter:moonshotai/kimi-k3'));
    }

    /** a model must not answer «the skill is saved» without a single call */
    public function testErnieModelsGetTheRule(): void {
        self::assertTrue((new ToolUseGuidance('auto'))->applies('openrouter:baidu/ernie-5.5-flash-preview:free'));
    }

    public function testTheAgentOwnerTurnsItOnOffOrNamesTheModels(): void {
        self::assertTrue((new ToolUseGuidance('on'))->applies('anthropic:claude-opus-5'));
        self::assertFalse((new ToolUseGuidance('off'))->applies('openrouter:z-ai/glm-5.3'));
        $list = new ToolUseGuidance('nemotron, Muse');
        self::assertTrue($list->applies('openrouter:nvidia/nemotron-3.5-super-vl:free'));
        self::assertTrue($list->applies('openrouter:meta/muse-ember'));
        self::assertFalse($list->applies('openrouter:z-ai/glm-5.3'));
    }
}
