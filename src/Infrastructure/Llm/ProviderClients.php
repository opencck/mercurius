<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Llm;

use Amp\Http\Client\HttpClient;
use Closure;
use Mercurius\Llm\Anthropic\AnthropicClient;
use Mercurius\Llm\Compatible\CompatibleClient;
use Mercurius\Llm\Compatible\Preset;
use Mercurius\Llm\Compatible\Presets;
use Mercurius\Llm\Gemini\GeminiClient;
use Mercurius\Llm\Gemini\VertexAccount;
use Mercurius\Llm\Gemini\VertexClient;
use Mercurius\Llm\LlmClient;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\ModelCatalog\AnthropicCatalog;
use Mercurius\Llm\ModelCatalog\BedrockCatalog;
use Mercurius\Llm\ModelCatalog\CompatibleCatalog;
use Mercurius\Llm\ModelCatalog\GeminiCatalog;
use Mercurius\Llm\ModelCatalog\KimiCodeCatalog;
use Mercurius\Llm\ModelCatalog\ModelInfo;
use Mercurius\Llm\ModelCatalog\MoonshotCatalog;
use Mercurius\Llm\Moonshot\MoonshotClient;
use Mercurius\Llm\ModelCatalog\OpenAICatalog;
use Mercurius\Llm\ModelCatalog\OpenRouterCatalog;
use Mercurius\Llm\ModelCatalog\VertexCatalog;
use Mercurius\Llm\OpenAI\ResponsesClient;
use Mercurius\Llm\OpenRouter\OpenRouterClient;
use Mercurius\Llm\RetryingClient;
use OpenCCK\Domain\Agent\ModelRef;
use OpenCCK\Domain\Agent\ProviderProfile;
use OpenCCK\Infrastructure\Config\LlmSettings;

/**
 * One client and one catalog per provider with a key, built from its profile; the model's prefix picks the client.
 * The catalogs of the direct APIs that list ids only are described by the public OpenRouter catalog.
 *
 * spec: brief/models.md#провайдеры-моделей-openrouter-и-openai
 */
final class ProviderClients {
    /**
     * @param array<string, LlmClient> $clients provider => client, with retries
     * @param array<string, Closure(): list<ModelInfo>> $catalogs provider => loader of its models
     * @param array<string, Closure(): list<string>> $toolReliable provider => the ids of the models that call tools well
     */
    private function __construct(
        public readonly array $clients,
        public readonly array $catalogs,
        public readonly array $toolReliable,
    ) {}

    /**
     * @param (Closure(LlmException, int, float): void)|null $onRetry
     * @param string $version of the agent: Kimi is told which client calls it
     * @param ?HttpClient $direct a client without the route of the models: an own address inside the network (the
     *                            module llama) is not seen through VLESS
     */
    public static function build(LlmSettings $settings, HttpClient $http, ?string $appUrl, ?Closure $onRetry = null, string $version = 'dev', ?HttpClient $direct = null): self {
        $clients = [];
        $catalogs = [];
        $toolReliable = [];
        $reference = new OpenRouterCatalog($http);
        foreach (array_keys(ProviderProfile::all()) as $name) {
            $key = $settings->key($name);
            if ($key === null) {
                continue;
            }
            [$client, $catalog] = match ($name) {
                ModelRef::OPENROUTER => [
                    new OpenRouterClient($http, $key, appName: 'Mercurius', appUrl: $appUrl),
                    // spec: brief/models.md#что-выдаёт-модель — the models of speech, pictures and video stand in the
                    // catalog too, with what they output: the agent finds them for their categories
                    static fn(?\Amp\Cancellation $c = null): array => (new OpenRouterCatalog($http, $key))->fetch($c, everyOutput: true),
                ],
                // spec: brief/models.md#имена-провайдеров — the OpenAI key speaks the Responses API, as in Hermes: every
                // text model, the codex ones, and the tools of the models that always reason
                ModelRef::OPENAI => [new ResponsesClient($http, $key), (new OpenAICatalog($http, $key, $reference, responses: true))->fetch(...)],
                // spec: brief/models.md#провайдеры-по-списку-hermes
                ModelRef::XAI => [ResponsesClient::xai($http, $key, $version), (new CompatibleCatalog($http, self::listed(ModelRef::XAI, 'XAI_API_KEY', [ResponsesClient::XAI_URL], '/models', [], 'x-ai'), $key, $version, $reference))->fetch(...)],
                ModelRef::MINIMAX => [
                    AnthropicClient::compatible($http, $key, $version, 'MiniMax', AnthropicClient::MINIMAX_URLS, $settings->baseUrls[ModelRef::MINIMAX] ?? null, bearer: true),
                    (new CompatibleCatalog($http, self::listed(ModelRef::MINIMAX, 'MINIMAX_API_KEY', AnthropicClient::MINIMAX_URLS, null, AnthropicClient::MINIMAX_MODELS, 'minimax'), $key, $version, $reference))->fetch(...),
                ],
                ModelRef::TENCENT_TOKENPLAN => [
                    AnthropicClient::compatible($http, $key, $version, 'Tencent TokenPlan', AnthropicClient::TOKENPLAN_URLS),
                    (new CompatibleCatalog($http, self::listed(ModelRef::TENCENT_TOKENPLAN, 'TOKENPLAN_API_KEY', AnthropicClient::TOKENPLAN_URLS, null, AnthropicClient::TOKENPLAN_MODELS, 'tencent'), $key, $version, $reference))->fetch(...),
                ],
                ModelRef::ANTHROPIC => [new AnthropicClient($http, $key), (new AnthropicCatalog($http, $key, $reference))->fetch(...)],
                ModelRef::BEDROCK => [AnthropicClient::bedrock($http, $key, $settings->bedrockRegion), (new BedrockCatalog($reference))->fetch(...)],
                // spec: brief/models.md#провайдеры-gemini-и-vertex
                ModelRef::GEMINI => [new GeminiClient($http, $key), (new GeminiCatalog($http, $key, $reference))->fetch(...)],
                // the token of the service account is exchanged over the same route as the model requests
                ModelRef::VERTEX => [
                    new VertexClient($http, VertexAccount::fromJson($http, $key), $settings->vertexProject, $settings->vertexRegion),
                    (new VertexCatalog($reference))->fetch(...),
                ],
                // spec: brief/models.md#провайдеры-kimi-платформа-и-подписка — the platform by the token, the subscription by a key of its console
                ModelRef::MOONSHOT => [
                    MoonshotClient::platform($http, $key, $version, $settings->moonshotBaseUrl),
                    (new MoonshotCatalog($http, $key, $version, $reference, $settings->moonshotBaseUrl))->fetch(...),
                ],
                ModelRef::KIMI => [
                    MoonshotClient::kimiCode($http, $key, $version, $settings->kimiCodeBaseUrl),
                    (new KimiCodeCatalog($http, $key, $version, $settings->kimiCodeBaseUrl))->fetch(...),
                ],
                default => self::compatible($name, $http, $key, $version, $settings, $reference),
            };
            $clients[$name] = new RetryingClient($client, onRetry: $onRetry);
            $catalogs[$name] = $catalog;
            if ($name === ModelRef::OPENROUTER) {
                // spec: brief/models.md#надёжность-инструментов-и-решения-о-модели — a model must pass 90% of its tool calls by the catalog to get a part with tools
                $toolReliable[$name] = static fn(): array => (new OpenRouterCatalog($http, $key))->toolReliable(0.9);
            }
        }
        // spec: brief/models.md#свой-адрес-владельца-агента — the owner's own addresses, by their protocol
        foreach ($settings->own->entries as $own) {
            [$client, $catalog] = self::own($own, $own['local'] ? ($direct ?? $http) : $http, $version, $reference);
            $clients[$own['name']] = new RetryingClient($client, onRetry: $onRetry);
            $catalogs[$own['name']] = $catalog;
        }
        return new self($clients, $catalogs, $toolReliable);
    }

    /**
     * A client and a catalog of an own address. A local server needs no key: a stand-in goes, as Hermes sends for LM
     * Studio.
     *
     * ref: references/hermes-agent/hermes_cli/auth_constants.py@e96221fa:L114 — the stand-in key of a local server
     *
     * @param array{name: non-empty-string, url: non-empty-string, protocol: 'chat'|'responses'|'messages', key: string, local: bool} $own
     * @return array{LlmClient, Closure(): list<ModelInfo>}
     */
    private static function own(array $own, HttpClient $http, string $version, OpenRouterCatalog $reference): array {
        $key = $own['key'] !== '' ? $own['key'] : 'not-needed';
        $preset = new Preset($own['name'], 'LLM_OWN_PROVIDER_KEYS', [$own['url']]);
        $client = match ($own['protocol']) {
            'responses' => new ResponsesClient($http, $key, $own['url'], name: $own['name'], headers: \Mercurius\Llm\ClientIdentity::headers($version)),
            'messages' => AnthropicClient::compatible($http, $key, $version, $own['name'], [$own['url']]),
            default => new CompatibleClient($http, $preset, $key, $version),
        };
        return [$client, (new CompatibleCatalog($http, $preset, $key, $version, $reference))->fetch(...)];
    }

    /**
     * A provider of the Hermes list that speaks OpenAI-compatible Chat Completions: its preset gives the address, the
     * body and the list of models.
     *
     * @return array{LlmClient, Closure(): list<ModelInfo>}
     */
    private static function compatible(string $name, HttpClient $http, string $key, string $version, LlmSettings $settings, OpenRouterCatalog $reference): array {
        $preset = Presets::of($name) ?? throw new \LogicException('No client for the provider profile ' . $name);
        $baseUrl = $settings->baseUrls[$name] ?? null;
        return [
            new CompatibleClient($http, $preset, $key, $version, $baseUrl),
            (new CompatibleCatalog($http, $preset, $key, $version, $reference, $baseUrl))->fetch(...),
        ];
    }

    /**
     * A description of the list of models of a provider that is not a compatible one (xAI, the Messages API): the
     * catalog reads it the same way.
     *
     * @param non-empty-string $name
     * @param non-empty-string $keyEnv
     * @param list<non-empty-string> $urls
     * @param ?non-empty-string $path
     * @param list<non-empty-string> $static
     * @param non-empty-string $author
     */
    private static function listed(string $name, string $keyEnv, array $urls, ?string $path, array $static, string $author): Preset {
        return new Preset($name, $keyEnv, $urls, modelsPath: $path, staticModels: $static, referenceAuthor: $author);
    }
}
