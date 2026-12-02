<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredFuture;
use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\ChatResponse;
use Mercurius\Llm\FinishReason;
use Mercurius\Llm\LlmClient;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\StreamEnd;
use Mercurius\Llm\TextDelta;
use Mercurius\Llm\Usage;

/**
 * A model a test drives: it streams its pieces, then waits for the test to let it end (when held), then answers or
 * fails. It sees the cancellation it was given.
 */
final class GatedLlm implements LlmClient {
    /** @var list<ChatRequest> */
    public array $requests = [];
    public int $cancelled = 0;
    /** @var DeferredFuture<null>|null */
    private ?DeferredFuture $gate = null;

    /** @param list<string> $chunks */
    public function __construct(
        public array $chunks = ['Hel', 'lo'],
        public ?LlmException $error = null,
        public Usage $usage = new Usage(10, 5, 0, 0, 0, 0.002),
    ) {}

    /** The next calls wait for release() before they end. */
    public function hold(): void {
        $this->gate = new DeferredFuture();
    }

    public function release(): void {
        $gate = $this->gate;
        $this->gate = null;
        $gate?->complete(null);
    }

    public function complete(ChatRequest $request, ?Cancellation $cancellation = null): ChatResponse {
        $response = null;
        foreach ($this->stream($request, $cancellation) as $event) {
            if ($event instanceof StreamEnd) {
                $response = $event->response;
            }
        }
        return $response ?? throw new \LogicException('no end');
    }

    public function stream(ChatRequest $request, ?Cancellation $cancellation = null): iterable {
        $this->requests[] = $request;
        foreach ($this->chunks as $chunk) {
            yield new TextDelta($chunk);
        }
        if ($this->gate !== null) {
            try {
                $this->gate->getFuture()->await($cancellation);
            } catch (CancelledException $e) {
                $this->cancelled++;
                throw $e;
            }
        }
        if ($this->error !== null) {
            throw $this->error;
        }
        yield new StreamEnd(new ChatResponse(implode('', $this->chunks), [], FinishReason::Stop, $this->usage, $request->model, 'gen-1'));
    }
}
