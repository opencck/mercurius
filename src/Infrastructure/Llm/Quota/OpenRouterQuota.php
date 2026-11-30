<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Llm\Quota;

use Amp\Cancellation;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\Request;
use SensitiveParameter;

use function Mercurius\I18n\t;

/**
 * What is left on the OpenRouter key: the balance of the account (credits less usage) and the limit of the key, if it
 * has one.
 *
 * spec: brief/models.md#остатки-подписок-и-ключей
 * ref: references/hermes-agent/agent/account_usage.py@e96221f:L531-L565 (_fetch_openrouter_account_usage) — GET
 *      /credits and /key; here /key comes first and /credits is optional: OpenRouter gives it to a management key only.
 *      The usage of the key by day, week and month is not shown
 */
final class OpenRouterQuota {
    public function __construct(
        private readonly HttpClient $http,
        #[SensitiveParameter]
        private readonly string $key,
        private readonly string $base = 'https://openrouter.ai/api/v1',
    ) {}

    /** @return list<string> */
    public function lines(Cancellation $cancellation): array {
        // the key itself answers to an ordinary key; the balance of the account (/credits) only to a management key
        $key = Json::data($this->get('/key', $cancellation));
        $lines = [];
        $limit = Json::number($key, 'limit');
        $left = Json::number($key, 'limit_remaining');
        if ($limit > 0.0 && $left >= 0.0 && $left <= $limit) {
            $reset = Json::text($key, 'limit_reset') === '' ? '' : ' (' . Json::text($key, 'limit_reset') . ')';
            $lines[] = sprintf(t('quota.key_limit'), $left, $limit, (int) round(($limit - $left) / $limit * 100.0), $reset);
        } elseif (Json::number($key, 'usage') > 0.0) {
            $lines[] = sprintf(t('quota.key_usage'), Json::number($key, 'usage'));
        }
        try {
            $credits = Json::data($this->get('/credits', $cancellation));
        } catch (\Throwable) {
            return $lines;
        }
        if (array_key_exists('total_credits', $credits)) {
            $lines[] = sprintf(t('quota.balance'), max(0.0, Json::number($credits, 'total_credits') - Json::number($credits, 'total_usage')));
        }
        return $lines;
    }

    private function get(string $path, Cancellation $cancellation): string {
        $request = new Request($this->base . $path);
        $request->setHeader('authorization', 'Bearer ' . $this->key);
        $request->setHeader('accept', 'application/json');
        $request->setBodySizeLimit(256 * 1024);
        $response = $this->http->request($request, $cancellation);
        $body = $response->getBody()->buffer($cancellation);
        if ($response->getStatus() >= 400) {
            throw new \RuntimeException(sprintf('HTTP %d', $response->getStatus()));
        }
        return $body;
    }
}
