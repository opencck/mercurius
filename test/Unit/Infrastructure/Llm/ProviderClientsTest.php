<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\Llm;

use Amp\Http\Client\HttpClientBuilder;
use OpenCCK\Infrastructure\Config\LlmSettings;
use OpenCCK\Infrastructure\Llm\ProviderClients;
use PHPUnit\Framework\TestCase;

final class ProviderClientsTest extends TestCase {
    public function testEveryProviderWithAKeyGetsAClientAndACatalog(): void {
        // spec: brief/models.md#провайдеры-моделей-openrouter-и-openai
        $http = HttpClientBuilder::buildDefault();
        $all = ProviderClients::build(LlmSettings::fromEnv([
            'OPENROUTER_API_KEY' => 'or', 'OPENAI_API_KEY' => 'oa', 'ANTHROPIC_API_KEY' => 'an', 'AWS_BEARER_TOKEN_BEDROCK' => 'br',
        ]), $http, null);
        $claude = ProviderClients::build(LlmSettings::fromEnv(['ANTHROPIC_API_KEY' => 'an']), $http, null);

        self::assertSame(['openrouter', 'openai', 'anthropic', 'bedrock'], array_keys($all->clients));
        $hermes = ProviderClients::build(LlmSettings::fromEnv([
            'OPENROUTER_API_KEY' => 'or', 'GROQ_API_KEY' => 'g', 'DEEPSEEK_API_KEY' => 'd', 'XAI_API_KEY' => 'x', 'MINIMAX_API_KEY' => 'm', 'TOKENPLAN_API_KEY' => 't',
        ]), $http, null);
        self::assertSame(['openrouter', 'xai', 'minimax', 'tencent-tokenplan', 'groq', 'deepseek'], array_keys($hermes->clients), 'the providers of the Hermes list, by their profiles');
        self::assertSame(array_keys($hermes->clients), array_keys($hermes->catalogs));
        self::assertSame(array_keys($all->clients), array_keys($all->catalogs));
        self::assertSame(['openrouter'], array_keys($all->toolReliable), 'only OpenRouter reports how models call tools');
        self::assertSame(['anthropic'], array_keys($claude->clients));
        self::assertSame([], $claude->toolReliable);
    }

    public function testGoogleByAKeyAndByAServiceAccountAreTwoProviders(): void {
        // spec: brief/models.md#провайдеры-gemini-и-vertex
        $account = json_encode([
            'type' => 'service_account',
            'project_id' => 'my-project-1',
            'client_email' => 'agent@my-project-1.iam.gserviceaccount.com',
            // a key made for tests only; it opens nothing
            'private_key' => (string) file_get_contents(__DIR__ . '/../../../Fixtures/test-only-rsa.pem'),
        ], JSON_THROW_ON_ERROR);

        $google = ProviderClients::build(LlmSettings::fromEnv(['GEMINI_API_KEY' => 'AIza', 'VERTEX_CREDENTIALS' => $account]), HttpClientBuilder::buildDefault(), null);

        self::assertSame(['gemini', 'vertex'], array_keys($google->clients));
        self::assertSame(['gemini', 'vertex'], array_keys($google->catalogs));
    }

    public function testKimiByAKeyOfThePlatformAndOfTheSubscriptionAreTwoProviders(): void {
        // spec: brief/models.md#провайдеры-kimi-платформа-и-подписка
        $kimi = ProviderClients::build(LlmSettings::fromEnv(['MOONSHOT_API_KEY' => 'sk-platform', 'KIMI_CODE_API_KEY' => 'sk-kimi']), HttpClientBuilder::buildDefault(), null, version: '1.0');

        self::assertSame(['moonshot', 'kimi'], array_keys($kimi->clients));
        self::assertSame(['moonshot', 'kimi'], array_keys($kimi->catalogs));
    }
}
