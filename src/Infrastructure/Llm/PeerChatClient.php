<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Llm;

use Amp\Cancellation;
use Amp\CancelledException;
use Closure;
use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\ChatResponse;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\LlmClient;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\MediaPart;
use Mercurius\Llm\ReasoningDelta;
use Mercurius\Llm\StreamEnd;
use Mercurius\Llm\TextDelta;
use Mercurius\Peer\Models\ModelCallError;
use Mercurius\Peer\Models\ModelCallStream;
use OpenCCK\App\Agent\Model\ProviderPauses;
use OpenCCK\App\Peer\Models\ChatWire;
use RuntimeException;
use Throwable;

use function Mercurius\I18n\t;

/**
 * The text models of a neighbour, called as the models of any provider: the request goes as CallModel, the pieces come
 * as ModelDelta, the answer carries what the call cost the neighbour — here it costs nothing. A refusal of the neighbour
 * is an error of a provider with its kind, retryAfter and resetsAt, so the repeats, the pauses and the next model of a
 * category work as with any provider. Which refusal stops what:
 * - `limit` — the limit of this agent at the neighbour is used up: the whole provider waits for the next period;
 * - `paused` — the model is used up at the neighbour: that model waits;
 * - `loop` — the call came back to an agent it passed: the model is off the choice for six hours;
 * - `no_grant`, `gone` — the list of the neighbour is read anew.
 *
 * The references have no client of a neighbour's model; the pauses are those of a provider on a key
 * (ref: src/Infrastructure/Llm/ProviderRouter.php — noted()).
 *
 * spec: brief/network.md#принимающая-сторона
 */
final class PeerChatClient implements LlmClient {
    /** how long a model that made a loop stays off the choice */
    public const LOOP_PAUSE = 6 * 3600;
    /** the provider waits this long for the next period when the neighbour did not name it */
    private const LIMIT_PAUSE = 3600;

    /**
     * @param Closure(string, string, array<string, mixed>, bool, ?Cancellation, list<string>): ModelCallStream $call
     *        calls the model of the neighbour: the key of the call, the model, the request, whether to stream, the path
     *        of the call this one serves (spec: brief/network.md#цепочки-моделей)
     * @param ?Closure(): void $refresh reads the list of the neighbour anew
     * @param ?Closure(string, string, string): string $put gives a file to the neighbour ahead of the call: its path,
     *        name and type; the number the neighbour gave it
     */
    public function __construct(
        private readonly string $provider,
        private readonly Closure $call,
        private readonly ?ProviderPauses $pauses = null,
        private readonly ?Closure $refresh = null,
        private readonly ?Closure $put = null,
    ) {}

    public function complete(ChatRequest $request, ?Cancellation $cancellation = null): ChatResponse {
        $response = null;
        foreach ($this->stream($request, $cancellation, false) as $event) {
            if ($event instanceof StreamEnd) {
                $response = $event->response;
            }
        }
        return $response ?? throw new LlmException(ErrorKind::Server, $this->provider . ': the neighbour sent no answer');
    }

    /** @return iterable<int, \Mercurius\Llm\StreamEvent> */
    public function stream(ChatRequest $request, ?Cancellation $cancellation = null, bool $pieces = true): iterable {
        $offered = array_map(static fn(\Mercurius\Llm\ToolDefinition $t): string => $t->name, $request->tools);
        try {
            $wire = ChatWire::fromRequest($request, self::session($request), $this->media(...));
            $stream = ($this->call)(bin2hex(random_bytes(16)), $request->model, $wire, $pieces, $cancellation, \OpenCCK\App\Peer\Models\ModelChain::path());
            foreach ($stream as $event) {
                $text = isset($event['text']) && is_string($event['text']) ? ChatWire::clean($event['text']) : '';
                $reasoning = isset($event['reasoning']) && is_string($event['reasoning']) ? ChatWire::clean($event['reasoning']) : '';
                if ($text !== '') {
                    yield new TextDelta($text);
                } elseif ($reasoning !== '') {
                    yield new ReasoningDelta($reasoning);
                }
                // the calls of tools come whole in the answer, checked against the tools offered
            }
            $result = $stream->result();
        } catch (CancelledException $e) {
            throw $e;
        } catch (ModelCallError $e) {
            throw $this->refused($e, $request->model);
        } catch (LlmException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new LlmException(ErrorKind::Network, $this->provider . ': ' . mb_substr($e->getMessage(), 0, 300), null, null, $e);
        }
        yield new StreamEnd(ChatWire::toResponse($result, $offered)['response']);
    }

    /**
     * A refusal of the neighbour as an error of a provider, and the pause it calls for.
     */
    private function refused(ModelCallError $e, string $model): LlmException {
        $status = match ($e->reason) {
            'limit', 'busy', 'paused' => 429,
            'no_grant', 'revoked' => 403,
            'gone' => 404,
            'loop' => 508,
            default => match ($e->kind) {
                'rate_limited' => 429,
                'auth' => 401,
                'bad_request', 'context_length', 'content_filter' => 400,
                'insufficient_credits' => 402,
                'timeout' => 504,
                'server', 'network' => 502,
                default => null,
            },
        };
        $kind = ErrorKind::tryFrom($e->kind) ?? ErrorKind::Unknown;
        if ($e->reason === 'loop' || $e->reason === 'no_grant' || $e->reason === 'revoked' || $e->reason === 'gone') {
            // the same call fails the same way: the next model of the category is taken, not this one again
            $kind = ErrorKind::BadRequest;
        }
        $ref = $this->provider . ':' . $model;
        match ($e->reason) {
            'limit' => $this->pauses?->pause($this->provider, $e->resetsAt ?? time() + self::LIMIT_PAUSE, ProviderPauses::LIMIT, $e->getMessage()),
            'paused' => $e->resetsAt === null ? null : $this->pauses?->pause($ref, $e->resetsAt, ProviderPauses::LIMIT, $e->getMessage()),
            'loop' => $this->pauses?->pauseFor($ref, self::LOOP_PAUSE, ProviderPauses::PLAN, t('peer.models.loop_pause')),
            'no_grant', 'gone', 'revoked' => $this->refresh(),
            default => null,
        };
        return new LlmException($kind, $this->provider . ': ' . $e->getMessage(), $status, $e->retryAfter, $e, $e->resetsAt);
    }

    private function refresh(): void {
        $refresh = $this->refresh;
        if ($refresh === null) {
            return;
        }
        \Amp\async(static function () use ($refresh): void {
            try {
                $refresh();
            } catch (Throwable) {
                // the list is read again at the next notice or poll
            }
        })->ignore();
    }

    /**
     * A file of a request goes to the neighbour before the call.
     *
     * @return array{kind: string, mime: string, file: string}
     */
    private function media(MediaPart $part): array {
        if ($this->put === null) {
            throw new LlmException(ErrorKind::BadRequest, sprintf('%s: a file (%s) is not sent to a model of a neighbour', $this->provider, $part->mime));
        }
        // spec: brief/network.md#запрос-к-текстовой-модели — files go apart from the request, as references
        $path = tempnam(sys_get_temp_dir(), 'peer-media-');
        if ($path === false) {
            throw new LlmException(ErrorKind::Unknown, $this->provider . ': no room for a file of the request');
        }
        $kind = $part->kind;
        $mime = $part->mime;
        try {
            \Amp\File\write($path, $part->bytes);
            $id = ($this->put)($path, $kind, $mime);
        } finally {
            try {
                \Amp\File\deleteFile($path);
            } catch (Throwable) {
                // the temporary file goes with the next cleaning of the folder
            }
        }
        return ['kind' => $kind, 'mime' => $mime, 'file' => \Mercurius\Peer\A2a::SCHEME . $id];
    }

    /** The label of the conversation for the cache of the prompt at the neighbour. */
    private static function session(ChatRequest $request): string {
        /** @var mixed $key */
        $key = $request->extra['prompt_cache_key'] ?? null;
        return is_string($key) ? $key : '';
    }
}
