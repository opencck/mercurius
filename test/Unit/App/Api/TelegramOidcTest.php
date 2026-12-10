<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Device\DeviceKey;
use OpenCCK\App\Api\TelegramIdTokens;
use OpenCCK\App\Api\TelegramOidc;
use OpenCCK\App\Machine\EnrollCode;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Test\Support\InMemoryMachineRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\MutableHttp;

/**
 * Telegram OpenID Connect in the web app: the start binds a state to the browser's key and cookie, the return with
 * the same cookie exchanges the code with PKCE and the secret, checks the id_token, and the browser that started takes
 * the sign-in code once.
 *
 * spec: brief/client-app.md#вход-в-клиентское-приложение
 */
final class TelegramOidcTest extends AsyncTestCase {
    private const CLIENT = '123456';
    private const SECRET = 'login-secret';
    private const SERVER_KEY = 'SHA256:5555555555555555555555555555555555555555555555555555555555555555';
    private const TOKEN_URL = 'https://oauth.telegram.org/token';

    private InMemoryMemberRepository $members;
    private InMemoryMachineRepository $machines;
    private EnrollCode $codes;
    private MutableHttp $http;
    private TelegramOidc $oidc;
    private \OpenSSLAsymmetricKey $key;
    private int $now = 1_800_000_000;

    protected function setUp(): void {
        parent::setUp();
        $this->members = new InMemoryMemberRepository();
        $this->members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->machines = new InMemoryMachineRepository();
        $this->codes = new EnrollCode($this->machines);
        $this->http = new MutableHttp();
        $this->key = TelegramIdTokensTest::rsaKey();
        $this->http->responses[TelegramIdTokens::JWKS] = [200, json_encode(['keys' => [TelegramIdTokensTest::jwk($this->key, 'k1')]], JSON_THROW_ON_ERROR)];
        $now = fn(): int => $this->now;
        $this->oidc = new TelegramOidc(self::CLIENT, self::SECRET, 'https://agent.example', $this->members, $this->codes, $this->machines, self::SERVER_KEY, new TelegramIdTokens($this->http->client(), $now), $this->http->client(), $now);
    }

    /** @return array{url: string, cookie: string, state: string, nonce: string, key: DeviceKey} */
    private function start(string $address = '203.0.113.1'): array {
        $key = DeviceKey::generate();
        [$status, $body, $cookie] = $this->oidc->start(json_encode(['key' => $key->publicKey], JSON_THROW_ON_ERROR), $address);
        self::assertSame(200, $status);
        self::assertIsString($body['url']);
        self::assertIsString($cookie);
        parse_str((string) parse_url($body['url'], PHP_URL_QUERY), $query);
        self::assertIsString($query['state']);
        self::assertIsString($query['nonce']);
        return ['url' => $body['url'], 'cookie' => $cookie, 'state' => $query['state'], 'nonce' => $query['nonce'], 'key' => $key];
    }

    /** @param array<string, mixed> $over */
    private function telegramAnswers(int $telegramId, string $nonce, array $over = []): void {
        $token = TelegramIdTokensTest::sign($this->key, $over + ['iss' => 'https://oauth.telegram.org', 'aud' => self::CLIENT, 'sub' => 's', 'id' => $telegramId, 'iat' => $this->now, 'exp' => $this->now + 300, 'nonce' => $nonce]);
        $this->http->responses[self::TOKEN_URL] = [200, json_encode(['access_token' => 'a', 'token_type' => 'Bearer', 'id_token' => $token], JSON_THROW_ON_ERROR)];
    }

    private function activeMember(string $telegramId): int {
        $visitor = $this->members->createVisitor('telegram', $telegramId, 'Anna');
        return ($this->members->decideVisitor($visitor->id, Role::user(), MemberStatus::Active) ?? $visitor)->id;
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function result(string $location, ?string $cookie): array {
        self::assertStringStartsWith('https://agent.example/?login=', $location);
        $result = substr($location, strlen('https://agent.example/?login='));
        [$status, $answer] = $this->oidc->result(json_encode(['result' => $result], JSON_THROW_ON_ERROR), $cookie, '203.0.113.1');
        return [$status, $answer];
    }

    public function testTheUrlAsksTelegramForACodeWithPkce(): void {
        $started = $this->start();
        self::assertStringStartsWith('https://oauth.telegram.org/auth?', $started['url']);
        parse_str((string) parse_url($started['url'], PHP_URL_QUERY), $query);
        self::assertSame(self::CLIENT, $query['client_id']);
        self::assertSame('https://agent.example/web/telegram/callback', $query['redirect_uri']);
        self::assertSame('code', $query['response_type']);
        self::assertSame('openid profile', $query['scope']);
        self::assertSame('S256', $query['code_challenge_method']);
        self::assertIsString($query['code_challenge']);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $query['code_challenge']);
        self::assertStringContainsString('scope=openid%20profile', $started['url']);
        self::assertStringNotContainsString(self::SECRET, $started['url']);
    }

    public function testAKnownMemberGetsACodeBoundToTheBrowserKey(): void {
        $memberId = $this->activeMember('77');
        $started = $this->start();
        $this->telegramAnswers(77, $started['nonce']);

        [$status, $location] = $this->oidc->callback(['code' => 'tg-code', 'state' => $started['state']], $started['cookie'], '203.0.113.1');
        self::assertSame(303, $status);
        self::assertIsString($location);

        $exchanges = array_values(array_filter($this->http->requests, static fn(array $r): bool => $r['url'] === self::TOKEN_URL));
        self::assertCount(1, $exchanges);
        $exchange = $exchanges[0];
        self::assertSame('POST', $exchange['method']);
        self::assertSame(self::TOKEN_URL, $exchange['url']);
        self::assertSame('Basic ' . base64_encode(self::CLIENT . ':' . self::SECRET), $exchange['headers']['authorization'] ?? null);
        parse_str($exchange['body'], $form);
        self::assertSame('authorization_code', $form['grant_type']);
        self::assertSame('tg-code', $form['code']);
        self::assertSame('https://agent.example/web/telegram/callback', $form['redirect_uri']);
        parse_str((string) parse_url($started['url'], PHP_URL_QUERY), $query);
        self::assertIsString($form['code_verifier']);
        self::assertSame($query['code_challenge'], TelegramIdTokensTest::b64(hash('sha256', $form['code_verifier'], true)));

        [$status, $body, $taken] = $this->oidc->result(json_encode(['result' => substr($location, strlen('https://agent.example/?login='))], JSON_THROW_ON_ERROR), $started['cookie'], '203.0.113.1');
        self::assertTrue($taken, 'the cookie is cleared only now');
        self::assertSame(200, $status);
        self::assertSame(self::SERVER_KEY, $body['server_key']);
        self::assertFalse($body['owner']);
        self::assertIsString($body['code']);
        $grant = $this->codes->spend($body['code'], Machine::TYPE_CHAT, $started['key']->fingerprint());
        self::assertSame($memberId, $grant['memberId'] ?? null);
        self::assertSame(400, $this->result($location, $started['cookie'])[0], 'the result is taken once');
    }

    public function testAReturnWithoutTheCookieOfTheStartIsRefusedAndBurnsTheState(): void {
        $this->activeMember('77');
        $started = $this->start();
        $this->telegramAnswers(77, $started['nonce']);

        self::assertSame(400, $this->oidc->callback(['code' => 'c', 'state' => $started['state']], null, '203.0.113.1')[0]);
        self::assertSame(400, $this->oidc->callback(['code' => 'c', 'state' => $started['state']], $started['cookie'], '203.0.113.1')[0], 'the state is burnt');
        self::assertNotContains(self::TOKEN_URL, $this->http->urls(), 'no exchange without the cookie');

        $other = $this->start();
        self::assertSame(400, $this->oidc->callback(['code' => 'c', 'state' => $other['state']], $started['cookie'], '203.0.113.1')[0], 'the cookie of another start');
        self::assertSame(400, $this->oidc->callback(['code' => 'c', 'state' => 'unknown'], $started['cookie'], '203.0.113.1')[0]);
    }

    public function testTheResultNeedsTheSameCookie(): void {
        $this->activeMember('77');
        $started = $this->start();
        $this->telegramAnswers(77, $started['nonce']);
        [, $location] = $this->oidc->callback(['code' => 'c', 'state' => $started['state']], $started['cookie'], '203.0.113.1');
        self::assertIsString($location);
        self::assertSame(400, $this->result($location, 'another-cookie')[0]);
        self::assertSame(400, $this->result($location, $started['cookie'])[0], 'a wrong cookie burns the result');
    }

    public function testAnUnknownPersonIsRefused(): void {
        $started = $this->start();
        $this->telegramAnswers(999, $started['nonce']);
        [, $location] = $this->oidc->callback(['code' => 'c', 'state' => $started['state']], $started['cookie'], '203.0.113.1');
        self::assertIsString($location);
        self::assertSame([403, ['error' => 'unknown']], $this->result($location, $started['cookie']));
    }

    public function testABadTokenOrACancelIsAnError(): void {
        $this->activeMember('77');
        $started = $this->start();
        $this->telegramAnswers(77, $started['nonce'], ['aud' => '999']);
        [, $location] = $this->oidc->callback(['code' => 'c', 'state' => $started['state']], $started['cookie'], '203.0.113.1');
        self::assertIsString($location);
        self::assertSame(401, $this->result($location, $started['cookie'])[0]);

        $again = $this->start();
        [, $location] = $this->oidc->callback(['error' => 'access_denied', 'state' => $again['state']], $again['cookie'], '203.0.113.1');
        self::assertIsString($location);
        self::assertSame([401, ['error' => 'cancelled']], $this->result($location, $again['cookie']));

        $third = $this->start();
        $this->http->responses[self::TOKEN_URL] = [400, '{"error":"invalid_grant"}'];
        [, $location] = $this->oidc->callback(['code' => 'c', 'state' => $third['state']], $third['cookie'], '203.0.113.1');
        self::assertIsString($location);
        self::assertSame([502, ['error' => 'telegram']], $this->result($location, $third['cookie']));
    }

    public function testTheStateLivesTenMinutesAndStartsArePaced(): void {
        $this->activeMember('77');
        $started = $this->start();
        $this->now += 601;
        self::assertSame(400, $this->oidc->callback(['code' => 'c', 'state' => $started['state']], $started['cookie'], '203.0.113.1')[0]);

        for ($i = 0; $i < 10; $i++) {
            $this->start('203.0.113.9');
        }
        self::assertSame(429, $this->oidc->start(json_encode(['key' => DeviceKey::generate()->publicKey], JSON_THROW_ON_ERROR), '203.0.113.9')[0]);
        self::assertSame(400, $this->oidc->start('{"key":"bad"}', '203.0.113.2')[0]);
    }

    public function testAWrongCookieOrUnknownResultIsNotTaken(): void {
        $this->activeMember('77');
        $started = $this->start();
        $this->telegramAnswers(77, $started['nonce']);
        [, $location] = $this->oidc->callback(['code' => 'c', 'state' => $started['state']], $started['cookie'], '203.0.113.1');
        self::assertIsString($location);
        $id = substr($location, strlen('https://agent.example/?login='));
        self::assertFalse($this->oidc->result(json_encode(['result' => $id], JSON_THROW_ON_ERROR), 'another', '203.0.113.1')[2]);
        self::assertFalse($this->oidc->result('{"result":"x"}', $started['cookie'], '203.0.113.1')[2]);
    }
}
