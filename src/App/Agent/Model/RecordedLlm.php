<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Model;

use Amp\Cancellation;
use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\ChatResponse;
use Mercurius\Llm\LlmClient;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\StreamEnd;
use Mercurius\Llm\Usage;
use OpenCCK\Domain\Agent\ModelRef;
use OpenCCK\Domain\Entity\LlmCall;
use OpenCCK\Domain\Repository\LlmCallRepository;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * A model client whose every call goes to the record of the spend under one purpose: for the work of the agent outside
 * the turns of a run (the collector of facts, the sleep of memory).
 *
 * spec: brief/operations.md#расход-что-знает-агент
 */
final class RecordedLlm implements LlmClient {
    /** @param non-empty-string $purpose */
    public function __construct(
        private readonly LlmClient $llm,
        private readonly LlmCallRepository $calls,
        private readonly CallCost $cost,
        private readonly string $purpose,
        private readonly LoggerInterface $logger,
        private readonly ?int $conversationId = null,
        private readonly ?int $runId = null,
    ) {}

    /** The same client for the work that belongs to a run. */
    public function of(int $conversationId, int $runId): self {
        return new self($this->llm, $this->calls, $this->cost, $this->purpose, $this->logger, $conversationId, $runId);
    }

    public function complete(ChatRequest $request, ?Cancellation $cancellation = null): ChatResponse {
        $started = hrtime(true);
        try {
            $response = $this->llm->complete($request, $cancellation);
        } catch (Throwable $e) {
            $this->record($request->model, null, self::kind($e), $started);
            throw $e;
        }
        $this->record($request->model, $response, null, $started);
        return $response;
    }

    public function stream(ChatRequest $request, ?Cancellation $cancellation = null): iterable {
        $started = hrtime(true);
        try {
            foreach ($this->llm->stream($request, $cancellation) as $event) {
                if ($event instanceof StreamEnd) {
                    $this->record($request->model, $event->response, null, $started);
                }
                yield $event;
            }
        } catch (Throwable $e) {
            $this->record($request->model, null, self::kind($e), $started);
            throw $e;
        }
    }

    private static function kind(Throwable $e): string {
        return match (true) {
            $e instanceof LlmException => $e->kind->value,
            $e instanceof \Amp\CancelledException => \Mercurius\Llm\ErrorKind::Timeout->value,
            default => 'unknown',
        };
    }

    private function record(string $asked, ?ChatResponse $response, ?string $error, int $started): void {
        $model = $response !== null && $response->model !== '' ? $response->model : $asked;
        $usage = $response === null ? new Usage() : $response->usage;
        try {
            $this->calls->record(new LlmCall(
                conversationId: $this->conversationId,
                purpose: $this->purpose,
                model: (string) ModelRef::parse($model),
                finishReason: $response?->finishReason->value,
                errorKind: $error,
                inputTokens: max(0, $usage->inputTokens),
                outputTokens: max(0, $usage->outputTokens),
                cacheReadTokens: max(0, $usage->cacheReadTokens),
                cacheWriteTokens: max(0, $usage->cacheWriteTokens),
                reasoningTokens: max(0, $usage->reasoningTokens),
                costUsd: $this->cost->of($asked, $usage),
                durationMs: max(0, intdiv(hrtime(true) - $started, 1_000_000)),
                runId: $this->runId,
                remoteUsd: $usage->remoteUsd,
                remoteTokens: str_starts_with($asked, 'peer-') ? $usage->totalTokens() : null,
            ));
        } catch (Throwable $e) {
            $this->logger->warning('A call was not recorded', ['purpose' => $this->purpose, 'error' => $e::class]);
        }
    }
}
