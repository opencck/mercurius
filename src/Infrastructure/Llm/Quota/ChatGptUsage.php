<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Llm\Quota;

use Amp\Cancellation;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\Request;
use Closure;
use OpenCCK\Infrastructure\Llm\ChatGpt\CodexSubscription;

use function Mercurius\I18n\t;

/**
 * The windows of the owner's ChatGPT plan and its credits, as the Codex backend tells them.
 *
 * spec: brief/models.md#остатки-подписок-и-ключей
 * ref: references/hermes-agent/agent/account_usage.py@e96221f:L186-L193 (_codex_backend_urls) — /backend-api/wham/usage;
 *      L292-L308 (_codex_window_labels) — a window is named by its length, not by its place; L333-L363
 *      (_fetch_codex_account_usage_impl) — rate_limit windows and credits. The user agent of the Codex CLI is not sent.
 */
final class ChatGptUsage {
    private const URL = 'https://chatgpt.com/backend-api/wham/usage';
    private const LENGTHS = [18000 => '5h', 604800 => '7d'];

    /** @param Closure(Cancellation): string $token the access token of the sign-in */
    public function __construct(
        private readonly HttpClient $http,
        private readonly Closure $token,
    ) {}

    /** @return list<string> */
    public function lines(Cancellation $cancellation): array {
        $token = ($this->token)($cancellation);
        $request = new Request(self::URL);
        $request->setHeader('authorization', 'Bearer ' . $token);
        $request->setHeader('accept', 'application/json');
        foreach (CodexSubscription::accountHeaders($token) as $name => $value) {
            $request->setHeader($name, $value);
        }
        $request->setBodySizeLimit(256 * 1024);
        $response = $this->http->request($request, $cancellation);
        $body = $response->getBody()->buffer($cancellation);
        if ($response->getStatus() >= 400) {
            throw new \RuntimeException(sprintf('HTTP %d', $response->getStatus()));
        }
        $data = Json::data($body);
        $limits = Json::object($data, 'rate_limit');
        $lines = [];
        foreach (['primary_window' => '5h', 'secondary_window' => '7d'] as $key => $byPlace) {
            $window = Json::object($limits, $key);
            if (!isset($window['used_percent'])) {
                continue;
            }
            $seconds = (int) Json::number($window, 'limit_window_seconds');
            $reset = (int) Json::number($window, 'reset_at');
            $lines[] = sprintf(t('quota.window'), self::LENGTHS[$seconds] ?? $byPlace, (int) round(Json::number($window, 'used_percent')), $reset > 0 ? ' (' . gmdate('Y-m-d H:i', $reset) . ' UTC)' : '');
        }
        $credits = Json::object($data, 'credits');
        if (($credits['has_credits'] ?? false) === true && isset($credits['balance'])) {
            $lines[] = sprintf(t('quota.credits'), Json::number($credits, 'balance'));
        }
        return $lines;
    }
}
