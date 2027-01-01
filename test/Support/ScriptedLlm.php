<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use Amp\Cancellation;
use LogicException;
use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\ChatResponse;
use Mercurius\Llm\FinishReason;
use Mercurius\Llm\LlmClient;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\StreamEnd;
use Mercurius\Llm\TextDelta;
use Mercurius\Llm\ToolCall;
use Mercurius\Llm\Usage;

use function Amp\delay;

/**
 * Answers each call with the next scripted response; when the script ends, answers with plain text "готово".
 */
final class ScriptedLlm implements LlmClient {
    /** @var list<ChatRequest> */
    public array $requests = [];
    /** seconds every call waits before answering; cancellable */
    public float $delay = 0.0;

    /**
     * Answers for a given model, taken before the common script: subagents and the orchestrator run side by side, so
     * the order of their calls is not fixed.
     *
     * @var array<string, list<ChatResponse|LlmException|BrokenStream>>
     */
    public array $byModel = [];

    /** @var (\Closure(int): void)|null told of every request by its number from 1, before the answer */
    public ?\Closure $onRequest = null;

    /** @param list<ChatResponse|LlmException|BrokenStream> $script */
    public function __construct(private array $script = []) {}

    private function next(ChatRequest $request): ChatResponse|LlmException|BrokenStream {
        if (isset($this->byModel[$request->model]) && $this->byModel[$request->model] !== []) {
            return array_shift($this->byModel[$request->model]);
        }
        return array_shift($this->script) ?? self::text('готово');
    }

    public static function text(string $text, int $input = 100, int $output = 10): ChatResponse {
        return new ChatResponse($text, [], FinishReason::Stop, new Usage($input, $output), 'test/model', 'gen');
    }

    /** A stream that sends some text and then breaks with the error. */
    public static function broken(string $text, LlmException $error): BrokenStream {
        return new BrokenStream($text, $error);
    }

    /** An answer cut off by the output limit. */
    public static function cut(string $text): ChatResponse {
        return new ChatResponse($text, [], FinishReason::Length, new Usage(100, 10), 'test/model', 'gen');
    }

    public static function calls(ToolCall ...$calls): ChatResponse {
        return new ChatResponse('', array_values($calls), FinishReason::ToolCalls, new Usage(100, 10), 'test/model', 'gen');
    }

    public static function truncated(ToolCall ...$calls): ChatResponse {
        return new ChatResponse('', array_values($calls), FinishReason::Length, new Usage(100, 10), 'test/model', 'gen');
    }

    public function complete(ChatRequest $request, ?Cancellation $cancellation = null): ChatResponse {
        $this->requests[] = $request;
        if ($this->onRequest !== null) {
            ($this->onRequest)(count($this->requests));
        }
        if ($this->delay > 0) {
            delay($this->delay, cancellation: $cancellation);
        }
        $next = $this->next($request);
        if ($next instanceof BrokenStream) {
            throw $next->error;
        }
        if ($next instanceof LlmException) {
            throw $next;
        }
        return $next;
    }

    public function stream(ChatRequest $request, ?Cancellation $cancellation = null): iterable {
        $this->requests[] = $request;
        if ($this->onRequest !== null) {
            ($this->onRequest)(count($this->requests));
        }
        if ($this->delay > 0) {
            delay($this->delay, cancellation: $cancellation);
        }
        $next = $this->next($request);
        if ($next instanceof BrokenStream) {
            yield new TextDelta($next->text);
            throw $next->error;
        }
        if ($next instanceof LlmException) {
            throw $next;
        }
        if ($next->text !== '') {
            yield new TextDelta($next->text);
        }
        yield new StreamEnd($next);
    }
}
