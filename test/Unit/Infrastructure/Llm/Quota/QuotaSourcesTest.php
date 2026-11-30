<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\Llm\Quota;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\Infrastructure\Llm\Quota\ChatGptUsage;
use OpenCCK\Infrastructure\Llm\Quota\MoonshotBalance;
use OpenCCK\Infrastructure\Llm\Quota\OpenRouterQuota;
use OpenCCK\Test\Support\QueuedHttp;

use function Mercurius\I18n\t;

/**
 * spec: brief/models.md#остатки-подписок-и-ключей — what each provider tells of what is left
 */
final class QuotaSourcesTest extends AsyncTestCase {
    public function testOpenRouterTellsTheBalanceAndTheLimitOfTheKey(): void {
        $http = (new QueuedHttp())
            ->stream('{"data":{"limit":10,"limit_remaining":4,"limit_reset":"monthly","usage":6}}')
            ->stream('{"data":{"total_credits":20,"total_usage":7.5}}');

        $lines = (new OpenRouterQuota($http->client(), 'sk-or-secret'))->lines(new NullCancellation());

        self::assertSame([sprintf(t('quota.key_limit'), 4.0, 10.0, 60, ' (monthly)'), sprintf(t('quota.balance'), 12.5)], $lines);
        self::assertSame('https://openrouter.ai/api/v1/key', (string) $http->requests[0]->getUri(), 'the key answers to an ordinary key');
        self::assertSame('https://openrouter.ai/api/v1/credits', (string) $http->requests[1]->getUri());
        self::assertSame('Bearer sk-or-secret', $http->requests[0]->getHeader('authorization'));
    }

    public function testWithoutTheBalanceOfAManagementKeyTheLimitOfTheKeyStays(): void {
        // OpenRouter gives /credits to a management key only: an ordinary key still tells its own limit
        $http = (new QueuedHttp())->stream('{"data":{"limit":10,"limit_remaining":4,"usage":6}}')->stream('{"error":{"code":403,"message":"Only management keys can perform this operation"}}');

        self::assertSame([sprintf(t('quota.key_limit'), 4.0, 10.0, 60, '')], (new OpenRouterQuota($http->client(), 'k'))->lines(new NullCancellation()));
    }

    public function testAKeyWithoutALimitTellsItsUsage(): void {
        $http = (new QueuedHttp())->stream('{"data":{"limit":null,"usage":5.25}}')->stream('{"error":{"code":403}}');

        self::assertSame([sprintf(t('quota.key_usage'), 5.25)], (new OpenRouterQuota($http->client(), 'k'))->lines(new NullCancellation()));
    }

    public function testOnlyTheConnectedProvidersAreAskedAndTheSilentOnesNamed(): void {
        $settings = \OpenCCK\Infrastructure\Config\LlmSettings::fromEnv(['OPENROUTER_API_KEY' => 'k', 'OPENAI_API_KEY' => 'o', 'KIMI_CODE_API_KEY' => 'sk-kimi-x']);

        [$sources, $silent] = \OpenCCK\Infrastructure\Llm\Quota\QuotaSources::build((new QueuedHttp())->client(), $settings, ['openrouter', 'openai', 'codex', 'kimi', 'mcp-gemini-api'], 'dev');

        self::assertSame(['openrouter', 'kimi'], array_keys($sources));
        self::assertSame(['openai', 'codex'], $silent, 'a provider of an MCP is not a subscription or a key');
    }

    public function testTheKimiPlatformTellsItsBalance(): void {
        $http = (new QueuedHttp())->stream('{"code":0,"data":{"available_balance":49.5,"voucher_balance":0,"cash_balance":49.5},"scode":"0x0","status":true}');

        $lines = (new MoonshotBalance($http->client(), 'sk-ms', 'https://api.moonshot.ai/v1'))->lines(new NullCancellation());

        self::assertSame([sprintf(t('quota.balance'), 49.5)], $lines);
        self::assertSame('https://api.moonshot.ai/v1/users/me/balance', (string) $http->requests[0]->getUri());
    }

    public function testChatGptTellsItsWindowsByTheirLengthAndItsCredits(): void {
        $http = (new QueuedHttp())->stream('{"plan_type":"plus","rate_limit":{"primary_window":{"used_percent":12,"reset_at":1893456000,"limit_window_seconds":604800}},"credits":{"has_credits":true,"balance":"5.25"}}');

        $lines = (new ChatGptUsage($http->client(), static fn(): string => 'token'))->lines(new NullCancellation());

        self::assertSame([sprintf(t('quota.window'), '7d', 12, ' (' . gmdate('Y-m-d H:i', 1893456000) . ' UTC)'), sprintf(t('quota.credits'), 5.25)], $lines, 'a lone weekly window is not called the session');
        self::assertSame('https://chatgpt.com/backend-api/wham/usage', (string) $http->requests[0]->getUri());
        self::assertSame('Bearer token', $http->requests[0]->getHeader('authorization'));
    }
}
