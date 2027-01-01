<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Model;

use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\ChatResponse;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\FinishReason;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\Message;
use Mercurius\Llm\Usage;
use OpenCCK\App\Agent\Model\CallCost;
use OpenCCK\App\Agent\Model\RecordedLlm;
use OpenCCK\Test\Support\InMemoryLlmCallRepository;
use OpenCCK\Test\Support\ScriptedLlm;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** spec: brief/operations.md#расход-что-знает-агент */
final class RecordedLlmTest extends TestCase {
    private static function request(): ChatRequest {
        return new ChatRequest('claude-code:claude-haiku-5-5', [Message::user('факты')]);
    }

    public function testACallIsRecordedWithItsPurposeRunAndConversation(): void {
        $calls = new InMemoryLlmCallRepository();
        $llm = new RecordedLlm(new ScriptedLlm([new ChatResponse('{', [], FinishReason::Length, new Usage(900, 800, 50, 20, 300), 'claude-code:claude-haiku-5-5', 'g')]), $calls, new CallCost(), 'facts', new NullLogger());

        $llm->of(5, 77)->complete(self::request());

        $call = $calls->calls[0];
        self::assertSame(['facts', 5, 77, 'length', null], [$call->purpose, $call->conversationId, $call->runId, $call->finishReason, $call->errorKind], 'an answer cut off is told from one without facts');
        self::assertSame([900, 800, 50, 20, 300, 0.0], [$call->inputTokens, $call->outputTokens, $call->cacheReadTokens, $call->cacheWriteTokens, $call->reasoningTokens, $call->costUsd]);
    }

    public function testAFailedCallIsRecordedAndStillFails(): void {
        $calls = new InMemoryLlmCallRepository();
        $llm = new RecordedLlm(new ScriptedLlm([new LlmException(ErrorKind::RateLimited, 'wait')]), $calls, new CallCost(), 'sleep', new NullLogger());
        try {
            $llm->complete(self::request());
            self::fail('the caller hears of the failure');
        } catch (LlmException $e) {
            self::assertSame(ErrorKind::RateLimited, $e->kind);
        }
        self::assertSame(['sleep', null, 'rate_limited'], [$calls->calls[0]->purpose, $calls->calls[0]->conversationId, $calls->calls[0]->errorKind]);
    }
}
