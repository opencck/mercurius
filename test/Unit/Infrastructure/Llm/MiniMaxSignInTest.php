<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\Llm;

use Amp\Http\Client\HttpClient;
use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\LlmException;
use OpenCCK\App\Service\MiniMaxCommands;
use OpenCCK\App\Vault\Vault;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Infrastructure\Llm\MiniMax\MiniMaxSubscription;
use OpenCCK\Test\Support\FakeMessenger;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemorySecretRepository;
use Psr\Log\NullLogger;

use function Amp\async;
use function Amp\Future\await;
use function Mercurius\I18n\t;

/**
 * spec: brief/models.md#minimax-coding-plan
 */
final class MiniMaxSignInTest extends AsyncTestCase {
    private Vault $vault;
    private Member $agentOwner;

    protected function setUp(): void {
        parent::setUp();
        $this->vault = new Vault(new InMemorySecretRepository(), random_bytes(32));
        $this->agentOwner = (new InMemoryMemberRepository())->ensureAgentOwner('telegram', '42', 'Owner');
    }

    private function account(MiniMaxHttpFake $http): MiniMaxSubscription {
        $agentOwner = $this->agentOwner;
        return new MiniMaxSubscription(new HttpClient($http, []), $this->vault, static fn(): Member => $agentOwner, pace: 0.01);
    }

    /**
     * @param list<array{int, string}> $tokens
     */
    private static function http(array $tokens, ?string $state = null): MiniMaxHttpFake {
        return new MiniMaxHttpFake($tokens, $state);
    }

    public function testAUserCodeWithPkceIsConfirmedAndTheTokensKept(): void {
        $http = self::http([
            [200, '{"status":"pending"}'],
            [200, json_encode(['status' => 'success', 'access_token' => 'a-1', 'refresh_token' => 'r-1', 'expired_in' => (time() + 3600) * 1000], JSON_THROW_ON_ERROR)],
        ]);
        $account = $this->account($http);
        $device = $account->start();
        self::assertSame('MM-1234', $device['code']);
        parse_str($http->bodies[0], $form);
        self::assertSame(MiniMaxSubscription::CLIENT_ID, $form['client_id'] ?? null, 'the client of Hermes, as the owner decided');
        self::assertSame('S256', $form['code_challenge_method'] ?? null);
        $account->finish($device);
        self::assertStringContainsString('code_verifier=', $http->bodies[2]);
        self::assertStringContainsString('user_code=MM-1234', $http->bodies[2]);
        self::assertSame('a-1', $account->accessToken(), 'the end in milliseconds is an hour away');
    }

    public function testAnotherStateIsRefused(): void {
        $this->expectException(LlmException::class);
        $this->account(self::http([], 'forged'))->start();
    }

    public function testTheEndIsMillisecondsOrSecondsToLive(): void {
        self::assertSame(1_800_000_000, MiniMaxSubscription::until(1_800_000_000_000, 1_790_000_000));
        self::assertSame(1_790_003_600, MiniMaxSubscription::until(3600, 1_790_000_000));
    }

    public function testCallersWaitingForOneRefreshShareIt(): void {
        $http = self::http([
            [200, json_encode(['status' => 'success', 'access_token' => 'old', 'refresh_token' => 'r-1', 'expired_in' => 30], JSON_THROW_ON_ERROR)],
            [200, json_encode(['status' => 'success', 'access_token' => 'new', 'refresh_token' => 'r-2', 'expired_in' => 3600], JSON_THROW_ON_ERROR)],
            [400, '{"status":"error","base_resp":{"status_msg":"refresh_token_reused"}}'],
        ]);
        $account = $this->account($http);
        $account->finish($account->start());
        [$one, $two] = await([async($account->accessToken(...)), async($account->accessToken(...))]);
        self::assertSame(['new', 'new'], [$one, $two], 'a single-use refresh token is spent once');
        self::assertSame(1, substr_count(implode("\n", $http->bodies), 'grant_type=refresh_token'));
    }

    public function testTheCommandGivesThePageAndTheCode(): void {
        $http = self::http([[200, json_encode(['status' => 'success', 'access_token' => 'a', 'refresh_token' => 'r', 'expired_in' => 3600], JSON_THROW_ON_ERROR)]]);
        $messenger = new FakeMessenger();
        $commands = new MiniMaxCommands($this->account($http), $messenger, new NullLogger());
        $text = $commands->handle('42', 'login');
        self::assertStringContainsString('MM-1234', $text);
        // MiniMax is asked no more often than every two seconds; the account of the test waits a hundredth of that
        \Amp\delay(0.2);
        self::assertStringContainsString(t('minimax.done'), implode("\n", $messenger->texts('send')));
        self::assertSame(t('minimax.signed_in'), $commands->handle('42', ''));
    }
}

/**
 * The portal of MiniMax: the code answer echoes the state the request sent, the token answers come in order.
 */
final class MiniMaxHttpFake implements \Amp\Http\Client\DelegateHttpClient {
    /** @var list<string> */
    public array $bodies = [];

    /** @param list<array{int, string}> $tokens */
    public function __construct(private array $tokens, private readonly ?string $state) {}

    public function request(\Amp\Http\Client\Request $request, \Amp\Cancellation $cancellation): \Amp\Http\Client\Response {
        $body = \Amp\ByteStream\buffer($request->getBody()->getContent());
        $this->bodies[] = $body;
        if ($request->getUri()->getPath() === '/oauth/code') {
            parse_str($body, $form);
            $answer = json_encode(['user_code' => 'MM-1234', 'verification_uri' => 'https://platform.minimax.io/oauth?code=MM-1234', 'expired_in' => 600, 'interval' => 1000, 'state' => $this->state ?? ($form['state'] ?? '')], JSON_THROW_ON_ERROR);
            return new \Amp\Http\Client\Response('1.1', 200, null, ['content-type' => 'application/json'], $answer, $request);
        }
        [$status, $answer] = array_shift($this->tokens) ?? [500, '{}'];
        return new \Amp\Http\Client\Response('1.1', $status, null, ['content-type' => 'application/json'], $answer, $request);
    }
}