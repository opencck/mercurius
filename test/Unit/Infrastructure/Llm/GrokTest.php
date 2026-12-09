<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\Llm;

use Amp\Http\Client\HttpClient;
use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\LlmException;
use OpenCCK\App\Service\GrokCommands;
use OpenCCK\App\Vault\Vault;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Infrastructure\Llm\Grok\GrokSubscription;
use OpenCCK\Test\Support\FakeMessenger;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemorySecretRepository;
use Psr\Log\NullLogger;

use function Mercurius\I18n\t;

/**
 * spec: brief/models.md#подписка-supergrok
 */
final class GrokTest extends AsyncTestCase {
    private const DISCOVERY = 'GET https://auth.x.ai/.well-known/openid-configuration';
    private const DEVICE = 'POST https://auth.x.ai/oauth2/device/code';
    private const TOKEN = 'POST https://auth.x.ai/oauth2/token';

    private Vault $vault;
    private Member $agentOwner;

    protected function setUp(): void {
        parent::setUp();
        $this->vault = new Vault(new InMemorySecretRepository(), random_bytes(32));
        $this->agentOwner = (new InMemoryMemberRepository())->ensureAgentOwner('telegram', '42', 'Owner');
    }

    /** @param array<string, mixed> $claims */
    private static function jwt(array $claims): string {
        $part = static fn(array $data): string => rtrim(strtr(base64_encode(json_encode($data, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        return $part(['alg' => 'none']) . '.' . $part($claims) . '.sig';
    }

    private function account(CodexHttpFake $http): GrokSubscription {
        $agentOwner = $this->agentOwner;
        return new GrokSubscription(new HttpClient($http, []), $this->vault, static fn(): Member => $agentOwner, pace: 0.01);
    }

    /** @return array{int, string} */
    private static function discovery(string $token = 'https://auth.x.ai/oauth2/token'): array {
        return [200, json_encode(['authorization_endpoint' => 'https://auth.x.ai/oauth2/auth', 'token_endpoint' => $token], JSON_THROW_ON_ERROR)];
    }

    /** @return array{int, string} */
    private static function device(): array {
        return [200, json_encode([
            'device_code' => 'dev-1', 'user_code' => 'ABCD-EFGH', 'verification_uri' => 'https://accounts.x.ai/device',
            'verification_uri_complete' => 'https://accounts.x.ai/device?user_code=ABCD-EFGH', 'expires_in' => 600, 'interval' => 1,
        ], JSON_THROW_ON_ERROR)];
    }

    public function testADeviceCodeSignInWaitsWhilePendingAndKeepsTheTokens(): void {
        $access = self::jwt(['exp' => time() + 6 * 3600]);
        $http = new CodexHttpFake([
            self::DISCOVERY => [self::discovery()],
            self::DEVICE => [self::device()],
            self::TOKEN => [
                [400, '{"error":"authorization_pending"}'],
                [400, '{"error":"slow_down"}'],
                [200, json_encode(['access_token' => $access, 'refresh_token' => 'r-1', 'token_type' => 'Bearer'], JSON_THROW_ON_ERROR)],
            ],
        ]);
        $account = $this->account($http);
        self::assertFalse($account->signedIn());

        $device = $account->start();
        self::assertSame('ABCD-EFGH', $device['code']);
        self::assertSame('https://accounts.x.ai/device?user_code=ABCD-EFGH', $device['url']);
        self::assertStringContainsString('client_id=' . GrokSubscription::CLIENT_ID, $http->bodies[1], 'the client of Hermes, as the owner decided');
        self::assertStringContainsString('grok-cli%3Aaccess', $http->bodies[1]);

        $account->finish($device);
        self::assertTrue($account->signedIn());
        self::assertSame($access, $account->accessToken(), 'a token with hours left is not refreshed');
        self::assertStringContainsString('grant_type=urn%3Aietf%3Aparams%3Aoauth%3Agrant-type%3Adevice_code', $http->bodies[2]);

        self::assertTrue($account->signOut());
        self::assertFalse($account->signedIn());
    }

    public function testAnEndpointOutsideXaiIsRefused(): void {
        $http = new CodexHttpFake([self::DISCOVERY => [self::discovery('https://auth.x.ai.evil.test/oauth2/token')], self::DEVICE => [self::device()]]);
        $this->expectException(LlmException::class);
        $this->account($http)->start();
    }

    public function testTheUrlRuleTakesOnlyHttpsOnXai(): void {
        self::assertNull(GrokSubscription::urlProblem('https://auth.x.ai/oauth2/token'));
        self::assertNull(GrokSubscription::urlProblem('https://x.ai/token'));
        self::assertSame('origin', GrokSubscription::urlProblem('https://evilx.ai/token'));
        self::assertSame('scheme', GrokSubscription::urlProblem('http://auth.x.ai/token'));
        self::assertSame('userinfo', GrokSubscription::urlProblem('https://a@auth.x.ai/token'));
    }

    public function testATokenNearItsEndIsRefreshedAndATierWithoutTheApiIsSaidSo(): void {
        $old = self::jwt(['exp' => time() + 600]);
        $fresh = self::jwt(['exp' => time() + 6 * 3600]);
        $http = new CodexHttpFake([
            self::DISCOVERY => [self::discovery()],
            self::DEVICE => [self::device()],
            self::TOKEN => [
                [200, json_encode(['access_token' => $old, 'refresh_token' => 'r-1'], JSON_THROW_ON_ERROR)],
                [200, json_encode(['access_token' => $fresh], JSON_THROW_ON_ERROR)],
                [403, '{"error":"forbidden"}'],
            ],
        ]);
        $account = $this->account($http);
        $account->finish($account->start());
        self::assertSame($fresh, $account->accessToken(), 'within an hour of its end the token is refreshed');
        self::assertStringContainsString('refresh_token=r-1', $http->bodies[3]);
        self::assertSame($fresh, $account->accessToken(), 'the refresh token is kept when none is given');
    }

    public function testTheCommandGivesThePageAndTheCodeAndSaysWhenItIsDone(): void {
        $http = new CodexHttpFake([
            self::DISCOVERY => [self::discovery()],
            self::DEVICE => [self::device()],
            self::TOKEN => [[200, json_encode(['access_token' => self::jwt(['exp' => time() + 99999]), 'refresh_token' => 'r'], JSON_THROW_ON_ERROR)]],
        ]);
        $messenger = new FakeMessenger();
        $commands = new GrokCommands($this->account($http), $messenger, new NullLogger());
        self::assertSame(t('grok.not_signed_in'), $commands->handle('42', ''));
        $text = $commands->handle('42', 'login');
        self::assertStringContainsString('ABCD-EFGH', $text);
        self::assertStringContainsString('https://accounts.x.ai/device', $text);
        \Amp\delay(0.2);
        self::assertStringContainsString(t('grok.done'), implode("\n", $messenger->texts('send')));
        self::assertSame(t('grok.signed_in'), $commands->handle('42', ''));
        self::assertSame(t('grok.signed_out'), $commands->handle('42', 'logout'));
    }
}
