<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\Llm;

use Amp\Cancellation;
use Amp\Http\Client\DelegateHttpClient;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\Request;
use Amp\Http\Client\Response;
use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\Message;
use Mercurius\Llm\ToolCall;
use OpenCCK\App\Vault\Vault;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Infrastructure\Llm\Copilot\CopilotSubscription;
use OpenCCK\Infrastructure\Llm\Copilot\CopilotClient;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemorySecretRepository;

use function Amp\ByteStream\buffer;

/**
 * spec: brief/models.md#github-copilot
 */
final class CopilotTest extends AsyncTestCase {
    private const CHAT = '{"id":"c1","model":"claude-sonnet-5-5","choices":[{"index":0,"finish_reason":"stop","message":{"role":"assistant","content":"Hi"}}],"usage":{"prompt_tokens":5,"completion_tokens":1}}';
    private const RESPONSE = '{"id":"r1","model":"gpt-6.1-terra","status":"completed","output":[{"type":"message","role":"assistant","content":[{"type":"output_text","text":"Hi"}]}],"usage":{"input_tokens":5,"output_tokens":1}}';

    private Vault $vault;
    private Member $agentOwner;

    protected function setUp(): void {
        parent::setUp();
        $this->vault = new Vault(new InMemorySecretRepository(), random_bytes(32));
        $this->agentOwner = (new InMemoryMemberRepository())->ensureAgentOwner('telegram', '42', 'Owner');
    }

    private function account(CopilotHttpFake $http, ?string $setting = null): CopilotSubscription {
        $agentOwner = $this->agentOwner;
        return new CopilotSubscription(new HttpClient($http, []), $this->vault, static fn(): Member => $agentOwner, static fn(): ?string => $setting, pace: 0.01);
    }

    private static function exchange(string $api = 'https://api.individual.githubcopilot.com'): string {
        return json_encode(['token' => 'tid=1;exp=2;proxy-ep=proxy.individual.githubcopilot.com', 'expires_at' => time() + 1800, 'endpoints' => ['api' => $api]], JSON_THROW_ON_ERROR);
    }

    public function testADeviceCodeOfGitHubIsTypedAndTheTokenKept(): void {
        $http = new CopilotHttpFake([
            'POST https://github.com/login/device/code' => [[200, '{"device_code":"d-1","user_code":"ABCD-1234","verification_uri":"https://github.com/login/device","expires_in":900,"interval":1}']],
            'POST https://github.com/login/oauth/access_token' => [[200, '{"error":"authorization_pending"}'], [200, '{"access_token":"ghu_abc","token_type":"bearer"}']],
            'GET https://api.github.com/copilot_internal/v2/token' => [[200, self::exchange()]],
        ]);
        $account = $this->account($http);
        self::assertFalse($account->signedIn());
        $device = $account->start();
        self::assertSame('ABCD-1234', $device['code']);
        self::assertStringContainsString('client_id=' . CopilotSubscription::CLIENT_ID, $http->bodies[0], 'the OAuth app Hermes uses');
        $account->finish($device);
        self::assertTrue($account->signedIn());

        $copilot = $account->copilotToken();
        self::assertSame('https://api.individual.githubcopilot.com', $copilot['api']);
        $exchange = $http->requests[3];
        self::assertSame('token ghu_abc', $exchange->getHeader('authorization'));
        self::assertSame(CopilotSubscription::EXCHANGE_USER_AGENT, $exchange->getHeader('user-agent'));
        $account->copilotToken();
        self::assertCount(4, $http->requests, 'the Copilot token is kept until two minutes before its end');
        self::assertTrue($account->signOut());
    }

    public function testTheAddressOfTheApiIsOnlyOnGithubcopilot(): void {
        self::assertSame('https://api.business.githubcopilot.com', CopilotSubscription::apiAddress('https://api.business.githubcopilot.com/'));
        self::assertSame(CopilotSubscription::DEFAULT_API, CopilotSubscription::apiAddress('https://api.githubcopilot.com.evil.test'));
        self::assertSame(CopilotSubscription::DEFAULT_API, CopilotSubscription::apiAddress('http://api.githubcopilot.com'));
        self::assertSame(CopilotSubscription::DEFAULT_API, CopilotSubscription::apiAddress(''));
        self::assertSame('https://api.enterprise.githubcopilot.com', CopilotSubscription::proxyAddress('tid=1;proxy-ep=proxy.enterprise.githubcopilot.com;x=y'));
    }

    public function testTheTokenOfTheSettingWinsAndAFineGrainedOneIsNotExchanged(): void {
        $http = new CopilotHttpFake([]);
        $account = $this->account($http, 'github_pat_xyz');
        self::assertTrue($account->signedIn());
        self::assertSame(['token' => 'github_pat_xyz', 'api' => CopilotSubscription::DEFAULT_API], $account->copilotToken());
        self::assertSame([], $http->requests);

        $refused = new CopilotHttpFake(['GET https://api.github.com/copilot_internal/v2/token' => [[404, '{"message":"Not Found"}']]]);
        $this->expectException(LlmException::class);
        $this->account($refused, 'gho_abc')->copilotToken();
    }

    public function testARequestGoesToItsApiWithTheHeadersOfTheEditor(): void {
        $http = new CopilotHttpFake([
            'GET https://api.github.com/copilot_internal/v2/token' => [[200, self::exchange()]],
            'POST https://api.individual.githubcopilot.com/chat/completions' => [[200, self::CHAT], [200, self::CHAT]],
            'POST https://api.individual.githubcopilot.com/responses' => [[200, self::RESPONSE]],
        ]);
        $client = new CopilotClient(new HttpClient($http, []), $this->account($http, 'gho_abc'), '3.0');

        $client->complete(new ChatRequest('claude-sonnet-5-5', [Message::user('Hi')], reasoningEffort: 'high'));
        $first = $http->requests[1];
        self::assertSame('Bearer tid=1;exp=2;proxy-ep=proxy.individual.githubcopilot.com', $first->getHeader('authorization'));
        self::assertSame('vscode/1.104.1', $first->getHeader('editor-version'));
        self::assertSame('vscode-chat', $first->getHeader('copilot-integration-id'));
        self::assertSame('user', $first->getHeader('x-initiator'), 'the first request of a turn of a person');
        self::assertSame('Mercurius/3.0', $first->getHeader('user-agent'), 'the request names the agent');
        self::assertStringNotContainsString('reasoning', $http->bodies[1], 'no effort on Chat Completions');

        $client->complete(new ChatRequest('claude-sonnet-5-5', [Message::user('Hi'), new Message(\Mercurius\Llm\MessageRole::Assistant, '', [new ToolCall('c1', 'f', '{}')]), Message::toolResult('c1', 'ok')]));
        self::assertSame('agent', $http->requests[2]->getHeader('x-initiator'), 'a follow-up after tools');

        $client->complete(new ChatRequest('gpt-6.1-terra', [Message::user('Hi')], reasoningEffort: 'max'));
        self::assertSame('https://api.individual.githubcopilot.com/responses', (string) $http->requests[3]->getUri());
        self::assertStringContainsString('"effort":"high"', $http->bodies[3], 'low, medium or high on the Responses API');
    }

    public function testTheResponsesApiIsForNewGptAndMaiCode(): void {
        self::assertTrue(CopilotClient::responses('gpt-5.4'));
        self::assertTrue(CopilotClient::responses('gpt-6.1-terra'));
        self::assertTrue(CopilotClient::responses('mai-code-2-flash'));
        self::assertFalse(CopilotClient::responses('gpt-5-mini'));
        self::assertFalse(CopilotClient::responses('gpt-4.1'));
        self::assertFalse(CopilotClient::responses('claude-opus-5-5'));
    }

    public function testTheCatalogKeepsTheChatModelsWithTheirWindowsAndNoPrice(): void {
        $list = json_encode(['data' => [
            ['id' => 'claude-sonnet-5-5', 'name' => 'Claude Sonnet 5.5', 'model_picker_enabled' => true, 'supported_endpoints' => ['/chat/completions', '/v1/messages'],
                'capabilities' => ['type' => 'chat', 'limits' => ['max_context_window_tokens' => 1_000_000, 'max_output_tokens' => 64_000], 'supports' => ['vision' => true, 'tool_calls' => true]]],
            ['id' => 'text-embedding-3', 'capabilities' => ['type' => 'embeddings']],
            ['id' => 'hidden', 'model_picker_enabled' => false, 'capabilities' => ['type' => 'chat']],
            ['id' => 'gpt-6-luna', 'capabilities' => ['type' => 'chat', 'limits' => ['max_prompt_tokens' => 272_000], 'supports' => ['tool_calls' => true]]],
        ]], JSON_THROW_ON_ERROR);
        $http = new CopilotHttpFake([
            'GET https://api.github.com/copilot_internal/v2/token' => [[200, self::exchange()]],
            'GET https://api.individual.githubcopilot.com/models' => [[200, $list]],
        ]);
        $models = (new CopilotClient(new HttpClient($http, []), $this->account($http, 'gho_abc'), '1'))->models();
        self::assertSame(['claude-sonnet-5-5', 'gpt-6-luna'], array_map(static fn($m): string => $m->id, $models));
        self::assertSame(1_000_000, $models[0]->contextLength);
        self::assertSame(['text', 'image'], $models[0]->inputModalities);
        self::assertSame(0.0, $models[0]->inputPricePerToken, 'the plan pays');
        self::assertSame(272_000, $models[1]->contextLength);
    }

    public function testAnAccountThatHidesEveryModelFromThePickerStillHasItsEnabledModels(): void {
        // spec: packages/llm/BRIEF.md#github-copilot — GitHub may say model_picker_enabled false of every model
        $list = ['data' => [
            ['id' => 'gpt-6-luna', 'model_picker_enabled' => false, 'policy' => ['state' => 'enabled'], 'supported_endpoints' => ['/responses', 'ws:/responses'], 'capabilities' => ['type' => 'chat']],
            ['id' => 'claude-opus-5.5', 'model_picker_enabled' => false, 'policy' => ['state' => 'disabled'], 'capabilities' => ['type' => 'chat']],
            ['id' => 'gpt-4.1', 'model_picker_enabled' => false, 'capabilities' => ['type' => 'chat']],
            ['id' => 'gpt-6-luna-decisions', 'model_picker_enabled' => false, 'supported_endpoints' => ['/v1/decisions'], 'capabilities' => ['type' => 'decisions']],
        ]];

        $ids = array_map(static fn($m): string => $m->id, \Mercurius\Llm\ModelCatalog\CopilotCatalog::parse($list));

        self::assertSame(['gpt-6-luna', 'gpt-4.1'], $ids, 'the flag of the picker is a hint; a model the account has not enabled is not offered');
    }
}

/**
 * GitHub and Copilot: answers by method and address, in order.
 */
final class CopilotHttpFake implements DelegateHttpClient {
    /** @var list<Request> */
    public array $requests = [];
    /** @var list<string> */
    public array $bodies = [];

    /** @param array<string, list<array{int, string}>> $answers */
    public function __construct(private array $answers) {}

    public function request(Request $request, Cancellation $cancellation): Response {
        $uri = $request->getUri();
        $key = $request->getMethod() . ' ' . $uri->getScheme() . '://' . $uri->getHost() . $uri->getPath();
        $this->requests[] = $request;
        $this->bodies[] = buffer($request->getBody()->getContent());
        $list = $this->answers[$key] ?? [];
        $answer = array_shift($list) ?? [404, '{}'];
        $this->answers[$key] = $list;
        return new Response('1.1', $answer[0], null, ['content-type' => 'application/json'], $answer[1], $request);
    }
}
