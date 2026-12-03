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
use Mercurius\Llm\ErrorKind;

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
    /** the arguments each kind of media takes, in this order; the first one of image, voice and film is required */
    private const MEDIA_ARGS = [
        'image' => ['prompt', 'aspect_ratio'],
        'voice' => ['text', 'voice', 'instructions'],
        'film' => ['prompt', 'aspect_ratio', 'duration', 'resolution'],
        'speech' => [],
        'vision' => ['question'],
        'video' => ['question'],
    ];
    /** the kinds that read files the receiver sent ahead */
    private const FILE_KINDS = ['speech', 'vision', 'video'];
    private const ARG_MAX = 8000;
    private const FILES_MAX = 16;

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
    private ?MediaRunner $mediaRunner = null;

    /**
     * The models of media of this agent: without them only text models are called for neighbours.
     *
     * spec: brief/network.md#виды-моделей-и-файлы-соседа
     */
    public function useMedia(MediaRunner $runner): void {
        $this->mediaRunner = $runner;
    }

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
            A2a::CALL_MODEL => $this->counted(fn(): array => $this->call($agent, $params, $notify, $gone)),
            A2a::GET_MODEL_CALL => $this->state($agent, self::callKey($params)),
            A2a::CANCEL_MODEL_CALL => ['cancelled' => $this->calls->cancel($agent->id, self::callKey($params))],
            A2a::MODEL_USAGE => $this->usage($agent, $params),
            // spec: brief/network.md#виды-моделей-и-файлы-соседа — the files of a call, in parts over a connection
            // the first part opens a file: a participant given nothing opens none, the next parts go to an open one
            A2a::PUT_FILE_PART => ($params['n'] ?? null) !== 0 || $this->mayPut($agent)
                ? ($this->files ?? throw self::noFiles())->part($agent->id, $params, $gone)
                : throw new ModelCallError('bad_request', 'no_grant', null, null, t('peer.models.no_grant'), A2a::ERR_NO_GRANT),
            A2a::GET_FILE_PART => ($this->files ?? throw self::noFiles())->getPart($agent->id, $params),
            default => throw new ModelCallError('bad_request', null, null, null, sprintf(t('peer.models.bad_request'), 'method')),
        };
    }

    /** @var array<string, int> refusals of calls by reason, since the start */
    private array $refusals = [];

    /**
     * Refusals of calls by reason (limit, loop, access…) since the start, for the metrics.
     *
     * spec: brief/network.md#расход-и-стоимость-моделей-соседа
     * @return array<string, int>
     */
    public function refusals(): array {
        return $this->refusals;
    }

    /**
     * @param Closure(): array<string, mixed> $call
     * @return array<string, mixed>
     */
    private function counted(Closure $call): array {
        try {
            return $call();
        } catch (ModelCallError $e) {
            $reason = $e->reason ?? $e->kind;
            $this->refusals[$reason] = ($this->refusals[$reason] ?? 0) + 1;
            throw $e;
        }
    }

    /**
     * A grant, a limit, an alias or a catalog changed: the participants it touches read the list again, and — when a
     * grant was taken ($stop) — their running calls of a model no longer given to them stop. A model under a new alias is
     * the same model: its calls go on. A new role or a model gone from a catalog stops nothing: the calls are carried
     * through.
     *
     * spec: brief/network.md#отдающая-сторона
     * spec: brief/network.md#пограничные-случаи-провайдер-и-отдающий
     * @return int how many running calls stopped
     */
    public function changed(?int $principalId, ?string $role, bool $stop = true): int {
        $stopped = 0;
        foreach ($this->shares->affected($principalId, $role) as $id) {
            try {
                $stopped += $stop ? $this->stopTaken($id) : 0;
                if ($this->tell !== null) {
                    ($this->tell)($id, A2a::MODELS_CHANGED, []);
                }
            } catch (Throwable $e) {
                // the others are told all the same; this one reads its list at its next poll or connection
                $this->logger->warning('A participant was not told that its models changed', ['principal' => $id, 'error' => $e::class]);
            }
        }
        return $stopped;
    }

    private function stopTaken(int $principalId): int {
        $running = $this->calls->runningOf($principalId);
        if ($running === []) {
            return 0;
        }
        $member = $this->shares->member($principalId);
        $given = [];
        foreach ($member === null ? [] : $this->shares->availableTo($member) as $model) {
            $given[$model->ref . '|' . $model->kind] = true;
        }
        $stopped = 0;
        foreach ($running as $callKey => $call) {
            if (!isset($given[$call['ref'] . '|' . $call['kind']]) && $this->calls->cancel($principalId, $callKey, 'revoked')) {
                $stopped++;
            }
        }
        return $stopped;
    }

    private static function noFiles(): ModelCallError {
        return new ModelCallError('bad_request', null, null, null, t('peer.models.file_not_given'));
    }

    /**
     * The files a participant sent ahead of a text request, by their references: an image or a video for the model.
     * A request takes at most FILES_MAX of them and MEDIA_MAX bytes in all, a file named twice counted twice: they are
     * read into memory, before the limit and the provider.
     *
     * spec: brief/network.md#запрос-к-текстовой-модели
     * @return ?Closure(string, string, string): ?\Mercurius\Llm\MediaPart
     */
    private function media(Member $agent): ?Closure {
        $files = $this->files;
        if ($files === null) {
            return null;
        }
        $taken = new \ArrayObject(['count' => 0, 'bytes' => 0]);
        return static function (string $ref, string $kind, string $mime) use ($files, $agent, $taken): ?\Mercurius\Llm\MediaPart {
            $file = str_starts_with($ref, A2a::SCHEME) ? $files->file($agent->id, substr($ref, strlen(A2a::SCHEME))) : null;
            if ($file === null) {
                return null;
            }
            $taken['count'] += 1;
            $taken['bytes'] += $file['size'];
            if ($taken['count'] > self::FILES_MAX || $taken['bytes'] > self::MEDIA_MAX) {
                throw new ModelCallError('bad_request', 'too_large', null, null, t('peer.models.too_large'));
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

    /**
     * Whether a participant may send files ahead of its calls: only one given some model has a use for the disk here.
     *
     * spec: brief/network.md#виды-моделей-и-файлы-соседа
     */
    public function mayPut(Member $agent): bool {
        return $this->shares->availableTo($agent) !== [];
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
        /** @var list<string> $path checked above */
        // spec: brief/network.md#виды-моделей-и-файлы-соседа — one video for one key: a repeat of a running one
        //       hears that it still runs
        if ($kind === 'film' && $this->calls->running($agent->id, $callKey)) {
            return ['state' => 'working', 'call' => $callKey];
        }
        $repeat = $this->calls->admit($agent->id, $callKey, $model->ref, $kind);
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
                $runner = $this->mediaRunner ?? throw new ModelCallError('bad_request', null, null, null, sprintf(t('peer.models.bad_request'), 'kind'));
                $files = $this->files ?? throw self::noFiles();
                $args = self::mediaArgs($kind, $request, $files, $agent);
                $this->ledger->reserve($agent, $model, ChatWire::tokensOf($request), 1, $callKey);
                $reserved = true;
                $pause = $this->pauses?->blocking(ModelRef::parse($model->ref));
                if ($pause !== null) {
                    throw new ModelCallError('rate_limited', 'paused', null, $pause['until'], t('peer.models.paused'));
                }
                if ($kind === 'film') {
                    $this->film($agent, $model, $args, $callKey, $runner, $files, $path);
                    return ['state' => 'working', 'call' => $callKey];
                }
                $result = ModelChain::within($path, fn(): array => $this->runMedia($agent, $model, $args, $callKey, $runner, $files, $gone));
                $this->calls->finish($agent->id, $callKey, $result);
                return $result;
            }
            $chat = self::cached(ChatWire::request($request, $model->ref, $this->media($agent)), $agent, $request);
            $input = ChatWire::tokensOf($request);
            $this->ledger->reserve($agent, $model, $input, $chat->maxTokens, $callKey);
            $reserved = true;
            $pause = $this->pauses?->blocking(ModelRef::parse($model->ref));
            if ($pause !== null) {
                throw new ModelCallError('rate_limited', 'paused', null, $pause['until'], t('peer.models.paused'));
            }
            // spec: brief/network.md#цепочки-моделей — a model of a neighbour called for this call takes its path further
            $result = ModelChain::within($path, fn(): array => $this->run($agent, $model, $chat, $callKey, ($params['stream'] ?? false) === true ? $notify : null, $notify, $gone, $input));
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
    private function run(Member $agent, SharedModel $model, ChatRequest $chat, string $callKey, ?Closure $pieces, ?Closure $notify, ?Cancellation $gone, int $inputTokens): array {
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
        $chars = 0;
        try {
            foreach ($this->models->stream($chat, $cancellation) as $event) {
                if ($event instanceof StreamEnd) {
                    $response = $event->response;
                    continue;
                }
                if ($event instanceof \Mercurius\Llm\TextDelta || $event instanceof \Mercurius\Llm\ReasoningDelta) {
                    $chars += strlen($event->text);
                }
                $piece = $pieces === null ? null : ChatWire::delta($event);
                if ($pieces !== null && $piece !== null) {
                    $pieces(A2a::MODEL_DELTA, ['call' => $callKey, 'n' => ++$n] + $piece);
                }
            }
        } catch (LlmException $e) {
            $this->record($model, null, $e->kind->value, $started);
            $this->chargeCounted($agent, $model, $callKey, $inputTokens, $chars, $e->kind->value);
            throw $this->refusal($e, ModelRef::parse($model->ref));
        } catch (CancelledException) {
            $why = $this->calls->whyStopped($agent->id, $callKey);
            $this->record($model, null, 'cancelled', $started);
            $this->chargeCounted($agent, $model, $callKey, $inputTokens, $chars, $why ?? 'cancelled');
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
        // the whole request, its cached part included: as the reserve and the receiver count it
        $this->ledger->settle($agent, $callKey, $response->usage->promptTokens(), $response->usage->outputTokens, $usd, $model->about->paid, 'done');
        $this->record($model, $response, null, $started);
        return ChatWire::response($response, $model->name, $usd, $model->about->paid);
    }

    /**
     * A call broken off after pieces went out: the provider did not count it, so this agent charges its own count — the
     * request and the answer so far, by the price of the model. A call that failed before any piece charges nothing.
     *
     * spec: brief/network.md#пограничные-случаи-провайдер-и-отдающий
     */
    private function chargeCounted(Member $agent, SharedModel $model, string $callKey, int $inputTokens, int $chars, string $why): void {
        if ($chars === 0) {
            return;
        }
        $output = (int) ceil($chars / ChatWire::CHARS_PER_TOKEN);
        try {
            $this->ledger->settle($agent, $callKey, $inputTokens, $output, ModelLedger::costOf($model, $inputTokens, $output), $model->about->paid, 'failed', $why);
        } catch (Throwable $e) {
            // the refusal of the provider goes to the neighbour as it was; the reserve is released by the sweep
            $this->logger->warning('A broken-off call of a neighbour was not charged', ['error' => $e::class]);
        }
    }

    /**
     * A call of a model of media: what it made waits on the disk for the receiver to take it by reference.
     *
     * spec: brief/network.md#виды-моделей-и-файлы-соседа
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws ModelCallError
     */
    private function runMedia(Member $agent, SharedModel $model, array $args, string $callKey, MediaRunner $runner, CallFiles $files, ?Cancellation $gone): array {
        $cancellation = new CompositeCancellation(
            $this->calls->cancellation($agent->id, $callKey),
            $gone ?? new NullCancellation(),
            new TimeoutCancellation(self::DEADLINE),
        );
        try {
            $made = $runner->run($model->kind, $model->ref, $args, $cancellation);
        } catch (CancelledException) {
            $why = $this->calls->whyStopped($agent->id, $callKey);
            throw new ModelCallError($why === null ? 'timeout' : 'unknown', $why, null, null, t($why === 'revoked' ? 'peer.models.revoked' : 'peer.models.cancelled'));
        } catch (\DomainException $e) {
            // the words of the provider do not go on the wire: they may name a model hidden by an alias
            $this->logger->notice('A model of media for a neighbour did not answer', ['model' => $model->ref, 'error' => mb_substr($e->getMessage(), 0, 200)]);
            throw new ModelCallError('server', null, null, null, t('peer.models.error.server'));
        }
        $usd = $model->about->paid === 'none' ? 0.0 : ($made['usd'] ?? 0.0);
        $usd = is_finite($usd) && $usd > 0.0 ? $usd : 0.0;
        $out = [];
        foreach ($made['files'] as $file) {
            $id = $files->keep($agent->id, $file['name'], $file['type'], $file['bytes']);
            $out[] = ['file' => A2a::SCHEME . $id, 'name' => $file['name'], 'mime' => $file['type'], 'size' => strlen($file['bytes'])];
        }
        // spec: brief/network.md#расход-и-стоимость-моделей-соседа — the tokens of a model of media count against the
        //       limit of tokens as those of text: a subscription is held only by it
        $input = max(0, $made['input'] ?? 0);
        $output = max(0, $made['output'] ?? 0);
        $this->ledger->settle($agent, $callKey, $input, $output, $usd, $model->about->paid, 'done');
        return ['state' => 'done', 'text' => $made['text'], 'files' => $out, 'usage' => ['input' => $input, 'output' => $output], 'usd' => $usd, 'paid' => $model->about->paid, 'model' => $model->name];
    }

    /**
     * A video from a description takes minutes: the call goes on here after CallModel answered, not stopped by a closed
     * connection, and its end is told to every connection of the participant (ModelCallUpdate); GetModelCall reads it.
     *
     * spec: brief/network.md#виды-моделей-и-файлы-соседа
     * ref: references/hermes-agent/agent/video_gen_provider.py@e96221fa:L165 (_create_and_poll) — start, poll, a deadline;
     *      here the giver polls its provider, the receiver waits for its outcome
     * @param array<string, mixed> $args
     * @param list<string> $path
     */
    private function film(Member $agent, SharedModel $model, array $args, string $callKey, MediaRunner $runner, CallFiles $files, array $path): void {
        \Amp\async(function () use ($agent, $model, $args, $callKey, $runner, $files, $path): void {
            try {
                $result = ModelChain::within($path, fn(): array => $this->runMedia($agent, $model, $args, $callKey, $runner, $files, null));
                $this->calls->finish($agent->id, $callKey, $result);
                $this->tellCall($agent, ['call' => $callKey, 'state' => 'done']);
            } catch (Throwable $e) {
                if (!$e instanceof ModelCallError) {
                    $this->logger->warning('A video for a neighbour failed', ['error' => $e::class]);
                    $e = new ModelCallError('server', null, null, null, t('peer.models.error.server'));
                }
                $this->ledger->settle($agent, $callKey, 0, 0, 0.0, $model->about->paid, 'failed', $e->kind);
                $this->calls->finish($agent->id, $callKey, $e);
                $this->tellCall($agent, ['call' => $callKey, 'state' => 'failed']);
            }
        })->ignore();
    }

    /** @param array<string, mixed> $params */
    private function tellCall(Member $agent, array $params): void {
        try {
            if ($this->tell !== null) {
                ($this->tell)($agent->id, A2a::MODEL_CALL_UPDATE, $params);
            }
        } catch (Throwable) {
            // the receiver asks GetModelCall by itself
        }
    }

    /**
     * The arguments of a kind from an untrusted request: the known ones only, the files by references to files this
     * participant sent ahead.
     *
     * @param array<array-key, mixed> $request
     * @return array<string, mixed>
     * @throws ModelCallError
     */
    private static function mediaArgs(string $kind, array $request, CallFiles $files, Member $agent): array {
        $args = [];
        foreach (self::MEDIA_ARGS[$kind] ?? [] as $i => $name) {
            /** @var mixed $value */
            $value = $request[$name] ?? null;
            if ($value === null) {
                if ($i === 0 && in_array($kind, ['image', 'voice', 'film'], true)) {
                    throw new ModelCallError('bad_request', null, null, null, sprintf(t('peer.models.bad_request'), $name));
                }
                continue;
            }
            $ok = $name === 'duration' ? is_int($value) && $value >= 1 && $value <= 600 : is_string($value) && mb_strlen($value) <= self::ARG_MAX;
            if (!$ok) {
                throw new ModelCallError('bad_request', null, null, null, sprintf(t('peer.models.bad_request'), $name));
            }
            /** @var int|string $value */
            $args[$name] = $value;
        }
        if (in_array($kind, self::FILE_KINDS, true)) {
            $args['files'] = self::filesOf($request['files'] ?? null, $files, $agent);
            if ($args['files'] === []) {
                throw new ModelCallError('bad_request', null, null, null, sprintf(t('peer.models.bad_request'), 'files'));
            }
        }
        if ($kind === 'film' && isset($request['first_frame'])) {
            $args['first_frame'] = self::filesOf([$request['first_frame']], $files, $agent)[0];
        }
        return $args;
    }

    /**
     * @return list<array{name: string, mime: string, bytes: string}>
     * @throws ModelCallError
     */
    private static function filesOf(mixed $list, CallFiles $files, Member $agent): array {
        if (!is_array($list) || !array_is_list($list) || count($list) > self::FILES_MAX) {
            throw new ModelCallError('bad_request', null, null, null, sprintf(t('peer.models.bad_request'), 'files'));
        }
        $out = [];
        $bytes = 0;
        /** @var mixed $item */
        foreach ($list as $item) {
            /** @var mixed $ref */
            $ref = is_array($item) ? ($item['file'] ?? null) : null;
            $file = is_string($ref) && str_starts_with($ref, A2a::SCHEME) ? $files->file($agent->id, substr($ref, strlen(A2a::SCHEME))) : null;
            if ($file === null) {
                throw new ModelCallError('bad_request', 'gone', null, null, t('peer.models.file_not_given'));
            }
            $bytes += $file['size'];
            if ($bytes > self::MEDIA_MAX) {
                throw new ModelCallError('bad_request', 'too_large', null, null, t('peer.models.too_large'));
            }
            /** @var mixed $mime */
            $mime = is_array($item) ? ($item['mime'] ?? null) : null;
            $out[] = ['name' => $file['name'], 'mime' => is_string($mime) && $mime !== '' ? A2a::mediaType($mime, $file['name']) : $file['mime'], 'bytes' => \Amp\File\read($file['path'])];
        }
        return $out;
    }

    /**
     * What the call cost the one who pays: 0 when nobody pays for it, else what the provider counted.
     *
     * spec: brief/network.md#расход-и-стоимость-моделей-соседа
     */
    private static function cost(SharedModel $model, ChatResponse $response): float {
        // a model of a neighbour costs 0 here: what the chain above paid is its cost
        $usd = $model->about->paid === 'none' ? 0.0 : ($response->usage->costUsd ?? 0.0) + ($response->usage->remoteUsd ?? 0.0);
        return is_finite($usd) && $usd > 0.0 ? $usd : 0.0;
    }

    /**
     * A failure of the provider as a refusal for the neighbour: its kind and times, not its words — they may name a
     * model hidden by an alias or a link above in a chain. A loop found above stays a loop; a window used up above is a
     * pause of the model below until the same time. A pause this agent put on the provider or the model by its own
     * rules (a lost sign-in, a window without a named time) goes as `paused` of its kind until it ends.
     *
     * spec: brief/network.md#цепочки-моделей
     * spec: brief/network.md#пограничные-случаи-провайдер-и-отдающий
     */
    private function refusal(LlmException $e, ModelRef $ref): ModelCallError {
        $above = $e->getPrevious();
        if ($above instanceof ModelCallError && $above->reason === 'loop') {
            return new ModelCallError('bad_request', 'loop', null, null, t('peer.models.loop'), A2a::ERR_LOOP);
        }
        if ($e->modelOutsidePlan()) {
            return new ModelCallError($e->kind->value, 'plan', null, null, t('peer.models.error.' . $e->kind->value));
        }
        $resetsAt = $e->resetsAt;
        $waits = in_array($e->kind, [ErrorKind::RateLimited, ErrorKind::Auth, ErrorKind::InsufficientCredits], true);
        if ($waits && $resetsAt === null) {
            $pause = $this->pauses?->blocking($ref);
            $resetsAt = $pause === null || $pause['why'] === ProviderPauses::PLAN ? null : $pause['until'];
        }
        return new ModelCallError($e->kind->value, $waits && $resetsAt !== null ? 'paused' : null, $e->retryAfter, $resetsAt, t('peer.models.error.' . $e->kind->value));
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
            // a model of a neighbour further up a chain: what the call cost there is kept beside, as for a call of this agent
            remoteUsd: $usage?->remoteUsd,
            remoteTokens: $usage !== null && str_starts_with($model->ref, PeerModelProviders::PREFIX) ? $usage->totalTokens() : null,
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


    /** @param array<array-key, mixed> $params */
    private static function callKey(array $params): string {
        $key = $params['call'] ?? null;
        if (!is_string($key) || preg_match(self::CALL_KEY, $key) !== 1) {
            throw new ModelCallError('bad_request', null, null, null, sprintf(t('peer.models.bad_request'), 'call'));
        }
        return $key;
    }
}
