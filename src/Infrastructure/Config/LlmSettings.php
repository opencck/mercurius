<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Config;

use InvalidArgumentException;
use Mercurius\Llm\Anthropic\AnthropicClient;
use Mercurius\Llm\Compatible\Presets;
use Mercurius\Llm\Gemini\VertexClient;
use Mercurius\Llm\Moonshot\MoonshotClient;
use OpenCCK\Domain\Agent\ModelRef;
use OpenCCK\Domain\Agent\ProviderProfile;

use SensitiveParameter;

/**
 * Model provider settings: the key of each provider of {@see ProviderProfile}, the route, the default models. The route is VLESS when VLESS_URI is set, direct otherwise.
 *
 * spec: brief/decisions.md#продукт-и-архитектура — route to the model through VLESS_URI
 */
final class LlmSettings {
    private const EFFORTS = ['none', 'minimal', 'low', 'medium', 'high', 'xhigh', 'max'];

    /** us-east-1 serves every Claude model of Bedrock. */
    private const BEDROCK_REGION = 'us-east-1';

    /** @var array<string, string> provider => key, only the providers with a key, in the order of the profiles */
    private readonly array $keys;
    private readonly ?string $routeUri;

    /**
     * @param non-empty-string $model
     * @param 'none'|'minimal'|'low'|'medium'|'high'|'xhigh'|'max' $reasoningEffort
     * @param positive-int|null $maxTokens null — not set: a share of the model's own most
     * @param positive-int $historyLimit
     * @param positive-int $contextWindow tokens of the model's window; the model catalog will replace it
     * @param non-empty-string $cheapModel model of auxiliary calls (compaction); the model roles will replace it
     * @param array<string, string> $keys provider => key
     * @param array<string, string> $baseUrls provider => its address, for the providers of the Hermes list that have a key
     */
    private function __construct(
        #[SensitiveParameter] array $keys,
        #[SensitiveParameter] ?string $routeUri,
        public readonly string $model,
        public readonly string $reasoningEffort,
        public readonly ?int $maxTokens,
        public readonly int $historyLimit,
        public readonly int $contextWindow,
        public readonly string $cheapModel,
        /** AWS region of the Bedrock endpoint, checked to be a region name. */
        public readonly string $bedrockRegion = self::BEDROCK_REGION,
        /** Google Cloud project of Vertex; empty — the project of the service account. */
        public readonly string $vertexProject = '',
        /** Region of the Vertex endpoint, checked to be `global` or a region name. */
        public readonly string $vertexRegion = VertexClient::DEFAULT_REGION,
        /** Address of the Kimi Platform: one of its two. */
        public readonly string $moonshotBaseUrl = MoonshotClient::PLATFORM_URLS[0],
        /** Address of the Kimi Code subscription: one of its two, outside China by default. */
        public readonly string $kimiCodeBaseUrl = MoonshotClient::KIMI_CODE_URLS[0],
        public readonly array $baseUrls = [],
        /** The owner's own addresses of models. */
        public readonly OwnProviders $own = new OwnProviders([]),
        /** the history of a conversation begins at a pinned message instead of the last $historyLimit (spec: brief/agent-loop.md#начало-истории) */
        public readonly bool $historyPinned = false,
        /** the prompt and the tools are measured as a segment (spec: brief/agent-loop.md#постоянная-часть-отрезком) */
        public readonly bool $fixedSegment = false,
    ) {
        $this->keys = $keys;
        $this->routeUri = $routeUri;
    }

    /**
     * @param array<array-key, mixed> $env
     * @throws ConfigException
     */
    public static function fromEnv(array $env): self {
        // spec: brief/models.md#провайдеры-моделей-openrouter-и-openai — any key is enough, one of them is needed
        $keys = [];
        foreach (ProviderProfile::all() as $name => $profile) {
            $key = Env::raw($env, $profile->keyEnv);
            if ($key !== null) {
                $keys[$name] = $key;
            }
        }
        $providers = array_keys($keys);
        // spec: brief/models.md#свой-адрес-владельца-агента — the owner's own addresses are providers too: a local model alone is
        // enough to start
        $own = OwnProviders::fromEnv($env);
        if ($providers === [] && $own->names() === []) {
            $names = array_values(array_unique(array_map(static fn(ProviderProfile $p): string => $p->keyEnv, ProviderProfile::all())));
            throw ConfigException::invalid($names[0], sprintf('set one of %s: the agent needs at least one model provider', implode(', ', $names)));
        }
        // The region becomes a host name: only a region name may go there.
        $region = Env::raw($env, 'BEDROCK_REGION') ?? self::BEDROCK_REGION;
        if (preg_match('/^[a-z]{2}(-[a-z]+)+-\d{1,2}$/', $region) !== 1) {
            throw ConfigException::invalid('BEDROCK_REGION', 'an AWS region like us-east-1');
        }
        // spec: brief/models.md#провайдеры-gemini-и-vertex — the project and the region become parts of an address
        $vertexRegion = Env::raw($env, 'VERTEX_REGION') ?? VertexClient::DEFAULT_REGION;
        if (preg_match(VertexClient::REGION_PATTERN, $vertexRegion) !== 1) {
            throw ConfigException::invalid('VERTEX_REGION', 'global or a Google Cloud region like us-central1');
        }
        $vertexProject = Env::raw($env, 'VERTEX_PROJECT_ID') ?? '';
        if ($vertexProject !== '' && preg_match(VertexClient::PROJECT_PATTERN, $vertexProject) !== 1) {
            throw ConfigException::invalid('VERTEX_PROJECT_ID', 'a Google Cloud project id like my-project-123');
        }
        if (isset($keys[ModelRef::VERTEX])) {
            $problem = self::vertexProblem($keys[ModelRef::VERTEX], $vertexProject);
            if ($problem !== null) {
                throw ConfigException::invalid('VERTEX_CREDENTIALS', $problem);
            }
        }
        // spec: brief/models.md#провайдеры-kimi-платформа-и-подписка — the key goes only to an address of Kimi itself
        $moonshotBaseUrl = self::knownAddress($env, 'MOONSHOT_BASE_URL', MoonshotClient::PLATFORM_URLS);
        $kimiCodeBaseUrl = self::knownAddress($env, 'KIMI_CODE_BASE_URL', MoonshotClient::KIMI_CODE_URLS);
        // spec: brief/models.md#провайдеры-по-списку-hermes — the address of each provider is one it knows
        $baseUrls = [];
        foreach (Presets::all() as $name => $preset) {
            if ($preset->baseUrlEnv !== null && isset($keys[$name])) {
                $value = Env::raw($env, $preset->baseUrlEnv);
                try {
                    $baseUrls[$name] = $preset->address($value);
                } catch (\InvalidArgumentException) {
                    throw ConfigException::invalid($preset->baseUrlEnv, implode(' or ', $preset->urls) . ($preset->hostPattern === null ? '' : ', or the address of a workspace'));
                }
            }
        }
        $baseUrls[ModelRef::MINIMAX] = self::knownAddress($env, 'MINIMAX_BASE_URL', AnthropicClient::MINIMAX_URLS);
        // the first provider that has models of its own gives the default; one of the Hermes list has none
        $first = null;
        foreach ($providers as $name) {
            if (ProviderProfile::all()[$name]->hasDefaults()) {
                $first = ProviderProfile::all()[$name];
                break;
            }
        }
        // spec: brief/models.md#запасные-модели — without LLM_MODEL the starting model is the first fallback one
        $default = self::firstFallback($env, [...$providers, ...$own->names()]) ?? ($first === null ? '' : self::bare($first->model));
        if ($default === '') {
            $default = $first->model ?? Env::raw($env, 'LLM_MODEL') ?? '';
        }
        if ($default === '') {
            $name = $providers[0] ?? $own->names()[0] ?? 'the provider';
            throw ConfigException::invalid('LLM_MODEL', sprintf('a model of %s, like %s:<model>: this provider has no default model', $name, $name));
        }
        $model = self::model($env, 'LLM_MODEL', $default, [...$providers, ...$own->names()]);
        $window = Env::positiveInt($env, 'LLM_CONTEXT_WINDOW', 131_072, 10_000_000);
        if ($window < 4096) {
            throw ConfigException::invalid('LLM_CONTEXT_WINDOW', 'at least 4096 tokens');
        }

        // spec: brief/models.md#усилие-мышления — the effort of a role is read live at every request; here it is only
        //       checked, so that a wrong value is refused when the owner sets it
        foreach (['LLM_CHEAP_REASONING_EFFORT', 'LLM_MAIN_REASONING_EFFORT', 'LLM_STRONG_REASONING_EFFORT'] as $name) {
            if (Env::raw($env, $name) !== null) {
                Env::oneOf($env, $name, self::EFFORTS, 'low');
            }
        }
        return new self(
            keys: $keys,
            routeUri: Env::raw($env, 'VLESS_URI'),
            model: $model,
            reasoningEffort: self::effort(Env::oneOf($env, 'LLM_REASONING_EFFORT', self::EFFORTS, 'medium')),
            // spec: brief/agent-loop.md#обрыв-ответа-по-пределу — empty or 0: a share of the model's own most
            maxTokens: Env::raw($env, 'LLM_MAX_TOKENS') === '0' || Env::raw($env, 'LLM_MAX_TOKENS') === null ? null : Env::positiveInt($env, 'LLM_MAX_TOKENS', 1, 1_000_000),
            historyLimit: Env::positiveInt($env, 'LLM_HISTORY_LIMIT', 40, 1000),
            contextWindow: $window,
            // spec: brief/models.md#пустая-категория-и-модели-по-умолчанию — no model of its own by default: the starting model serves
            cheapModel: self::model($env, 'LLM_CHEAP_MODEL', $model, [...$providers, ...$own->names()]),
            bedrockRegion: $region,
            vertexProject: $vertexProject,
            vertexRegion: $vertexRegion,
            moonshotBaseUrl: $moonshotBaseUrl,
            kimiCodeBaseUrl: $kimiCodeBaseUrl,
            baseUrls: $baseUrls,
            own: $own,
            historyPinned: Env::oneOf($env, 'LLM_HISTORY_PINNED', ['on', 'off'], 'off') === 'on',
            fixedSegment: Env::oneOf($env, 'LLM_FIXED_SEGMENT', ['on', 'off'], 'off') === 'on',
        );
    }

    /**
     * @param array<array-key, mixed> $env
     * @param list<string> $known
     * @throws ConfigException
     */
    private static function knownAddress(array $env, string $name, array $known): string {
        $value = Env::raw($env, $name);
        if ($value === null) {
            return $known[0];
        }
        try {
            return MoonshotClient::address($value, $known);
        } catch (\InvalidArgumentException) {
            throw ConfigException::invalid($name, implode(' or ', $known));
        }
    }

    /**
     * What is wrong with the JSON of a service account, in words that never repeat it; null when it can sign.
     */
    private static function vertexProblem(#[SensitiveParameter] string $json, string $project): ?string {
        $data = json_decode($json, true, 8);
        if (!is_array($data) || ($data['type'] ?? null) !== 'service_account') {
            return 'the JSON key file of a Google Cloud service account, in one line (type "service_account")';
        }
        $email = $data['client_email'] ?? null;
        $pem = $data['private_key'] ?? null;
        if (!is_string($email) || $email === '' || !is_string($pem) || $pem === '') {
            return 'a service account key with client_email and private_key';
        }
        $key = openssl_pkey_get_private($pem);
        // the queue of OpenSSL errors may quote the key: it is dropped unread
        while (openssl_error_string() !== false) {
        }
        if ($key === false) {
            return 'a service account key whose private_key is a readable private key (keep the \\n of the file as they are)';
        }
        /** @var mixed $own */
        $own = $data['project_id'] ?? null;
        if ($project === '' && (!is_string($own) || preg_match(VertexClient::PROJECT_PATTERN, $own) !== 1)) {
            return 'a service account key with project_id, or VERTEX_PROJECT_ID set';
        }
        return null;
    }

    /**
     * @param array<array-key, mixed> $env
     * @param non-empty-string $default
     * @param list<string> $providers the providers with a key
     * @return non-empty-string
     * @throws ConfigException
     */
    private static function model(array $env, string $name, string $default, array $providers): string {
        $model = Env::raw($env, $name) ?? $default;
        try {
            $ref = ModelRef::parse($model);
        } catch (InvalidArgumentException) {
            throw ConfigException::invalid($name, 'a model like author/slug (OpenRouter) or provider:id');
        }
        if ($ref->provider === ModelRef::OPENROUTER && preg_match('#^[a-z0-9._-]+/[a-z0-9._:-]+$#i', $ref->model) !== 1) {
            throw ConfigException::invalid($name, 'an OpenRouter model id like author/slug, or provider:id such as openai:gpt-6-luna');
        }
        // spec: brief/network.md#принимающая-сторона — a model of a peer may be the starting one: the peer is
        //       known from the base at start, and while it is not reachable the choice goes on along the category
        if (str_starts_with($ref->provider, \OpenCCK\App\Peer\Models\PeerModelProviders::PREFIX)) {
            if (!MediaSettings::peerRef($model)) {
                throw ConfigException::invalid($name, 'a model of a peer like peer-<name>:<model>');
            }
            return $model;
        }
        if (!in_array($ref->provider, $providers, true)) {
            throw ConfigException::invalid($name, sprintf('a model of a provider with a key (%s), not %s', implode(', ', $providers), $ref->provider));
        }
        return $model;
    }

    /**
     * OpenRouter's defaults stay bare ids, as they were stored before providers had prefixes.
     *
     * @param non-empty-string $model
     * @return non-empty-string
     */
    /**
     * The first fallback model a provider with a key serves; null — none.
     *
     * @param array<array-key, mixed> $env
     * @param list<string> $providers
     * @return ?non-empty-string
     */
    private static function firstFallback(array $env, array $providers): ?string {
        foreach (explode(',', Env::raw($env, 'LLM_FALLBACK_MODELS') ?? '') as $name) {
            try {
                $ref = ModelRef::parse(trim($name));
            } catch (InvalidArgumentException) {
                continue;
            }
            $model = (string) $ref;
            if ($model !== '' && in_array($ref->provider, $providers, true)) {
                return $model;
            }
        }
        return null;
    }

    private static function bare(string $model): string {
        $prefix = ModelRef::OPENROUTER . ':';
        $id = str_starts_with($model, $prefix) ? substr($model, strlen($prefix)) : $model;
        return $id === '' ? $model : $id;
    }

    /** @return 'none'|'minimal'|'low'|'medium'|'high'|'xhigh'|'max' */
    private static function effort(string $value): string {
        return match ($value) {
            'none' => 'none',
            'minimal' => 'minimal',
            'low' => 'low',
            'medium' => 'medium',
            'high' => 'high',
            'xhigh' => 'xhigh',
            default => 'max',
        };
    }

    /** The key of a provider, null when it has none. */
    public function key(string $provider): ?string {
        return $this->keys[$provider] ?? null;
    }

    public function openRouterKey(): ?string {
        return $this->key(ModelRef::OPENROUTER);
    }

    public function openAiKey(): ?string {
        return $this->key(ModelRef::OPENAI);
    }

    public function anthropicKey(): ?string {
        return $this->key(ModelRef::ANTHROPIC);
    }

    /** Bedrock API key (a bearer token), AWS_BEARER_TOKEN_BEDROCK. */
    public function bedrockKey(): ?string {
        return $this->key(ModelRef::BEDROCK);
    }

    public function geminiKey(): ?string {
        return $this->key(ModelRef::GEMINI);
    }

    /** @return list<string> providers with a key, in the order of the profiles: OpenRouter first */
    public function providers(): array {
        return array_keys($this->keys);
    }

    /** Outbound route for model requests; null means direct. */
    public function routeUri(): ?string {
        return $this->routeUri;
    }

    /** @return array<string, int|string|null> */
    public function __debugInfo(): array {
        return [
            'keys' => implode(', ', array_keys($this->keys)),
            'bedrockRegion' => $this->bedrockRegion,
            'vertexProject' => $this->vertexProject,
            'vertexRegion' => $this->vertexRegion,
            'moonshotBaseUrl' => $this->moonshotBaseUrl,
            'kimiCodeBaseUrl' => $this->kimiCodeBaseUrl,
            'baseUrls' => implode(', ', $this->baseUrls),
            'route' => $this->routeUri === null ? 'direct' : 'vless',
            'model' => $this->model,
            'reasoningEffort' => $this->reasoningEffort,
            'maxTokens' => $this->maxTokens,
            'historyLimit' => $this->historyLimit,
            'historyPinned' => $this->historyPinned ? 'on' : 'off',
            'fixedSegment' => $this->fixedSegment ? 'on' : 'off',
            'contextWindow' => $this->contextWindow,
            'cheapModel' => $this->cheapModel,
        ];
    }
}
