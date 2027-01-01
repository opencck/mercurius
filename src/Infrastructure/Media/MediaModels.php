<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Media;

use Amp\CancelledException;
use Amp\Http\Client\BufferedContent;
use Amp\Http\Client\Form;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\Request;
use Closure;
use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\FinishReason;
use Mercurius\Llm\ImageRequest;
use Mercurius\Llm\LlmClient;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\MediaPart;
use Mercurius\Llm\Message;
use Mercurius\Llm\OpenAI\OpenAIClient;
use Mercurius\Llm\OpenRouter\ImageClient;
use Mercurius\Llm\OpenRouter\OpenRouterClient;
use Mercurius\Llm\Provider\MediaApis;
use Mercurius\Llm\RetryingClient;
use Mercurius\Llm\Usage;
use OpenCCK\Domain\Agent\ModelRef;
use OpenCCK\Domain\Entity\LlmCall;
use OpenCCK\Domain\Repository\LlmCallRepository;
use OpenCCK\Infrastructure\Config\MediaSettings;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function Mercurius\I18n\t;

/**
 * Vision, speech and video models over OpenAI-compatible APIs: images and video as parts of a chat message
 * (`image_url`, `video_url` with data: URLs), speech as a file upload to /audio/transcriptions. The provider comes
 * from the reference: openrouter: (or a bare author/slug), openai:, custom:<endpoint>/<model> — an address of the
 * owner's own (MEDIA_ENDPOINTS, its key a vault secret). The models get only the file and the question, never the
 * conversation; every call is recorded like a text model's.
 *
 * spec: brief/internet.md#модели-вложений — models, calls, spend
 * ref: references/hermes-agent/tools/vision_tools.py@e96221fa:L348-L356 (_image_to_base64_data_url) — an image goes as
 *      a data: URL to an auxiliary vision model; here to the first model of the owner's list that answers
 */
final class MediaModels {
    public const OPENROUTER = 'https://openrouter.ai/api/v1';
    public const OPENAI = 'https://api.openai.com/v1';
    /** the room of an answer together with the reasoning of a model that thinks first */
    private const MAX_TOKENS = 4000;
    /** the room of the second try, when the reasoning took all of the first */
    private const MAX_TOKENS_RETRY = 8000;
    private const RESPONSE_MAX = 1_048_576;

    /**
     * @param Closure(string): ?string $endpointKey the key of an own endpoint by its name; null — none
     * @param array<string, LlmClient> $clients the text models' clients of the other providers (anthropic, bedrock,
     *                                          codex): a picture goes to such a model through its provider's client
     * @param HttpClient|null $localHttp a direct client for an own endpoint inside the host's network (a compose
     *                                   service such as whisper, localhost, a private address): the models'
     *                                   route (VLESS) does not reach it; null — the models' client for every address
     */
    public function __construct(
        private readonly HttpClient $http,
        private readonly ?string $openRouterKey,
        private readonly ?string $openAiKey,
        private readonly MediaSettings $settings,
        private readonly Closure $endpointKey,
        private readonly LlmCallRepository $calls,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly array $clients = [],
        private readonly ?HttpClient $localHttp = null,
        /** @var (Closure(): ?array{key: string, url: string})|null the key of Alibaba Model Studio and its address, for its video models */
        private readonly ?Closure $alibaba = null,
        /** seconds between the questions about a video job; null — what each provider advises */
        private readonly ?float $videoPollEvery = null,
        /** @var (Closure(string): ?array{base: string, key: string})|null the address and the key of a provider with a key, for its media */
        private readonly ?Closure $providerAccess = null,
        /** of the agent: a provider is told which client calls it */
        private readonly string $version = 'dev',
        /** links in the answers of providers (a picture by its address): through the route of the models; null — directly, checked */
        private readonly ?HttpClient $linkHttp = null,
    ) {
        $this->cost = new \OpenCCK\App\Agent\Model\CallCost();
    }

    /**
     * A model of a provider with a key whose media go by the API of OpenAI: [provider, model, base, key]; a string —
     * why it cannot be called (the provider gives no such kind, or has no key); null — not such a model (OpenRouter,
     * an own endpoint, an MCP, a peer, a bare author/slug).
     *
     * spec: brief/models.md#медиа-у-провайдеров-по-ключу
     *
     * @return array{string, string, string, string}|string|null
     */
    private function provided(string $ref, string $kind): array|string|null {
        if (preg_match('~^([a-z][a-z0-9_-]*):(.+)$~', $ref, $parts) !== 1 || in_array($parts[1], [ModelRef::OPENROUTER, 'custom', ...array_keys(MediaSettings::MODULES)], true)
            || str_starts_with($ref, \OpenCCK\App\Mcp\McpModelProviders::PREFIX) || MediaSettings::peerRef($ref)) {
            return null;
        }
        [, $provider, $model] = $parts;
        if (!MediaApis::supports($provider, $kind)) {
            return sprintf(t('media.models.provider_no_kind'), $provider, $kind, implode(', ', MediaApis::providers($kind)));
        }
        $access = $this->providerAccess === null ? null : ($this->providerAccess)($provider);
        if ($access === null) {
            return sprintf(t('media.models.no_key'), \OpenCCK\Domain\Agent\ProviderProfile::of($provider)->keyEnv ?? strtoupper($provider) . '_API_KEY');
        }
        return [$provider, $model, $access['base'], $access['key']];
    }

    private ?\OpenCCK\Domain\Repository\RunRepository $runs = null;

    /**
     * The runs whose counters take the tokens of a media call made inside a run, as a search made by a run does.
     *
     * spec: brief/operations.md#расход-что-знает-агент — the tokens of a run are all the tokens its calls spent
     */
    public function useRuns(\OpenCCK\Domain\Repository\RunRepository $runs): void {
        $this->runs = $runs;
    }

    private \OpenCCK\App\Agent\Model\CallCost $cost;

    /** spec: brief/operations.md#расход-что-знает-агент — the price of a call whose answer names none */
    public function useCost(\OpenCCK\App\Agent\Model\CallCost $cost): void {
        $this->cost = $cost;
    }

    /** @var (Closure(string): ?\Mercurius\Llm\ModelCatalog\ModelInfo)|null a model of the catalog by its reference */
    private ?Closure $catalog = null;

    /**
     * The catalog the price of a speech model is read from: the answer of the audio carries no cost.
     *
     * spec: brief/models.md#генерация-речи
     *
     * @param Closure(string): ?\Mercurius\Llm\ModelCatalog\ModelInfo $catalog
     */
    public function useCatalog(Closure $catalog): void {
        $this->catalog = $catalog;
    }

    /** @var (Closure(string, \Amp\Cancellation): ?string)|null a WAV as Ogg/Opus; null — no converter now */
    private ?Closure $toOpus = null;

    /**
     * The converter of a speech into Ogg/Opus — the voice message of Telegram; without it the WAV is kept.
     *
     * spec: brief/models.md#генерация-речи
     * ref: references/hermes-agent/tools/tts_tool_delivery.py@e96221fa:L104-L106, L261-L274 — the Ogg/Opus encoding a
     *      voice bubble takes; without ffmpeg the WAV is written as it is
     *
     * @param Closure(string, \Amp\Cancellation): ?string $toOpus
     */
    public function useOpus(Closure $toOpus): void {
        $this->toOpus = $toOpus;
    }

    /** @var list<RegistryMedia> */
    private array $registryMedia = [];

    /**
     * The models of the providers of the registry stand in the categories of media too: of MCP servers
     * (`mcp-<entry>:<model>`) and of peers (`peer-<name>:<model>`).
     *
     * spec: brief/skills-mcp.md#провайдеры-моделей-от-mcp
     * spec: brief/network.md#виды-моделей-и-файлы-соседа
     */
    public function useMedia(RegistryMedia $media): void {
        $this->registryMedia[] = $media;
    }

    /** The source that calls a model of the registry; null — the model is not of the registry. */
    private function registryMedia(string $ref): ?RegistryMedia {
        foreach ($this->registryMedia as $media) {
            if ($media->owns($ref)) {
                return $media;
            }
        }
        return null;
    }

    /** Whether a model is of a provider of the registry (MCP or a peer), by the prefix of its name. */
    private static function ofRegistry(string $ref): bool {
        return McpMedia::ownsRef($ref) || str_starts_with($ref, \OpenCCK\App\Agent\Model\ProviderRegistry::PEER . '-');
    }

    /**
     * A model of a provider of an MCP: its answer as text and files, the call kept in the spend like any other.
     *
     * @param non-empty-string $purpose
     * @param array<string, mixed> $args
     * @return array{?string, list<array{name: string, type: string, bytes: string}>, ?string} the text, the files, why it failed
     */
    private function viaMcp(string $ref, string $kind, string $purpose, array $args, MediaCall $call): array {
        $started = microtime(true);
        $media = $this->registryMedia($ref);
        if ($media === null) {
            return [null, [], sprintf(t('model.lists.mcp_unknown'), $ref, '—')];
        }
        try {
            $answer = $media->call($ref, $kind, $args, $call->cancellation);
        } catch (\DomainException $e) {
            $this->record($ref, $purpose, [], $e->getMessage(), $call, (int) round((microtime(true) - $started) * 1000.0));
            $this->logger->notice('A model of an MCP did not answer', ['model' => $ref, 'error' => mb_substr($e->getMessage(), 0, 200)]);
            return [null, [], $e->getMessage()];
        }
        // spec: brief/network.md#расход-и-стоимость-моделей-соседа — what a peer paid is kept apart from the cost here
        $this->record($ref, $purpose, ['usage' => ['cost' => $answer['cost'], 'remote' => $answer['remote'] ?? null, 'prompt_tokens' => $answer['input'] ?? 0, 'completion_tokens' => $answer['output'] ?? 0]], null, $call, (int) round((microtime(true) - $started) * 1000.0));
        return [$answer['text'], $answer['files'], null];
    }

    /**
     * Speech from a text by a model of the voice category: a model of an MCP, or of OpenRouter (its speech API). The
     * cost is counted by the price of the catalog: a model priced by the character costs its characters, another one
     * is recorded without a cost.
     *
     * spec: brief/models.md#генерация-речи
     *
     * @return array{?array{name: string, type: string, bytes: string, voice?: ?string}, ?string} the file (the voice it was said with), why not
     */
    public function voice(string $ref, string $text, MediaCall $call, ?string $voice = null, ?string $instructions = null): array {
        if (self::ofRegistry($ref)) {
            [, $files, $error] = $this->viaMcp($ref, 'voice', 'media-voice', ['text' => $text], $call);
            return [$files[0] ?? null, $error ?? ($files === [] ? t('media.mcp.no_file') : null)];
        }
        // spec: brief/models.md#медиа-у-провайдеров-по-ключу — a model of a provider that gives the speech API of OpenAI
        $provided = $this->provided($ref, MediaApis::SPEECH);
        if (is_string($provided)) {
            return [null, $provided];
        }
        if ($provided === null) {
            if (!MediaSettings::openRouter($ref)) {
                return [null, sprintf(t('media.mcp.only_mcp'), $ref)];
            }
            if ($this->openRouterKey === null) {
                return [null, sprintf(t('media.models.no_key'), 'OPENROUTER_API_KEY')];
            }
            $model = str_starts_with($ref, ModelRef::OPENROUTER . ':') ? substr($ref, strlen(ModelRef::OPENROUTER) + 1) : $ref;
            $key = $this->openRouterKey;
            $make = fn(): \Mercurius\Llm\SpeechResult => (new \Mercurius\Llm\OpenRouter\SpeechClient($this->http, $key, appName: 'Mercurius'))
                ->generate(new \Mercurius\Llm\SpeechRequest($model, $text, $voice, $instructions), $call->cancellation);
        } else {
            [$provider, $model, $base, $key] = $provided;
            $make = fn(): \Mercurius\Llm\SpeechResult => (new \Mercurius\Llm\OpenAI\AudioClient($this->clientFor($base), $key, $base, $provider))
                ->speak(new \Mercurius\Llm\SpeechRequest($model, $text, $voice ?? MediaApis::voice($provider, $model), $instructions), MediaApis::speechFormat($provider), MediaApis::speechLimit($provider), $call->cancellation);
        }
        $started = microtime(true);
        $result = null;
        $error = null;
        try {
            $result = $make();
        } catch (CancelledException $e) {
            throw $e;
        } catch (LlmException $e) {
            $error = $e->status === null ? $e->getMessage() : sprintf('HTTP %d: %s', $e->status, mb_substr($e->getMessage(), 0, 300));
        } catch (\InvalidArgumentException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            $error = t('media.models.no_answer') . (new \ReflectionClass($e))->getShortName();
        }
        $info = $this->catalog === null ? null : ($this->catalog)($provided === null ? ModelRef::OPENROUTER . ':' . $model : $provided[0] . ':' . $model);
        // a speech model priced by the character: the price of its input is per character, nothing for the output
        $cost = $result !== null && $info !== null && $info->inputPricePerToken !== null && ($info->outputPricePerToken ?? 0.0) <= 0.0
            ? (float) mb_strlen($text) * $info->inputPricePerToken
            : null;
        $this->record($ref, 'media-voice', ['usage' => ['cost' => $cost]], $error, $call, (int) round((microtime(true) - $started) * 1000.0));
        if ($result === null) {
            $this->logger->notice('Speech model did not speak', ['model' => $ref, 'error' => mb_substr((string) $error, 0, 200)]);
            return [null, $error];
        }
        [$bytes, $mime] = [$result->bytes, $result->mime];
        if ($mime === 'audio/wav' && $this->toOpus !== null) {
            // a voice message of Telegram is Ogg/Opus: a WAV sent as one shows 0:00 and is not played
            try {
                $opus = ($this->toOpus)($bytes, $call->cancellation);
            } catch (CancelledException $e) {
                throw $e;
            } catch (Throwable $e) {
                $opus = null;
                $this->logger->notice('Speech was not converted to Opus', ['error' => mb_substr($e->getMessage(), 0, 200)]);
            }
            if ($opus !== null && $opus !== '') {
                [$bytes, $mime] = [$opus, 'audio/ogg'];
            }
        }
        $ext = ['audio/mpeg' => 'mp3', 'audio/ogg' => 'ogg', 'audio/wav' => 'wav', 'audio/aac' => 'aac', 'audio/flac' => 'flac'][$mime] ?? 'bin';
        return [['name' => 'speech.' . $ext, 'type' => $mime, 'bytes' => $bytes, 'voice' => $result->voice], null];
    }

    /**
     * A video from a description by a model of the film category: a model of an MCP, of OpenRouter (its video API) or
     * of Alibaba Model Studio (its tasks of Wan); the cost the provider reports is recorded like any call.
     *
     * spec: brief/models.md#генерация-видео
     *
     * spec: packages/llm/BRIEF.md#видео — a video of Alibaba goes to a file on the disk by the stream, any size; then
     *       'bytes' is empty and 'file' is its path, the caller's to remove
     *
     * @return array{?array{name: string, type: string, bytes: string, file?: string}, ?string} the file, why not
     */
    public function film(string $ref, string $prompt, ?string $aspectRatio, MediaCall $call, ?int $duration = null, ?string $resolution = null, ?MediaPart $firstFrame = null, ?bool $audio = null): array {
        if (self::ofRegistry($ref)) {
            [, $files, $error] = $this->viaMcp($ref, 'film', 'media-film', ['prompt' => $prompt] + ($aspectRatio === null ? [] : ['aspect_ratio' => $aspectRatio]), $call);
            return [$files[0] ?? null, $error ?? ($files === [] ? t('media.mcp.no_file') : null)];
        }
        $alibaba = str_starts_with($ref, 'alibaba:');
        $model = $alibaba ? substr($ref, 8) : (str_starts_with($ref, ModelRef::OPENROUTER . ':') ? substr($ref, strlen(ModelRef::OPENROUTER) + 1) : $ref);
        $every = $this->videoPollEvery;
        if ($alibaba) {
            $account = $this->alibaba === null ? null : ($this->alibaba)();
            if ($account === null) {
                return [null, sprintf(t('media.models.no_key'), 'DASHSCOPE_API_KEY')];
            }
            $maker = static fn(HttpClient $http): \Mercurius\Llm\Alibaba\VideoClient => new \Mercurius\Llm\Alibaba\VideoClient($http, $account['key'], $account['url'], pollEvery: $every ?? 15.0, downloadDir: sys_get_temp_dir());
        } elseif ($this->openRouterKey === null) {
            return [null, sprintf(t('media.models.no_key'), 'OPENROUTER_API_KEY')];
        } else {
            $key = $this->openRouterKey;
            $maker = static fn(HttpClient $http): \Mercurius\Llm\OpenRouter\VideoClient => new \Mercurius\Llm\OpenRouter\VideoClient($http, $key, appName: 'Mercurius', pollEvery: $every ?? 10.0);
        }
        $started = microtime(true);
        $result = null;
        $error = null;
        try {
            $result = $maker($this->http)->generate(new \Mercurius\Llm\VideoRequest($model, $prompt, $duration, $aspectRatio, $resolution, $firstFrame, $audio), $call->cancellation);
        } catch (CancelledException $e) {
            throw $e;
        } catch (LlmException $e) {
            $error = $e->getMessage();
        } catch (\InvalidArgumentException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            $error = t('media.models.no_answer') . (new \ReflectionClass($e))->getShortName();
        }
        $this->record($ref, 'media-film', ['usage' => ['cost' => $result?->costUsd]], $error, $call, (int) round((microtime(true) - $started) * 1000.0));
        if ($result === null) {
            $this->logger->notice('Video model did not make a video', ['model' => $ref, 'error' => mb_substr((string) $error, 0, 200)]);
            return [null, $error];
        }
        return [['name' => 'video.mp4', 'type' => $result->mime, 'bytes' => $result->bytes] + ($result->file === null ? [] : ['file' => $result->file]), null];
    }

    /**
     * Pictures drawn by an image model of OpenRouter; the cost OpenRouter reports is recorded like any call.
     *
     * spec: brief/models.md#генерация-картинок — image generation
     */
    public function draw(string $ref, string $prompt, ?string $aspectRatio, MediaCall $call): MediaDrawing {
        if (self::ofRegistry($ref)) {
            [, $files, $error] = $this->viaMcp($ref, 'image', 'media-image', ['prompt' => $prompt] + ($aspectRatio === null || $aspectRatio === 'auto' ? [] : ['aspect_ratio' => $aspectRatio]), $call);
            $images = [];
            foreach ($files as $file) {
                if (str_starts_with($file['type'], 'image/')) {
                    $images[] = MediaPart::image($file['type'], $file['bytes']);
                }
            }
            return new MediaDrawing($images, $error ?? ($images === [] ? t('media.mcp.no_file') : null), $ref);
        }
        // spec: brief/models.md#медиа-у-провайдеров-по-ключу — a model of a provider that gives the images API of OpenAI
        $provided = $this->provided($ref, MediaApis::IMAGE);
        if (is_string($provided)) {
            return new MediaDrawing([], $provided, $ref);
        }
        if ($provided === null) {
            $model = str_starts_with($ref, ModelRef::OPENROUTER . ':') ? substr($ref, strlen(ModelRef::OPENROUTER) + 1) : $ref;
            if ($this->openRouterKey === null) {
                return new MediaDrawing([], sprintf(t('media.models.no_key'), 'OPENROUTER_API_KEY'), $ref);
            }
            $key = $this->openRouterKey;
            $make = fn(): \Mercurius\Llm\ImageResult => (new ImageClient($this->http, $key, appName: 'Mercurius'))
                ->generate(new ImageRequest($model, $prompt, 1, $aspectRatio), $call->cancellation);
        } else {
            [$provider, $model, $base, $key] = $provided;
            // a link of a picture comes from the answer of a provider: fetched with no redirects and to no inner address
            // spec: brief/agent-loop.md#прокси-по-умолчанию — through the route of the models when it is VLESS: no local DNS
            $links = $this->linkHttp ?? \OpenCCK\Infrastructure\Http\HttpClients::guarded(new \OpenCCK\App\Agent\Tool\Guard\AddressGuard());
            $make = MediaApis::imageForm($provider) === MediaApis::FORM_NVIDIA
                // spec: brief/models.md#провайдер-nvidia — every model has an address of its own and a form of its own
                ? fn(): \Mercurius\Llm\ImageResult => (new \Mercurius\Llm\Nvidia\ImagesClient($this->clientFor($base), $key, $this->version))
                    ->generate(new ImageRequest($model, $prompt, 1, $aspectRatio), $call->cancellation)
                : fn(): \Mercurius\Llm\ImageResult => (new \Mercurius\Llm\OpenAI\ImagesClient($this->clientFor($base), $key, $base, $provider, links: $links))
                    ->generate(new ImageRequest($model, $prompt, 1, $aspectRatio), MediaApis::imageFormat($provider, $model), $call->cancellation);
        }
        $started = microtime(true);
        $images = [];
        $usage = new Usage();
        $error = null;
        try {
            $result = $make();
            $images = $result->images;
            $usage = $result->usage;
        } catch (CancelledException $e) {
            throw $e;
        } catch (LlmException $e) {
            $error = $e->status === null ? $e->getMessage() : sprintf('HTTP %d: %s', $e->status, mb_substr($e->getMessage(), 0, 300));
        } catch (\InvalidArgumentException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            $error = t('media.models.no_answer') . (new \ReflectionClass($e))->getShortName();
        }
        $this->record($ref, 'media-image', ['usage' => ['prompt_tokens' => $usage->promptTokens(), 'completion_tokens' => $usage->outputTokens, 'cache_read_tokens' => $usage->cacheReadTokens, 'cache_write_tokens' => $usage->cacheWriteTokens, 'reasoning_tokens' => $usage->reasoningTokens, 'cost' => $usage->costUsd]], $error, $call, (int) round((microtime(true) - $started) * 1000.0));
        if ($error !== null) {
            $this->logger->notice('Image model did not draw', ['model' => $ref, 'error' => mb_substr($error, 0, 200)]);
        }
        return new MediaDrawing($images, $error, $ref);
    }

    /** @param list<array{bytes: string, mime: string}> $images */
    public function look(string $ref, array $images, string $prompt, MediaCall $call): MediaAnswer {
        if (self::ofRegistry($ref)) {
            try {
                $files = McpMedia::files(array_map(static fn(int $i, array $image): array => ['name' => sprintf('image-%d.%s', $i + 1, explode('/', $image['mime'])[1] ?? 'bin'), 'mime' => $image['mime'], 'bytes' => $image['bytes']], array_keys($images), $images));
            } catch (\DomainException $e) {
                // too large for the server: an answer, so the next model of the category is tried
                return new MediaAnswer(null, $e->getMessage(), $ref);
            }
            [$text, , $error] = $this->viaMcp($ref, 'vision', 'media-vision', ['question' => $prompt, 'files' => $files], $call);
            return new MediaAnswer($text, $error, $ref);
        }
        return $this->chat($ref, $prompt, array_map(static fn(array $i): MediaPart => MediaPart::image($i['mime'], $i['bytes']), $images), 'media-vision', $call);
    }

    public function video(string $ref, string $bytes, string $mime, string $prompt, MediaCall $call): MediaAnswer {
        if (self::ofRegistry($ref)) {
            try {
                $file = McpMedia::file('video.' . (explode('/', $mime)[1] ?? 'mp4'), $mime, $bytes);
            } catch (\DomainException $e) {
                return new MediaAnswer(null, $e->getMessage(), $ref);
            }
            [$text, , $error] = $this->viaMcp($ref, 'video', 'media-video', ['question' => $prompt, 'files' => [$file]], $call);
            return new MediaAnswer($text, $error, $ref);
        }
        return $this->chat($ref, $prompt, [MediaPart::video($mime, $bytes)], 'media-video', $call);
    }

    public function transcribe(string $ref, string $bytes, string $fileName, MediaCall $call): MediaAnswer {
        if (self::ofRegistry($ref)) {
            try {
                $file = McpMedia::file($fileName, 'application/octet-stream', $bytes);
            } catch (\DomainException $e) {
                return new MediaAnswer(null, $e->getMessage(), $ref);
            }
            [$text, , $error] = $this->viaMcp($ref, 'speech', 'media-speech', ['files' => [$file]], $call);
            return new MediaAnswer($text, $error, $ref);
        }
        // spec: brief/models.md#медиа-у-провайдеров-по-ключу — Groq, DeepInfra, z.ai hear in the form of OpenAI at their
        //       address with their key; OpenAI by its own key, as before
        $provided = str_starts_with($ref, ModelRef::OPENAI . ':') ? null : $this->provided($ref, MediaApis::TRANSCRIPTION);
        if (is_string($provided)) {
            return new MediaAnswer(null, $provided, $ref);
        }
        $target = $provided === null ? $this->target($ref) : [$provided[2], $provided[1], $provided[3]];
        if (is_string($target)) {
            return new MediaAnswer(null, $target, $ref);
        }
        [$base, $model, $key] = $target;
        if ($base === self::OPENROUTER && $key !== null) {
            return $this->transcribeOpenRouter($ref, $model, $key, $bytes, $fileName, $call);
        }
        $form = new Form();
        $form->addField('model', $model);
        $form->addStream('file', BufferedContent::fromString($bytes, 'application/octet-stream'), $fileName);
        $request = new Request($base . '/audio/transcriptions', 'POST');
        $request->setBody($form);
        return $this->send($request, $key, $ref, 'media-speech', $call, static function (array $data): ?string {
            return isset($data['text']) && is_string($data['text']) ? $data['text'] : null;
        });
    }

    /**
     * Speech with the time of each word, where the model's API gives it (`verbose_json` of the OpenAI form at the
     * model's own address — the speech modules of this host, the owner's endpoints, OpenAI); elsewhere the text alone.
     *
     * spec: brief/internet.md#сервис-voiceprint-без-настройки — words with their time are glued with the voices
     */
    public function transcribeWords(string $ref, string $bytes, string $fileName, MediaCall $call): MediaAnswer {
        $prefix = strstr($ref, ':', true);
        if (!in_array($prefix, ['custom', ModelRef::OPENAI, ...array_keys(MediaSettings::MODULES)], true)) {
            return $this->transcribe($ref, $bytes, $fileName, $call);
        }
        $target = $this->target($ref);
        if (is_string($target)) {
            return new MediaAnswer(null, $target, $ref);
        }
        [$base, $model, $key] = $target;
        $form = new Form();
        $form->addField('model', $model);
        $form->addField('response_format', 'verbose_json');
        $form->addField('timestamp_granularities[]', 'word');
        $form->addStream('file', BufferedContent::fromString($bytes, 'application/octet-stream'), $fileName);
        $request = new Request($base . '/audio/transcriptions', 'POST');
        $request->setBody($form);
        $words = [];
        $answer = $this->send($request, $key, $ref, 'media-speech', $call, static function (array $data) use (&$words): ?string {
            $words = self::words($data['words'] ?? null);
            return isset($data['text']) && is_string($data['text']) ? $data['text'] : null;
        });
        return new MediaAnswer($answer->text, $answer->error, $answer->model, $answer->text === null ? [] : $words);
    }

    /** The most words with their time taken from an answer: hours of speech, not more. */
    public const WORDS_MAX = 100_000;

    /**
     * Words with their time from an answer of the OpenAI form; what does not fit is left out.
     *
     * @return list<array{word: string, start: float, end: float}>
     */
    public static function words(mixed $raw): array {
        $words = [];
        /** @var mixed $w */
        foreach (is_array($raw) ? $raw : [] as $w) {
            if (count($words) >= self::WORDS_MAX) {
                break;
            }
            if (is_array($w) && isset($w['word']) && is_string($w['word']) && is_numeric($w['start'] ?? null) && is_numeric($w['end'] ?? null) && trim($w['word']) !== ''
                && is_finite((float) $w['start']) && is_finite((float) $w['end'])) {
                $words[] = ['word' => trim($w['word']), 'start' => (float) $w['start'], 'end' => (float) $w['end']];
            }
        }
        return $words;
    }

    /**
     * Speech heard by a speech-to-text model of OpenRouter: its endpoint takes the audio as base64 in JSON, not as the
     * form of OpenAI, and reports the cost.
     *
     * spec: brief/internet.md#модели-вложений — models, calls, spend
     */
    private function transcribeOpenRouter(string $ref, string $model, string $key, string $bytes, string $fileName, MediaCall $call): MediaAnswer {
        $started = microtime(true);
        $text = null;
        $error = null;
        $usage = new Usage();
        try {
            $heard = (new \Mercurius\Llm\OpenRouter\TranscriptionClient($this->http, $key, appName: 'Mercurius'))->transcribe($model, $bytes, $fileName, cancellation: $call->cancellation);
            $text = $heard->text;
            $usage = $heard->usage;
        } catch (CancelledException $e) {
            throw $e;
        } catch (LlmException $e) {
            $error = $e->status === null ? $e->getMessage() : sprintf('HTTP %d: %s', $e->status, mb_substr($e->getMessage(), 0, 300));
        } catch (Throwable $e) {
            $error = t('media.models.no_answer') . (new \ReflectionClass($e))->getShortName();
        }
        $this->record($ref, 'media-speech', ['usage' => ['prompt_tokens' => $usage->promptTokens(), 'completion_tokens' => $usage->outputTokens, 'cache_read_tokens' => $usage->cacheReadTokens, 'cache_write_tokens' => $usage->cacheWriteTokens, 'reasoning_tokens' => $usage->reasoningTokens, 'cost' => $usage->costUsd]], $error, $call, (int) round((microtime(true) - $started) * 1000.0));
        if ($error !== null) {
            $this->logger->notice('Media model failed', ['model' => $ref, 'purpose' => 'media-speech', 'error' => mb_substr($error, 0, 200)]);
        }
        return new MediaAnswer($text, $error, $ref);
    }

    /**
     * The first model of the list that answers; when none does, every reason.
     *
     * @param list<string> $refs
     * @param Closure(string): MediaAnswer $call
     */
    public function first(array $refs, Closure $call): MediaAnswer {
        $errors = [];
        foreach ($refs as $ref) {
            $answer = $call($ref);
            if ($answer->text !== null) {
                return $answer;
            }
            $errors[] = $ref . ': ' . ($answer->error ?? t('media.models.empty'));
        }
        return new MediaAnswer(null, $errors === [] ? t('media.models.none') : implode('; ', $errors), $refs[0] ?? '');
    }

    /**
     * A picture or a video with its question, through the same client as the text models: one way of retries,
     * of errors and of spend.
     *
     * spec: brief/internet.md#модели-вложений — models, calls, spend
     *
     * @param list<MediaPart> $media
     * @param non-empty-string $purpose
     */
    private function chat(string $ref, string $prompt, array $media, string $purpose, MediaCall $call): MediaAnswer {
        $own = $this->ownClient($ref);
        if ($own !== null) {
            [$client, $model] = $own;
        } else {
            $target = $this->target($ref);
            if (is_string($target)) {
                return new MediaAnswer(null, $target, $ref);
            }
            [$base, $model, $key] = $target;
            $client = new RetryingClient(match ($base) {
                // OpenAI takes max_completion_tokens; the other endpoints speak the dialect of OpenRouter
                self::OPENAI => new OpenAIClient($this->http, (string) $key, transferTimeout: 180.0),
                default => new OpenRouterClient($this->clientFor($base), $key ?? 'none', $base, transferTimeout: 180.0),
            }, maxAttempts: 2, baseDelay: 0.5);
        }
        $started = microtime(true);
        $text = null;
        $error = null;
        $usage = new Usage();
        $finish = FinishReason::Stop;
        try {
            $response = $client->complete(new ChatRequest($model, [Message::user($prompt, $media)], [], self::MAX_TOKENS), $call->cancellation);
            $usage = $response->usage;
            $room = self::MAX_TOKENS;
            // spec: brief/internet.md#модели-вложений — a model that reasons before it answers spends the room of the
            //      answer on the reasoning and returns nothing: it is asked once more with room for both
            // ref: references/hermes-agent/tools/vision_tools.py@e96221fa:L825-L835 (_call_vision_llm) — one retry on an
            //      empty answer of a reasoning model; hermes repeats the same call, here the second one gets more room
            if (trim($response->text) === '' && $response->finishReason === FinishReason::Length) {
                $room = self::MAX_TOKENS_RETRY;
                $response = $client->complete(new ChatRequest($model, [Message::user($prompt, $media)], [], $room), $call->cancellation);
                $usage = new Usage(
                    $usage->inputTokens + $response->usage->inputTokens,
                    $usage->outputTokens + $response->usage->outputTokens,
                    $usage->cacheReadTokens + $response->usage->cacheReadTokens,
                    $usage->cacheWriteTokens + $response->usage->cacheWriteTokens,
                    $usage->reasoningTokens + $response->usage->reasoningTokens,
                    costUsd: $usage->costUsd === null && $response->usage->costUsd === null ? null : ($usage->costUsd ?? 0.0) + ($response->usage->costUsd ?? 0.0),
                );
            }
            $text = trim($response->text) === '' ? null : trim($response->text);
            $finish = $response->finishReason;
            $error = match (true) {
                $text !== null => null,
                $response->finishReason === FinishReason::Length => sprintf(t('media.models.cut'), $room),
                default => t('media.models.empty'),
            };
        } catch (CancelledException $e) {
            throw $e;
        } catch (LlmException $e) {
            $error = $e->status === null ? $e->getMessage() : sprintf('HTTP %d: %s', $e->status, mb_substr($e->getMessage(), 0, 300));
        } catch (Throwable $e) {
            $error = t('media.models.no_answer') . (new \ReflectionClass($e))->getShortName();
        }
        $this->record($ref, $purpose, ['usage' => ['prompt_tokens' => $usage->promptTokens(), 'completion_tokens' => $usage->outputTokens, 'cache_read_tokens' => $usage->cacheReadTokens, 'cache_write_tokens' => $usage->cacheWriteTokens, 'reasoning_tokens' => $usage->reasoningTokens, 'cost' => $usage->costUsd]], $error, $call, (int) round((microtime(true) - $started) * 1000.0), $finish->value);
        if ($error !== null) {
            $this->logger->notice('Media model did not answer', ['model' => $ref, 'purpose' => $purpose, 'error' => mb_substr($error, 0, 200)]);
        }
        // a cut answer is not asked again: it would be cut again, the agent asks about a part of the picture
        return new MediaAnswer($text, $error, $ref, cut: $text !== null && $finish === FinishReason::Length, outputTokens: $usage->outputTokens);
    }

    /**
     * @param non-empty-string $purpose
     * @param Closure(array<array-key, mixed>): ?string $read
     */
    private function send(Request $request, ?string $key, string $ref, string $purpose, MediaCall $call, Closure $read): MediaAnswer {
        if ($key !== null) {
            $request->setHeader('authorization', 'Bearer ' . $key);
        }
        $request->setTransferTimeout(180);
        $request->setInactivityTimeout(120);
        $started = microtime(true);
        $error = null;
        $text = null;
        $data = [];
        try {
            $response = $this->clientFor((string) $request->getUri())->request($request, $call->cancellation);
            $raw = $response->getBody()->buffer($call->cancellation, self::RESPONSE_MAX);
            /** @var mixed $decoded */
            $decoded = json_decode($raw, true, 64);
            $data = is_array($decoded) ? $decoded : [];
            if ($response->getStatus() !== 200) {
                /** @var mixed $message */
                $message = self::dig($data, 'error', 'message') ?? self::dig($data, 'error') ?? mb_substr($raw, 0, 200);
                $error = sprintf('HTTP %d: %s', $response->getStatus(), is_string($message) ? mb_substr($message, 0, 300) : '');
            } else {
                $text = $read($data);
                $text = $text === null || trim($text) === '' ? null : trim($text);
                $error = $text === null ? t('media.models.empty') : null;
            }
        } catch (CancelledException $e) {
            throw $e;
        } catch (Throwable $e) {
            $error = t('media.models.no_answer') . (new \ReflectionClass($e))->getShortName();
        }
        $this->record($ref, $purpose, $data, $error, $call, (int) round((microtime(true) - $started) * 1000.0));
        if ($error !== null) {
            $this->logger->notice('Media model failed', ['model' => $ref, 'purpose' => $purpose, 'error' => mb_substr($error, 0, 200)]);
        }
        return new MediaAnswer($text, $error, $ref);
    }

    /**
     * The client of a provider other than OpenRouter, OpenAI and the owner's endpoints, with the model id; null — the
     * reference is not one of theirs.
     *
     * @return array{LlmClient, string}|null
     */
    private function ownClient(string $ref): ?array {
        if (str_starts_with($ref, 'custom:') || !str_contains($ref, ':')) {
            return null;
        }
        $parsed = ModelRef::parse($ref);
        if (in_array($parsed->provider, [ModelRef::OPENROUTER, ModelRef::OPENAI], true)) {
            return null;
        }
        $client = $this->clients[$parsed->provider] ?? null;
        return $client === null ? null : [$client, $parsed->model];
    }

    /**
     * Where a reference goes: [base URL, model id, key]; a string — why it cannot be called.
     *
     * @return array{string, string, ?string}|string
     */
    private function target(string $ref): array|string {
        // spec: brief/internet.md#сервис-whisper-без-настройки — whisper:<model>, nemotron:<model> is the model of the
        //      module at its address
        foreach (array_keys(MediaSettings::MODULES) as $module) {
            if (str_starts_with($ref, $module . ':')) {
                $ref = 'custom:' . $module . '/' . substr($ref, strlen($module) + 1);
            }
        }
        if (str_starts_with($ref, 'custom:')) {
            [$name, $model] = explode('/', substr($ref, 7), 2) + [1 => ''];
            $base = $this->settings->endpoints[$name] ?? null;
            return $base === null ? sprintf(t('media.models.no_endpoint'), $name) : [$base, $model, ($this->endpointKey)($name)];
        }
        if (str_starts_with($ref, 'openai:')) {
            return $this->openAiKey === null ? sprintf(t('media.models.no_key'), 'OPENAI_API_KEY') : [self::OPENAI, substr($ref, 7), $this->openAiKey];
        }
        $model = str_starts_with($ref, 'openrouter:') ? substr($ref, 11) : $ref;
        return $this->openRouterKey === null ? sprintf(t('media.models.no_key'), 'OPENROUTER_API_KEY') : [self::OPENROUTER, $model, $this->openRouterKey];
    }

    /**
     * The client for an address: the direct one for a host inside the host's network — a name without a dot (a compose
     * service), localhost, a loopback or private address — and the models' client (its route) for the rest.
     *
     * spec: brief/internet.md#модели-вложений — an own endpoint, such as the whisper module
     */
    private function clientFor(string $url): HttpClient {
        if ($this->localHttp === null) {
            return $this->http;
        }
        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));
        if ($host === '') {
            return $this->http;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $public = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
            return $public ? $this->http : $this->localHttp;
        }
        return !str_contains($host, '.') || $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.internal')
            ? $this->localHttp
            : $this->http;
    }

    /** A value deep in decoded JSON; null — not there. */
    private static function dig(mixed $data, string|int ...$path): mixed {
        foreach ($path as $key) {
            if (!is_array($data) || !array_key_exists($key, $data)) {
                return null;
            }
            /** @var mixed $data */
            $data = $data[$key];
        }
        return $data;
    }

    /**
     * @param non-empty-string $purpose
     * @param array<array-key, mixed> $data
     */
    private function record(string $ref, string $purpose, array $data, ?string $error, MediaCall $call, int $durationMs, string $finish = 'stop'): void {
        /** @var mixed $usage */
        $usage = $data['usage'] ?? [];
        $usage = is_array($usage) ? $usage : [];
        $int = static fn(mixed $v): int => is_int($v) ? max(0, $v) : 0;
        /** @var mixed $cost */
        $cost = $usage['cost'] ?? null;
        // spec: brief/operations.md#расход-что-знает-агент — no price in the answer: nothing at a provider paid ahead or
        //       free with limits (the pictures of NVIDIA), the prices of the catalog at the others, unknown otherwise
        if ($cost === null) {
            $read = $int($usage['cache_read_tokens'] ?? 0);
            $written = $int($usage['cache_write_tokens'] ?? 0);
            $cost = $this->cost->of($ref, new Usage(max(0, $int($usage['prompt_tokens'] ?? $usage['input_tokens'] ?? 0) - $read - $written), $int($usage['completion_tokens'] ?? $usage['output_tokens'] ?? 0), $read, $written));
        }
        /** @var mixed $remote */
        $remote = $usage['remote'] ?? null;
        $remote = is_float($remote) ? $remote : null;
        if ($call->spent !== null && $error === null) {
            $own = is_int($cost) || is_float($cost) ? (float) $cost : null;
            ($call->spent)($remote === null ? $own : ($own ?? 0.0) + $remote, $int($usage['prompt_tokens'] ?? $usage['input_tokens'] ?? 0), $int($usage['completion_tokens'] ?? $usage['output_tokens'] ?? 0));
        }
        try {
            $this->calls->record(new LlmCall(
                $call->conversationId,
                $purpose,
                $ref,
                $error === null ? $finish : null,
                $error === null ? null : 'media',
                $int($usage['prompt_tokens'] ?? $usage['input_tokens'] ?? 0),
                $int($usage['completion_tokens'] ?? $usage['output_tokens'] ?? 0),
                0,
                0,
                $int($usage['reasoning_tokens'] ?? 0),
                is_int($cost) || is_float($cost) ? (float) $cost : null,
                max(0, $durationMs),
                $call->runId,
                $remote,
            ));
            $spent = $int($usage['prompt_tokens'] ?? $usage['input_tokens'] ?? 0) + $int($usage['completion_tokens'] ?? $usage['output_tokens'] ?? 0);
            if ($call->runId !== null && $spent > 0) {
                $this->runs?->settleAuxiliary($call->runId, 0, $spent);
            }
        } catch (Throwable $e) {
            $this->logger->warning('Media call was not recorded', ['error' => $e::class]);
        }
    }
}
