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
 * - `paused` — the model is used up at the neighbour: that model waits until the reset, or as long as it was told;
 * - a neighbour without access to its provider (`auth`, `insufficient_credits`) — the model is off for an hour, no
 *   repeat, the owner hears once;
 * - `plan`, `loop` — the model is off the choice for six hours;
 * - `no_grant`, `gone` — the list of the neighbour is read anew.
 *
 * A call served for another agent (a path in the chain) pauses nothing: the path is the word of that agent, and a
 * forged one must not take a model off the choice of this agent (spec: brief/network.md#цепочки-моделей).
 *
 * The references have no client of a neighbour's model; the pauses are those of a provider on a key
 * (ref: src/Infrastructure/Llm/ProviderRouter.php — noted()).
 *
 * spec: brief/network.md#принимающая-сторона
 */
final class PeerChatClient implements LlmClient {
    /** how long a model that made a loop stays off the choice */
    public const LOOP_PAUSE = 6 * 3600;
    /** how long a model whose neighbour lost access to its provider stays off the choice */
    public const ACCESS_PAUSE = 3600;
    /** characters of a request or an answer counted as one token, when the neighbour did not count */
    private const CHARS_PER_TOKEN = 4;
    /** the longest wait a neighbour may name: a pause past it is a mistake or a lie */
    private const WAIT_MAX = 31 * 86400;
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
        $answer = ChatWire::toResponse($result, $offered);
        $response = $answer['response'];
        if ($answer['usageUnreadable']) {
            // spec: brief/network.md#пограничные-случаи-связь-получатель-цепочка — the spend of the neighbour is not
            //       readable: the call is counted here by the size of the request and the answer, its cost unknown
            $json = json_encode($wire, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $response = new ChatResponse($response->text, $response->toolCalls, $response->finishReason, new \Mercurius\Llm\Usage(
                (int) ceil(strlen($json === false ? '' : $json) / self::CHARS_PER_TOKEN),
                (int) ceil(strlen($response->text . $response->reasoning) / self::CHARS_PER_TOKEN),
                0,
                0,
                0,
                0.0,
                null,
            ), $response->model, $response->id, $response->reasoning);
        }
        yield new StreamEnd($response);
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
        if (in_array($e->reason, ['loop', 'no_grant', 'revoked', 'gone', 'plan'], true)) {
            // the same call fails the same way: the next model of the category is taken, not this one again
            $kind = ErrorKind::BadRequest;
        }
        self::pauseOn($e, $this->pauses, $this->provider, $this->provider . ':' . $model);
        if (in_array($e->reason, ['no_grant', 'gone', 'revoked'], true)) {
            $this->refresh();
        }
        $resetsAt = $e->resetsAt !== null && $e->resetsAt <= time() + self::WAIT_MAX ? $e->resetsAt : null;
        $retryAfter = $e->retryAfter !== null && $e->retryAfter <= self::WAIT_MAX ? $e->retryAfter : null;
        return new LlmException($kind, $this->provider . ': ' . ChatWire::clean(mb_substr($e->getMessage(), 0, 300)), $status, $retryAfter, $e, $resetsAt);
    }

    /**
     * The pause a refusal of a neighbour calls for, for its text models and its models of media alike.
     *
     * spec: brief/network.md#пограничные-случаи-провайдер-и-отдающий
     */
    public static function pauseOn(ModelCallError $e, ?ProviderPauses $pauses, string $provider, string $ref): void {
        if ($pauses === null || \OpenCCK\App\Peer\Models\ModelChain::path() !== []) {
            return;
        }
        $until = $e->resetsAt !== null && $e->resetsAt <= time() + self::WAIT_MAX ? $e->resetsAt : null;
        $wait = $e->retryAfter !== null && $e->retryAfter > 0.0 ? (int) ceil(min($e->retryAfter, self::WAIT_MAX)) : null;
        try {
            // a used-up limit at the neighbour is told as InsufficientCredits too: the limit decides
            if ($e->reason !== 'limit' && ($e->kind === 'auth' || $e->kind === 'insufficient_credits')) {
                $pauses->pauseFor($ref, self::ACCESS_PAUSE, ProviderPauses::PLAN, t('peer.models.no_access_pause'));
                return;
            }
            match ($e->reason) {
                'limit' => $until === null ? $pauses->pauseFor($provider, self::LIMIT_PAUSE, ProviderPauses::LIMIT, $e->getMessage()) : $pauses->pause($provider, $until, ProviderPauses::LIMIT, $e->getMessage()),
                'paused' => $until !== null
                    ? $pauses->pause($ref, $until, ProviderPauses::LIMIT, $e->getMessage())
                    : ($wait === null ? null : $pauses->pauseFor($ref, $wait, ProviderPauses::LIMIT, $e->getMessage())),
                'plan' => $pauses->pauseFor($ref, self::LOOP_PAUSE, ProviderPauses::PLAN, t('peer.models.plan_pause')),
                'loop' => $pauses->pauseFor($ref, self::LOOP_PAUSE, ProviderPauses::PLAN, t('peer.models.loop_pause')),
                default => null,
            };
        } catch (Throwable) {
            // the pause is a courtesy: the call failed either way
        }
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
