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
use OpenCCK\App\Vault\Vault;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Infrastructure\Llm\Kilo\KiloSubscription;
use OpenCCK\Infrastructure\Llm\Kilo\KiloClient;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemorySecretRepository;

use function Amp\ByteStream\buffer;

/**
 * spec: brief/models.md#вход-в-kilo-code
 */
final class KiloTest extends AsyncTestCase {
    private const CHAT = '{"id":"c1","model":"kilo-auto/free","choices":[{"index":0,"finish_reason":"stop","message":{"role":"assistant","content":"Hi"}}],"usage":{"prompt_tokens":5,"completion_tokens":1}}';

    private Vault $vault;
    private Member $agentOwner;

    protected function setUp(): void {
        parent::setUp();
        $this->vault = new Vault(new InMemorySecretRepository(), random_bytes(32));
        $this->agentOwner = (new InMemoryMemberRepository())->ensureAgentOwner('telegram', '42', 'Owner');
    }

    private function account(KiloHttpFake $http): KiloSubscription {
        $agentOwner = $this->agentOwner;
        return new KiloSubscription(new HttpClient($http, []), $this->vault, static fn(): Member => $agentOwner, pollEvery: 0);
    }

    public function testACodeIsConfirmedOnThePageOfKiloAndTheTokenKept(): void {
        $http = new KiloHttpFake([
            'POST https://api.kilo.ai/api/device-auth/codes' => [[200, '{"code":"ABCD-1234","verificationUrl":"https://app.kilo.ai/device-auth?code=ABCD-1234","expiresIn":600}']],
            'GET https://api.kilo.ai/api/device-auth/codes/ABCD-1234' => [[202, '{"status":"pending"}'], [200, '{"status":"approved","token":"kilo-jwt","userEmail":"o@example.com"}']],
        ]);
        $account = $this->account($http);
        self::assertFalse($account->signedIn());

        $device = $account->start();
        self::assertSame('ABCD-1234', $device['code']);
        self::assertSame('https://app.kilo.ai/device-auth?code=ABCD-1234', $device['url']);
        $account->finish($device);

        self::assertTrue($account->signedIn());
        self::assertSame('kilo-jwt', $account->token());
        self::assertCount(3, $http->requests);
        self::assertTrue($account->signOut());
        self::assertFalse($account->signedIn());
    }

    public function testADeniedOrExpiredCodeEndsTheSignIn(): void {
        foreach ([403, 410] as $status) {
            $http = new KiloHttpFake([
                'POST https://api.kilo.ai/api/device-auth/codes' => [[200, '{"code":"C1","verificationUrl":"https://app.kilo.ai/device-auth","expiresIn":600}']],
                'GET https://api.kilo.ai/api/device-auth/codes/C1' => [[$status, '{}']],
            ]);
            $account = $this->account($http);
            try {
                $account->finish($account->start());
                self::fail('HTTP ' . $status . ' ends the sign-in');
            } catch (LlmException) {
                self::assertFalse($account->signedIn());
            }
        }
    }

    public function testAPageOutsideKiloOrAStrangeCodeIsNotPassedOn(): void {
        $refused = 0;
        foreach (['{"code":"C1","verificationUrl":"https://evil.example/kilo.ai","expiresIn":600}', '{"code":"../x","verificationUrl":"https://app.kilo.ai/device-auth","expiresIn":600}'] as $answer) {
            $account = $this->account(new KiloHttpFake(['POST https://api.kilo.ai/api/device-auth/codes' => [[200, $answer]]]));
            try {
                $account->start();
            } catch (LlmException) {
                $refused++;
            }
        }
        self::assertSame(2, $refused);
        self::assertTrue(KiloSubscription::kiloPage('https://app.kilo.ai/device-auth'));
        self::assertFalse(KiloSubscription::kiloPage('https://kilo.ai.evil.example/'));
    }

    public function testRequestsGoToTheGatewayWithTheTokenOfTheSignIn(): void {
        $http = new KiloHttpFake([
            'POST https://api.kilo.ai/api/device-auth/codes' => [[200, '{"code":"C1","verificationUrl":"https://app.kilo.ai/device-auth","expiresIn":600}']],
            'GET https://api.kilo.ai/api/device-auth/codes/C1' => [[200, '{"status":"approved","token":"kilo-jwt","userEmail":"o@example.com"}']],
            'POST https://api.kilo.ai/api/gateway/chat/completions' => [[200, self::CHAT]],
            'GET https://api.kilo.ai/api/gateway/models' => [[200, '{"data":[{"id":"kilo-auto/free","name":"Kilo Auto Free","context_length":200000}]}']],
        ]);
        $account = $this->account($http);
        $client = new KiloClient(new HttpClient($http, []), $account, '3.0');
        try {
            $client->complete(new ChatRequest('kilo-auto/free', [Message::user('Hi')]));
            self::fail('not signed in');
        } catch (LlmException) {
            self::assertCount(0, $http->requests, 'nothing goes without a sign-in');
        }
        $account->finish($account->start());

        $client->complete(new ChatRequest('kilo-auto/free', [Message::user('Hi')]));
        $chat = $http->requests[2];
        self::assertSame('Bearer kilo-jwt', $chat->getHeader('authorization'));
        self::assertSame('Mercurius/3.0', $chat->getHeader('user-agent'));
        self::assertSame(['kilo-auto/free'], array_map(static fn($m): string => $m->id, $client->models()));
    }
}

/**
 * Kilo: answers by method and address, in order.
 */
final class KiloHttpFake implements DelegateHttpClient {
    /** @var list<Request> */
    public array $requests = [];

    /** @param array<string, list<array{int, string}>> $answers */
    public function __construct(private array $answers) {}

    public function request(Request $request, Cancellation $cancellation): Response {
        $uri = $request->getUri();
        if ($uri->getHost() === 'openrouter.ai') {
            return new Response('1.1', 200, null, ['content-type' => 'application/json'], '{"data":[]}', $request);
        }
        $key = $request->getMethod() . ' ' . $uri->getScheme() . '://' . $uri->getHost() . $uri->getPath();
        $this->requests[] = $request;
        buffer($request->getBody()->getContent());
        $list = $this->answers[$key] ?? [];
        $answer = array_shift($list) ?? [404, '{}'];
        $this->answers[$key] = $list;
        return new Response('1.1', $answer[0], null, ['content-type' => 'application/json'], $answer[1], $request);
    }
}
