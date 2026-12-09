<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Llm\Kilo;

use Amp\Cancellation;
use Amp\Http\Client\HttpClient;
use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\ChatResponse;
use Mercurius\Llm\Compatible\CompatibleClient;
use Mercurius\Llm\Compatible\Preset;
use Mercurius\Llm\Compatible\Presets;
use Mercurius\Llm\LlmClient;
use Mercurius\Llm\ModelCatalog\CompatibleCatalog;
use Mercurius\Llm\ModelCatalog\ModelInfo;
use Mercurius\Llm\ModelCatalog\OpenRouterCatalog;
use Mercurius\Llm\StreamEvent;

/**
 * The gateway of Kilo Code with the token of the owner's sign-in: the same preset as by a key (the address and the
 * body of Hermes), the token is read at each request, so a new sign-in works at once.
 *
 * spec: brief/models.md#вход-в-kilo-code
 */
final class KiloClient implements LlmClient {
    public function __construct(
        private readonly HttpClient $http,
        private readonly KiloSubscription $account,
        private readonly string $version,
    ) {}

    public function complete(ChatRequest $request, ?Cancellation $cancellation = null): ChatResponse {
        return $this->client()->complete($request, $cancellation);
    }

    /** @return \Generator<int, StreamEvent, mixed, void> */
    public function stream(ChatRequest $request, ?Cancellation $cancellation = null): \Generator {
        yield from $this->client()->stream($request, $cancellation);
    }

    /** @return list<ModelInfo> the models of the gateway, described by the catalog of OpenRouter */
    public function models(): array {
        return (new CompatibleCatalog($this->http, self::preset(), $this->account->token(), $this->version, new OpenRouterCatalog($this->http)))->fetch();
    }

    private function client(): LlmClient {
        return new CompatibleClient($this->http, self::preset(), $this->account->token(), $this->version);
    }

    private static function preset(): Preset {
        return Presets::of('kilocode') ?? throw new \LogicException('No preset of Kilo Code');
    }
}
