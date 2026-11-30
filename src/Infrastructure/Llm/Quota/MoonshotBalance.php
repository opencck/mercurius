<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Llm\Quota;

use Amp\Cancellation;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\Request;
use SensitiveParameter;

use function Mercurius\I18n\t;

/**
 * The balance of the Kimi Platform account: what the key may still spend, in dollars.
 *
 * spec: brief/models.md#остатки-подписок-и-ключей
 * ref: docs/kimi-platform-balance.md:L22-L61 (fetched 2026-11-28) — GET /v1/users/me/balance, data.available_balance
 */
final class MoonshotBalance {
    public function __construct(
        private readonly HttpClient $http,
        #[SensitiveParameter]
        private readonly string $key,
        private readonly string $base,
    ) {}

    /** @return list<string> */
    public function lines(Cancellation $cancellation): array {
        $request = new Request(rtrim($this->base, '/') . '/users/me/balance');
        $request->setHeader('authorization', 'Bearer ' . $this->key);
        $request->setBodySizeLimit(64 * 1024);
        $response = $this->http->request($request, $cancellation);
        $body = $response->getBody()->buffer($cancellation);
        if ($response->getStatus() >= 400) {
            throw new \RuntimeException(sprintf('HTTP %d', $response->getStatus()));
        }
        return [sprintf(t('quota.balance'), Json::number(Json::data($body), 'available_balance'))];
    }
}
