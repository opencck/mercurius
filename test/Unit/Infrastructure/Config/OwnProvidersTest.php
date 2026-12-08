<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\Config;

use Amp\Http\Client\HttpClientBuilder;
use OpenCCK\Infrastructure\Config\ConfigException;
use OpenCCK\Infrastructure\Config\LlmSettings;
use OpenCCK\Infrastructure\Config\OwnProviders;
use OpenCCK\Infrastructure\Llm\ProviderClients;
use PHPUnit\Framework\TestCase;

/**
 * spec: brief/models.md#свой-адрес-владельца-агента
 */
final class OwnProvidersTest extends TestCase {
    public function testAddressesWithTheirProtocolsAndKeysBecomeProviders(): void {
        $own = OwnProviders::fromEnv([
            'LLM_OWN_PROVIDERS' => 'box|https://gw.example.com/v1|chat; home|http://llama:8080/v1 ; claude-box|https://claude.example.com/v1|messages',
            'LLM_OWN_PROVIDER_KEYS' => 'box=sk-1;claude-box=sk-2',
        ]);
        self::assertSame(['box', 'home', 'claude-box'], $own->names());
        self::assertSame('sk-1', $own->entries[0]['key']);
        self::assertSame('', $own->entries[1]['key'], 'a local server needs no key');
        self::assertTrue($own->entries[1]['local'], 'the service of the delivery is local by default');
        self::assertSame('messages', $own->entries[2]['protocol']);
        self::assertStringNotContainsString('sk-1', print_r($own, true), 'the keys stay out of a dump');

        $settings = LlmSettings::fromEnv(['OPENROUTER_API_KEY' => 'k', 'LLM_OWN_PROVIDERS' => 'home|http://llama:8080/v1', 'LLM_MODEL' => 'home:qwen3-8b']);
        self::assertSame('home:qwen3-8b', $settings->model, 'a model of an own address may be the starting one');
        $clients = ProviderClients::build($settings, HttpClientBuilder::buildDefault(), null);
        self::assertArrayHasKey('home', $clients->clients);
        self::assertArrayHasKey('home', $clients->catalogs);
    }

    public function testALocalAddressGoesDirectlyAndNotThroughTheRouteOfTheModels(): void {
        // spec: brief/models.md#свой-адрес-владельца-агента — VLESS does not see the services of the delivery
        $routed = new OwnHttpRecorder();
        $direct = new OwnHttpRecorder();
        $settings = LlmSettings::fromEnv(['OPENROUTER_API_KEY' => 'k', 'LLM_OWN_PROVIDERS' => 'home|http://llama:8080/v1;gw|https://gw.example.com/v1']);
        $clients = ProviderClients::build($settings, new \Amp\Http\Client\HttpClient($routed, []), null, direct: new \Amp\Http\Client\HttpClient($direct, []));

        ($clients->catalogs['home'])();
        ($clients->catalogs['gw'])();

        self::assertSame(['http://llama:8080/v1/models'], $direct->uris);
        self::assertSame(['https://gw.example.com/v1/models'], $routed->uris);
    }

    /** @return iterable<string, array{string, string}> */
    public static function refused(): iterable {
        yield 'a name of a provider' => ['deepseek|https://x.example.com/v1', 'taken'];
        yield 'an alias of Hermes' => ['chatgpt|https://x.example.com/v1', 'taken'];
        yield 'a service word' => ['custom|https://x.example.com/v1', 'taken'];
        yield 'twice' => ['a1|https://x.example.com/v1;a1|https://y.example.com/v1', 'taken'];
        yield 'plain http outside' => ['a1|http://x.example.com/v1', 'HTTPS'];
        yield 'a private address' => ['a1|https://10.0.0.5/v1', 'outside the network'];
        yield 'loopback' => ['a1|https://127.0.0.1:8080/v1', 'outside the network'];
        yield 'a bare service name' => ['a1|https://postgres:5432/v1', 'outside the network'];
        yield 'a user in the address' => ['a1|https://u:p@x.example.com/v1', 'without a user'];
        yield 'an unknown protocol' => ['a1|https://x.example.com/v1|grpc', 'protocol'];
        yield 'a bad name' => ['A b|https://x.example.com/v1', 'not a name'];
    }

    /** @dataProvider refused */
    public function testAnAddressThatCouldReachInsideOrTakeAnotherNameIsRefused(string $spec, string $why): void {
        try {
            OwnProviders::fromEnv(['LLM_OWN_PROVIDERS' => $spec]);
            self::fail('accepted ' . $spec);
        } catch (ConfigException $e) {
            self::assertStringContainsString($why, $e->getMessage());
        }
    }

    public function testTheModuleOfLocalModelsIsTheProviderLlamacpp(): void {
        // spec: brief/models.md#локальные-модели
        $own = OwnProviders::fromEnv(['LLAMA_TOKEN' => '0123456789abcdef']);
        self::assertSame(['llamacpp'], $own->names());
        self::assertSame('http://llama:8080/v1', $own->entries[0]['url']);
        self::assertSame('0123456789abcdef', $own->entries[0]['key']);
        self::assertSame(\Mercurius\Llm\Provider\Billing::Local, \Mercurius\Llm\Provider\Providers::billing('llamacpp'), 'paid by the memory of the host');
        $this->expectException(ConfigException::class);
        OwnProviders::fromEnv(['LLAMA_TOKEN' => 't', 'LLAMA_URL' => 'http://evil.example/v1']);
    }

    public function testAHostTheAgentOwnerNamesMayBeInside(): void {
        $own = OwnProviders::fromEnv(['LLM_OWN_PROVIDERS' => 'lan|http://192.168.1.20:11434/v1', 'LLM_OWN_PROVIDER_LOCAL_HOSTS' => '192.168.1.20']);
        self::assertSame(['lan'], $own->names());
        self::assertSame([], OwnProviders::fromEnv([])->names());
    }
}

/** Records the addresses it is asked and answers a list of one model. */
final class OwnHttpRecorder implements \Amp\Http\Client\DelegateHttpClient {
    /** @var list<string> */
    public array $uris = [];

    public function request(\Amp\Http\Client\Request $request, \Amp\Cancellation $cancellation): \Amp\Http\Client\Response {
        $uri = (string) $request->getUri();
        if (!str_contains($uri, 'openrouter.ai')) {
            $this->uris[] = $uri;
        }
        return new \Amp\Http\Client\Response('1.1', 200, null, ['content-type' => 'application/json'], '{"data":[{"id":"m"}]}', $request);
    }
}
