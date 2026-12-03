<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Mcp\Http;

use Mercurius\Peer\AgentIdentity;
use OpenCCK\App\Mcp\Http\LoginSignature;
use OpenCCK\App\Mcp\Http\McpOAuth;
use OpenCCK\Test\Support\MemoryMcpOAuthRepository;
use PHPUnit\Framework\TestCase;

/**
 * The authorization server of the MCP entrance: a client registers a redirect of Claude, the page signs the phrase
 * with the key of the agent, the code turns into tokens once, the token stays good while the key is let in.
 *
 * spec: brief/network.md#как-устроен-вход-mcp
 * spec: brief/network.md#требования-клиентов-claude-к-входу
 */
final class McpOAuthTest extends TestCase {
    private const BASE = 'https://agent.example.com';
    private const TOKEN = 'entrance-token-1';
    private const CALLBACK = 'https://claude.ai/api/mcp/auth_callback';
    private const VERIFIER = 'a-verifier-of-pkce-long-enough-0123456789abcdef';

    private MemoryMcpOAuthRepository $store;
    private McpOAuth $oauth;
    private AgentIdentity $key;
    /** @var array<string, int> fingerprint → principal */
    private array $agents = [];
    /** @var list<string> */
    private array $knocks = [];

    protected function setUp(): void {
        $this->store = new MemoryMcpOAuthRepository();
        $this->key = AgentIdentity::generate();
        $this->agents[$this->key->fingerprint()] = 41;
        $this->oauth = new McpOAuth(
            $this->store,
            self::BASE,
            fn(string $fingerprint): ?int => $this->agents[$fingerprint] ?? null,
            function (string $fingerprint, string $name): string {
                $this->knocks[] = $fingerprint . ' ' . $name;
                return 'waits for the owner';
            },
            static fn(string $token): bool => hash_equals(self::TOKEN, $token),
            fn(): int => $this->store->now,
        );
    }

    private function client(string $redirect = self::CALLBACK): string {
        [$status, $body] = $this->oauth->register(['client_name' => 'Claude', 'redirect_uris' => [$redirect]]);
        self::assertSame(201, $status, (string) json_encode($body));
        return self::text($body['client_id'] ?? null);
    }

    private static function challenge(string $verifier = self::VERIFIER): string {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /**
     * @param array<string, string> $more
     * @return array<string, string>
     */
    private static function query(string $client, array $more = []): array {
        return $more + ['response_type' => 'code', 'client_id' => $client, 'redirect_uri' => self::CALLBACK, 'state' => 'st', 'code_challenge' => self::challenge(), 'code_challenge_method' => 'S256', 'resource' => self::BASE . '/mcp', 'scope' => 'mcp'];
    }

    private function nonce(string $client): string {
        $login = $this->oauth->authorize(self::query($client));
        return self::text($login['nonce'] ?? null);
    }

    /** The signature a browser makes: r||s, not DER. */
    private static function raw(AgentIdentity $key, string $data): string {
        $der = (string) base64_decode($key->sign($data), true);
        $at = 2;
        $parts = [];
        for ($i = 0; $i < 2; $i++) {
            $length = ord($der[$at + 1]);
            $parts[] = str_pad(ltrim(substr($der, $at + 2, $length), "\0"), 32, "\0", STR_PAD_LEFT);
            $at += 2 + $length;
        }
        return base64_encode(implode('', $parts));
    }

    private static function spki(AgentIdentity $key): string {
        return (string) preg_replace('~-----[^-]+-----|\s+~', '', $key->publicKey);
    }

    /** @return array<string, string> */
    private function signIn(string $nonce, string $client, ?AgentIdentity $key = null, string $token = self::TOKEN, string $base = self::BASE): array {
        $key ??= $this->key;
        return $this->oauth->signIn($nonce, $token, self::spki($key), self::raw($key, LoginSignature::data($nonce, $base, $client)), 'browser', '203.0.113.5');
    }

    /** @param array<string, string> $answer */
    private static function url(array $answer): string {
        return self::text($answer['url'] ?? null);
    }

    private static function codeIn(string $url): string {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        return self::text($query['code'] ?? null);
    }

    private static function text(mixed $value): string {
        self::assertIsString($value);
        return $value;
    }

    /** @return array{access: string, refresh: string} */
    private function tokens(): array {
        $client = $this->client();
        $done = $this->signIn($this->nonce($client), $client);
        self::assertSame('redirect', $done['status'], (string) json_encode($done));
        [$status, $body] = $this->oauth->token(['grant_type' => 'authorization_code', 'code' => self::codeIn(self::url($done)), 'redirect_uri' => self::CALLBACK, 'client_id' => $client, 'code_verifier' => self::VERIFIER, 'resource' => self::BASE . '/mcp']);
        self::assertSame(200, $status, (string) json_encode($body));
        return ['access' => self::text($body['access_token'] ?? null), 'refresh' => self::text($body['refresh_token'] ?? null)];
    }

    public function testTheMetadataNamesTheEntrance(): void {
        self::assertSame(['resource' => self::BASE . '/mcp', 'authorization_servers' => [self::BASE], 'scopes_supported' => ['mcp'], 'bearer_methods_supported' => ['header']], $this->oauth->metadataResource());
        $server = $this->oauth->metadataServer();
        self::assertSame(['S256'], $server['code_challenge_methods_supported'] ?? null);
        self::assertSame(['none'], $server['token_endpoint_auth_methods_supported'] ?? null);
        self::assertSame(self::BASE . '/mcp/register', $server['registration_endpoint'] ?? null);
        self::assertSame('Bearer resource_metadata="' . self::BASE . '/.well-known/oauth-protected-resource/mcp", scope="mcp"', $this->oauth->challenge());
    }

    public function testRegistrationTakesOnlyRedirectsOfClaudeAndThisComputer(): void {
        $this->client();
        $this->client('http://localhost:3118/callback');
        $this->client('http://127.0.0.1/callback');
        foreach (['https://evil.example/cb', 'javascript:alert(1)', 'http://claude.ai/api/mcp/auth_callback', 'https://claude.ai.evil.example/api/mcp/auth_callback'] as $bad) {
            self::assertSame(400, $this->oauth->register(['redirect_uris' => [$bad]])[0], $bad);
        }
        self::assertSame(400, $this->oauth->register(['redirect_uris' => []])[0]);
    }

    public function testRegistrationHasALimitPerHour(): void {
        for ($i = 0; $i < 20; $i++) {
            $this->client();
        }
        self::assertSame(429, $this->oauth->register(['redirect_uris' => [self::CALLBACK]])[0]);
    }

    public function testAuthorizeNeedsAKnownRedirectS256AndThisResource(): void {
        $client = $this->client();

        $foreign = $this->oauth->authorize(self::query($client, ['redirect_uri' => 'https://evil.example/cb']));
        self::assertSame('error', $foreign['status'], 'a redirect not registered is not followed');
        self::assertSame('error', $this->oauth->authorize(self::query('nobody'))['status']);
        $plain = $this->oauth->authorize(self::query($client, ['code_challenge_method' => 'plain']));
        self::assertSame('redirect', $plain['status']);
        self::assertStringContainsString('error=invalid_request', self::url($plain));
        self::assertStringContainsString('state=st', self::url($plain));
        $other = $this->oauth->authorize(self::query($client, ['resource' => 'https://other.example/mcp']));
        self::assertStringContainsString('error=invalid_target', self::url($other));
        self::assertSame('login', $this->oauth->authorize(self::query($client, ['redirect_uri' => self::CALLBACK, 'resource' => self::BASE . '/mcp/']))['status'], 'a slash at the end is the same resource');
    }

    public function testAKnownKeyGetsACodeAndTheCodeTokensThatOpenTheEntrance(): void {
        $tokens = $this->tokens();

        self::assertSame(['principal' => 41, 'fingerprint' => $this->key->fingerprint()], $this->oauth->bearer('Bearer ' . $tokens['access']));
        self::assertNull($this->oauth->bearer('Bearer nope'));
        self::assertNull($this->oauth->bearer($tokens['access']), 'only as a bearer');
        self::assertSame([], $this->store->logins, 'the sign-in is done');
        foreach (array_keys($this->store->tokens) as $hash) {
            self::assertNotSame($tokens['access'], $hash, 'only hashes are kept');
        }
    }

    public function testTheRedirectCarriesTheCodeAndTheState(): void {
        $client = $this->client();
        $done = $this->signIn($this->nonce($client), $client);

        self::assertStringStartsWith(self::CALLBACK . '?code=', self::url($done));
        self::assertStringEndsWith('&state=st', self::url($done));
    }

    public function testAnUnknownKeyKnocksAndTheSameSignInGoesOnOnceLetIn(): void {
        $client = $this->client();
        $nonce = $this->nonce($client);
        $stranger = AgentIdentity::generate();

        self::assertSame('wait', $this->signIn($nonce, $client, $stranger)['status']);
        self::assertSame([$stranger->fingerprint() . ' browser'], $this->knocks);
        self::assertSame('wait', $this->oauth->waitState($nonce)['status']);
        $this->agents[$stranger->fingerprint()] = 42;

        self::assertSame('redirect', $this->oauth->waitState($nonce)['status']);
        self::assertCount(1, $this->knocks, 'the owner is asked once');
    }

    public function testASignatureForAnotherInstanceOrAnotherClientIsRefused(): void {
        $client = $this->client();
        $other = $this->client();

        self::assertSame('error', $this->signIn($this->nonce($client), $client, base: 'https://other.example.com')['status']);
        $nonce = $this->nonce($client);
        self::assertSame('error', $this->oauth->signIn($nonce, self::TOKEN, self::spki($this->key), self::raw($this->key, LoginSignature::data($nonce, self::BASE, $other)), '', '203.0.113.5')['status']);
        self::assertSame('error', $this->signIn('no-such-nonce', $client)['status']);
    }

    public function testWrongEntranceTokensPauseTheAddress(): void {
        $client = $this->client();
        for ($i = 0; $i < 5; $i++) {
            self::assertSame('error', $this->signIn($this->nonce($client), $client, token: 'wrong-' . $i)['status']);
        }

        self::assertSame('error', $this->signIn($this->nonce($client), $client)['status'], 'paused even with the right token');
        $this->store->now += 901;
        self::assertSame('redirect', $this->signIn($this->nonce($client), $client)['status']);
    }

    public function testACodeIsUsedOnceAndChecksTheVerifierTheClientAndTheRedirect(): void {
        $client = $this->client();
        $code = function () use ($client): string {
            return self::codeIn(self::url($this->signIn($this->nonce($client), $client)));
        };
        $form = ['grant_type' => 'authorization_code', 'redirect_uri' => self::CALLBACK, 'client_id' => $client, 'code_verifier' => self::VERIFIER];

        $one = $code();
        self::assertSame(400, $this->oauth->token(['code_verifier' => 'wrong'] + ['code' => $one] + $form)[0]);
        self::assertSame(['error' => 'invalid_grant'], array_intersect_key($this->oauth->token(['code' => $one] + $form)[1], ['error' => 1]), 'a code is burnt by a wrong try');
        self::assertSame(400, $this->oauth->token(['code' => $code(), 'client_id' => 'another'] + $form)[0]);
        self::assertSame(400, $this->oauth->token(['code' => $code(), 'redirect_uri' => 'http://localhost/cb'] + $form)[0]);
        self::assertSame(400, $this->oauth->token(['code' => $code(), 'resource' => 'https://other.example/mcp'] + $form)[0]);
        $late = $code();
        $this->store->now += 61;
        self::assertSame(400, $this->oauth->token(['code' => $late] + $form)[0], 'a code lives a minute');
        self::assertSame(400, $this->oauth->token(['grant_type' => 'password'])[0]);
    }

    public function testARefreshTokenIsUsedOnceAndGivesANewPair(): void {
        $tokens = $this->tokens();
        $client = array_key_first($this->store->clients);

        [$status, $body] = $this->oauth->token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh'], 'client_id' => $client]);
        self::assertSame(200, $status);
        self::assertNotSame($tokens['refresh'], $body['refresh_token'] ?? null);
        self::assertSame(3600, $body['expires_in'] ?? null);
        self::assertSame(['error' => 'invalid_grant'], array_intersect_key($this->oauth->token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh'], 'client_id' => $client])[1], ['error' => 1]));
    }

    public function testAnAccessTokenLivesAnHour(): void {
        $tokens = $this->tokens();
        $this->store->now += 3601;

        self::assertNull($this->oauth->bearer('Bearer ' . $tokens['access']));
    }

    public function testAKeyNoLongerLetInLosesItsTokens(): void {
        $tokens = $this->tokens();
        unset($this->agents[$this->key->fingerprint()]);

        self::assertNull($this->oauth->bearer('Bearer ' . $tokens['access']));
        self::assertSame(400, $this->oauth->token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh']])[0]);
    }
}
