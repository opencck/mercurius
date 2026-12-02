<?php

declare(strict_types=1);

namespace OpenCCK\App\Peer\Models;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\NullCancellation;
use Amp\TimeoutCancellation;
use Closure;
use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\ChatResponse;
use Mercurius\Llm\LlmClient;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\StreamEnd;
use Mercurius\Peer\A2a;
use Mercurius\Peer\Models\ModelCallError;
use Mercurius\Peer\Models\PeerModel;
use OpenCCK\App\Agent\Model\ProviderPauses;
use OpenCCK\Domain\Agent\ModelRef;
use OpenCCK\Domain\Agent\PromptCache;
use OpenCCK\Domain\Agent\ProviderProfile;
use OpenCCK\Domain\Agent\SharedModel;
use OpenCCK\Domain\Entity\LlmCallRecord;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\LlmCallRepository;
use OpenCCK\Domain\Repository\PeerModelShareRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Revolt\EventLoop;
use Throwable;

use function Mercurius\I18n\t;

/**
 * The methods of models for the participants of A2A: the list of what is given to the one who asks, a call of a
 * model, the state of a call, its cancellation and the account of the one who asks. A call is admitted in a fixed
 * order, and the first refusal decides: the parameters, the model among the ones given, a loop in the path, a repeat
 * by the key of the call, the rate and the calls at once, the limit with a reserve, a pause of the provider or the
 * model. Then the model is called straight: no fallback to another model, no loop of the agent, no prompt, memory or
 * tools of this agent. The text of the request and the answer is not kept.
 *
 * spec: brief/network.md#отдающая-сторона
 */
final class PeerModelServer {
    public const METHODS = [A2a::LIST_MODELS, A2a::CALL_MODEL, A2a::GET_MODEL_CALL, A2a::CANCEL_MODEL_CALL, A2a::MODEL_USAGE, A2a::PUT_FILE_PART, A2a::GET_FILE_PART];
    /** a file of a text request is read whole for the provider: no larger than a request itself */
    private const MEDIA_MAX = A2a::MODEL_BODY_MAX;
    /** seconds of a whole call */
    public const DEADLINE = 900.0;
    private const CALL_KEY = '~^[A-Za-z0-9._:-]{1,100}$~D';
    /** a fingerprint in a path, at most */
    private const PATH_ITEM_MAX = 100;
    /** characters per token, to reserve the input of a request by its size */
    private const CHARS_PER_TOKEN = 4;

    /**
     * @param string $fingerprint of the main key of this instance: a path that holds it is a loop
     * @param (Closure(int, string, array<string, mixed>): void)|null $tell sends a notice to every live connection of a
     *        participant
     * @param float $alive seconds between signs of life of a call with nothing to send
     */
    public function __construct(
        private readonly ModelShares $shares,
        private readonly ModelLedger $ledger,
        private readonly ModelCalls $calls,
        private readonly LlmClient $models,
        private readonly PeerModelShareRepository $store,
        private readonly string $fingerprint,
        private readonly ?ProviderPauses $pauses = null,
        private readonly ?LlmCallRepository $llmCalls = null,
        private readonly ?Closure $tell = null,
        private readonly float $alive = 15.0,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {}

    private ?CallFiles $files = null;

    /** The files of the calls: without them a call takes no file. */
    public function useFiles(CallFiles $files): void {
        $this->files = $files;
    }

    public function files(): ?CallFiles {
        return $this->files;
    }

    /**
     * @param array<array-key, mixed> $params
     * @param (Closure(string, array<string, mixed>): void)|null $notify a notice on the connection the request came
     *        by; null — HTTP without a stream
     * @param ?Cancellation $gone fires when the connection or the HTTP client is gone
     * @return array<string, mixed> the result of JSON-RPC
     * @throws ModelCallError
     */
    public function handle(Member $agent, string $method, array $params, ?Closure $notify = null, ?Cancellation $gone = null): array {
        return match ($method) {
            A2a::LIST_MODELS => [
                'models' => array_map(static fn(SharedModel $m): array => $m->about->toArray(), $this->shares->availableTo($agent)),
                'limit' => $this->ledger->state($agent),
            ],
            A2a::CALL_MODEL => $this->call($agent, $params, $notify, $gone),
            A2a::GET_MODEL_CALL => $this->state($agent, self::callKey($params)),
            A2a::CANCEL_MODEL_CALL => ['cancelled' => $this->calls->cancel($agent->id, self::callKey($params))],
            A2a::MODEL_USAGE => $this->usage($agent, $params),
            // spec: brief/network.md#виды-моделей-и-файлы-соседа — the files of a call, in parts over a connection
            A2a::PUT_FILE_PART => ($this->files ?? throw self::noFiles())->part($agent->id, $params, $gone),
            A2a::GET_FILE_PART => ($this->files ?? throw self::noFiles())->getPart($agent->id, $params),
            default => throw new ModelCallError('bad_request', null, null, null, sprintf(t('peer.models.bad_request'), 'method')),
        };
    }

    /**
     * A grant, a limit, an alias or a catalog changed: the participants it touches read the list again.
     *
     * spec: brief/network.md#отдающая-сторона
     */
    public function changed(?int $principalId, ?string $role): void {
        if ($this->tell === null) {
            return;
        }
        foreach ($this->shares->affected($principalId, $role) as $id) {
            ($this->tell)($id, A2a::MODELS_CHANGED, []);
        }
    }

    private static function noFiles(): ModelCallError {
        return new ModelCallError('bad_request', null, null, null, t('peer.models.file_not_given'));
    }

    /**
     * The files a participant sent ahead of a text request, by their references: an image or a video for the model.
     *
     * spec: brief/network.md#запрос-к-текстовой-модели
     * @return ?Closure(string, string, string): ?\Mercurius\Llm\MediaPart
     */
    private function media(Member $agent): ?Closure {
        $files = $this->files;
        if ($files === null) {
            return null;
        }
        return static function (string $ref, string $kind, string $mime) use ($files, $agent): ?\Mercurius\Llm\MediaPart {
            $file = str_starts_with($ref, A2a::SCHEME) ? $files->file($agent->id, substr($ref, strlen(A2a::SCHEME))) : null;
            if ($file === null || $file['size'] > self::MEDIA_MAX) {
                return null;
            }
            $bytes = \Amp\File\read($file['path']);
            $mime = $mime !== '' ? $mime : $file['mime'];
            return match ($kind) {
                \Mercurius\Llm\MediaPart::IMAGE => \Mercurius\Llm\MediaPart::image($mime, $bytes),
                \Mercurius\Llm\MediaPart::VIDEO => \Mercurius\Llm\MediaPart::video($mime, $bytes),
                default => null,
            };
        };
    }

    /** The key, the admission or the grants of a participant were taken back: its calls stop at the provider. */
    public function revoked(int $principalId): int {
        return $this->calls->cancelAllOf($principalId, 'revoked');
    }

    /**
     * @param array<array-key, mixed> $params
     * @param (Closure(string, array<string, mixed>): void)|null $notify
     * @return array<string, mixed>
     */
    private function call(Member $agent, array $params, ?Closure $notify, ?Cancellation $gone): array {
        $callKey = self::callKey($params);
        $name = isset($params['model']) && is_string($params['model']) ? $params['model'] : '';
        $kind = isset($params['kind']) && is_string($params['kind']) ? $params['kind'] : '';
        $request = isset($params['request']) && is_array($params['request']) ? $params['request'] : null;
        $path = isset($params['path']) && is_array($params['path']) && array_is_list($params['path']) ? $params['path'] : null;
        if ($name === '' || !in_array($kind, PeerModel::KINDS, true) || $request === null || $path === null) {
            throw new ModelCallError('bad_request', null, null, null, sprintf(t('peer.models.bad_request'), 'params'));
        }
        $model = $this->shares->find($agent, $name, $kind)
            ?? throw new ModelCallError('bad_request', 'no_grant', null, null, t('peer.models.no_grant'), A2a::ERR_NO_GRANT);
        // spec: brief/network.md#цепочки-моделей — the path is the fingerprints the call went through; its length is a
        //       guard of the parsing, not a limit of the depth
        if (count($path) > A2a::PATH_MAX || in_array($this->fingerprint, $path, true)
            || array_filter($path, static fn(mixed $p): bool => !is_string($p) || strlen($p) > self::PATH_ITEM_MAX) !== []) {
            throw new ModelCallError('bad_request', 'loop', null, null, t('peer.models.loop'), A2a::ERR_LOOP);
        }
        $repeat = $this->calls->admit($agent->id, $callKey);
        if ($repeat !== null) {
            return $repeat->await($gone);
        }
        $reserved = false;
        try {
            // spec: brief/network.md#отдающая-сторона — after a restart the outcome of a finished call is lost: the
            //       provider is not called and charged a second time
            if ($this->store->callOf($agent->id, $callKey) !== null) {
                throw new ModelCallError('server', 'lost', null, null, t('peer.models.lost'));
            }
            if ($kind !== 'chat') {
                throw new ModelCallError('bad_request', null, null, null, sprintf(t('peer.models.bad_request'), 'kind'));
            }
            $chat = self::cached(ChatWire::request($request, $model->ref, $this->media($agent)), $agent, $request);
            $this->ledger->reserve($agent, $model, self::inputTokens($request), $chat->maxTokens, $callKey);
            $reserved = true;
            $pause = $this->pauses?->blocking(ModelRef::parse($model->ref));
            if ($pause !== null) {
                throw new ModelCallError('rate_limited', 'paused', null, $pause['until'], t('peer.models.paused'));
            }
            $result = $this->run($agent, $model, $chat, $callKey, ($params['stream'] ?? false) === true ? $notify : null, $notify, $gone);
            $this->calls->finish($agent->id, $callKey, $result);
            return $result;
        } catch (ModelCallError $e) {
            if ($reserved) {
                $this->ledger->settle($agent, $callKey, 0, 0, 0.0, $model->about->paid, 'failed', $e->kind);
            }
            $this->calls->finish($agent->id, $callKey, $e);
            throw $e;
        } catch (Throwable $e) {
            $this->logger->warning('A call of a model for a neighbour failed', ['error' => $e::class]);
            $error = new ModelCallError('server', null, null, null, t('peer.models.error.server'));
            if ($reserved) {
                $this->ledger->settle($agent, $callKey, 0, 0, 0.0, $model->about->paid, 'failed', 'server');
            }
            $this->calls->finish($agent->id, $callKey, $error);
            throw $error;
        }
    }

    /**
     * The call itself: pieces go out as they come, a sign of life when nothing comes; the reserve is settled by what
     * the provider counted.
     *
     * @param (Closure(string, array<string, mixed>): void)|null $pieces
     * @param (Closure(string, array<string, mixed>): void)|null $notify
     * @return array<string, mixed>
     */
    private function run(Member $agent, SharedModel $model, ChatRequest $chat, string $callKey, ?Closure $pieces, ?Closure $notify, ?Cancellation $gone): array {
        $cancellation = new CompositeCancellation(
            $this->calls->cancellation($agent->id, $callKey),
            $gone ?? new NullCancellation(),
            new TimeoutCancellation(self::DEADLINE),
        );
        $ticker = $notify === null ? null : EventLoop::repeat($this->alive, static function () use ($notify, $callKey): void {
            $notify(A2a::MODEL_DELTA, ['call' => $callKey, 'alive' => true]);
        });
        $started = microtime(true);
        $response = null;
        $n = 0;
        try {
            foreach ($this->models->stream($chat, $cancellation) as $event) {
                if ($event instanceof StreamEnd) {
                    $response = $event->response;
                    continue;
                }
                $piece = $pieces === null ? null : ChatWire::delta($event);
                if ($pieces !== null && $piece !== null) {
                    $pieces(A2a::MODEL_DELTA, ['call' => $callKey, 'n' => ++$n] + $piece);
                }
            }
        } catch (LlmException $e) {
            $this->record($model, null, $e->kind->value, $started);
            // the words of the provider do not go on the wire: they may name a model hidden by an alias
            throw new ModelCallError($e->kind->value, $e->modelOutsidePlan() ? 'plan' : null, $e->retryAfter, $e->resetsAt, t('peer.models.error.' . $e->kind->value));
        } catch (CancelledException) {
            $why = $this->calls->whyStopped($agent->id, $callKey);
            $this->record($model, null, 'cancelled', $started);
            throw new ModelCallError($why === null ? 'timeout' : 'unknown', $why, null, null, t($why === 'revoked' ? 'peer.models.revoked' : 'peer.models.cancelled'));
        } finally {
            if ($ticker !== null) {
                EventLoop::cancel($ticker);
            }
        }
        if ($response === null) {
            throw new ModelCallError('server', null, null, null, t('peer.models.error.server'));
        }
        $usd = self::cost($model, $response);
        $this->ledger->settle($agent, $callKey, $response->usage->inputTokens, $response->usage->outputTokens, $usd, $model->about->paid, 'done');
        $this->record($model, $response, null, $started);
        return ChatWire::response($response, $model->name, $usd, $model->about->paid);
    }

    /**
     * What the call cost the one who pays: 0 when nobody pays for it, else what the provider counted.
     *
     * spec: brief/network.md#расход-и-стоимость-моделей-соседа
     */
    private static function cost(SharedModel $model, ChatResponse $response): float {
        $usd = $model->about->paid === 'none' ? 0.0 : ($response->usage->costUsd ?? 0.0);
        return is_finite($usd) && $usd > 0.0 ? $usd : 0.0;
    }

    /**
     * What this agent paid for a call of a neighbour goes into its own spend, as its own calls do.
     *
     * spec: brief/network.md#отдающая-сторона
     */
    private function record(SharedModel $model, ?ChatResponse $response, ?string $error, float $started): void {
        $usage = $response?->usage;
        $this->llmCalls?->record(new LlmCallRecord(
            null,
            'peer',
            $model->ref,
            $response?->finishReason->value,
            $error,
            max(0, $usage->inputTokens ?? 0),
            max(0, $usage->outputTokens ?? 0),
            max(0, $usage->cacheReadTokens ?? 0),
            max(0, $usage->cacheWriteTokens ?? 0),
            max(0, $usage->reasoningTokens ?? 0),
            $usage?->costUsd,
            max(0, (int) round((microtime(true) - $started) * 1000.0)),
        ));
    }

    /** @return array<string, mixed> */
    private function state(Member $agent, string $callKey): array {
        if ($this->calls->running($agent->id, $callKey)) {
            return ['state' => 'working'];
        }
        $kept = $this->calls->kept($agent->id, $callKey);
        if ($kept instanceof ModelCallError) {
            throw $kept;
        }
        if ($kept !== null) {
            return $kept;
        }
        throw $this->store->callOf($agent->id, $callKey) !== null
            ? new ModelCallError('server', 'lost', null, null, t('peer.models.lost'))
            : new ModelCallError('bad_request', 'gone', null, null, t('peer.models.gone'));
    }

    /**
     * @param array<array-key, mixed> $params
     * @return array<string, mixed>
     */
    private function usage(Member $agent, array $params): array {
        $period = isset($params['period']) && is_string($params['period']) && in_array($params['period'], ModelShares::PERIODS, true) ? $params['period'] : 'day';
        return ['period' => $period, 'models' => $this->ledger->usage($agent, $period), 'limit' => $this->ledger->state($agent)];
    }

    /**
     * The cache of the prompt of a provider that routes by a key: the key comes from the participant and its label of
     * the conversation, so the cache of one receiver does not cross another's or this agent's own.
     *
     * @param array<array-key, mixed> $request
     */
    private static function cached(ChatRequest $chat, Member $agent, array $request): ChatRequest {
        $session = isset($request['session']) && is_string($request['session']) ? mb_substr($request['session'], 0, ChatWire::SESSION_MAX) : '';
        if ($session === '' || ProviderProfile::cacheFor(ModelRef::parse($chat->model)) !== PromptCache::Key) {
            return $chat;
        }
        return $chat->withExtra(['prompt_cache_key' => substr(hash('sha256', $agent->id . '|' . $session), 0, 32)]);
    }

    /** @param array<array-key, mixed> $request */
    private static function inputTokens(array $request): int {
        $json = json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return (int) ceil(strlen($json === false ? '' : $json) / self::CHARS_PER_TOKEN);
    }

    /** @param array<array-key, mixed> $params */
    private static function callKey(array $params): string {
        $key = $params['call'] ?? null;
        if (!is_string($key) || preg_match(self::CALL_KEY, $key) !== 1) {
            throw new ModelCallError('bad_request', null, null, null, sprintf(t('peer.models.bad_request'), 'call'));
        }
        return $key;
    }
}
