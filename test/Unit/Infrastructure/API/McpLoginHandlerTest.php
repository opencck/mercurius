<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\API;

use Amp\ByteStream\ReadableBuffer;
use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use Amp\PHPUnit\AsyncTestCase;
use League\Uri\Http;
use Mercurius\Peer\AgentIdentity;
use OpenCCK\App\Mcp\Http\LoginSignature;
use OpenCCK\App\Mcp\Http\McpOAuth;
use OpenCCK\Infrastructure\API\Handler\McpLoginHandler;
use OpenCCK\Test\Support\MemoryMcpOAuthRepository;
use OpenCCK\Test\Support\WebCryptoSignature;

use function Amp\ByteStream\buffer;

/**
 * The sign-in page of the MCP entrance: locked down by its headers, no script but its own, the redirect only to a
 * known callback, the signature and the waiting by JSON.
 *
 * spec: brief/network.md#как-устроен-вход-mcp
 */
final class McpLoginHandlerTest extends AsyncTestCase {
    private const BASE = 'https://agent.example.com';
    private const CALLBACK = 'https://claude.ai/api/mcp/auth_callback';
    private const CSP = "default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'";

    private MemoryMcpOAuthRepository $store;
    private McpLoginHandler $handler;
    /** @var array<string, int> */
    private array $agents = [];
    private string $client = '';

    protected function setUp(): void {
        parent::setUp();
        $this->store = new MemoryMcpOAuthRepository();
        $oauth = new McpOAuth(
            $this->store,
            self::BASE,
            fn(string $fingerprint): ?int => $this->agents[$fingerprint] ?? null,
            static fn(string $fingerprint, string $name): string => 'asked',
            static fn(string $token): bool => $token === 'entrance',
            fn(): int => $this->store->now,
        );
        $this->handler = new McpLoginHandler($oauth);
        $client = $oauth->register(['client_name' => '<b>Claude</b>', 'redirect_uris' => [self::CALLBACK]])[1]['client_id'] ?? null;
        self::assertIsString($client);
        $this->client = $client;
    }

    /** @param array<string, string> $more */
    private function authorize(array $more = []): Response {
        $query = http_build_query($more + ['response_type' => 'code', 'client_id' => $this->client, 'redirect_uri' => self::CALLBACK, 'state' => 'st', 'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256']);
        return $this->handler->handleRequest(new Request($this->createMock(Client::class), 'GET', Http::new(self::BASE . '/mcp/authorize?' . $query)));
    }

    private function nonce(): string {
        preg_match('~"nonce":"([0-9a-f]+)"~', buffer($this->authorize()->getBody()), $match);
        self::assertNotSame('', $match[1] ?? '');
        return $match[1] ?? '';
    }

    private function post(string $body): Response {
        return $this->handler->handleRequest(new Request($this->createMock(Client::class), 'POST', Http::new(self::BASE . '/mcp/login'), ['content-type' => 'application/json'], new ReadableBuffer($body)));
    }

    /** @return array<array-key, mixed> */
    private static function json(Response $response): array {
        $body = json_decode(buffer($response->getBody()), true);
        self::assertIsArray($body);
        return $body;
    }

    /** @param array<array-key, mixed> $body */
    private static function redirect(array $body): string {
        $redirect = $body['redirect'] ?? null;
        self::assertIsString($redirect, (string) json_encode($body));
        return $redirect;
    }

    private function signIn(AgentIdentity $key, string $nonce): Response {
        return $this->post((string) json_encode([
            'nonce' => $nonce,
            'token' => 'entrance',
            'key' => WebCryptoSignature::spki($key),
            'signature' => WebCryptoSignature::raw($key, LoginSignature::data($nonce, self::BASE, $this->client)),
            'name' => 'browser',
        ]));
    }

    public function testThePageIsLockedDownAndEscapesWhatTheClientGave(): void {
        $page = $this->authorize();
        $html = buffer($page->getBody());

        self::assertSame(200, $page->getStatus());
        self::assertSame(self::CSP, $page->getHeader('content-security-policy'));
        self::assertSame('DENY', $page->getHeader('x-frame-options'));
        self::assertSame('no-referrer', $page->getHeader('referrer-policy'));
        self::assertSame('no-store', $page->getHeader('cache-control'));
        self::assertStringContainsString('<script src="/mcp/login.js"></script>', $html);
        self::assertStringNotContainsString('<b>Claude</b>', $html, 'the name of a client is text, not markup');
        preg_match('~<script type="application/json" id="login">(.+?)</script>~s', $html, $data);
        $login = json_decode($data[1] ?? '', true);
        self::assertIsArray($login);
        self::assertSame($this->client, $login['client'] ?? null);
        self::assertSame(self::BASE, $login['base'] ?? null);
    }

    public function testAnErrorBeforeTheRedirectIsKnownStaysOnThePage(): void {
        $page = $this->authorize(['redirect_uri' => 'https://evil.example/cb']);

        self::assertSame(400, $page->getStatus());
        self::assertFalse($page->hasHeader('location'));
        self::assertSame(self::CSP, $page->getHeader('content-security-policy'));
    }

    public function testAnErrorAfterTheRedirectIsKnownGoesBackToTheClient(): void {
        $back = $this->authorize(['code_challenge_method' => 'plain']);

        self::assertSame(302, $back->getStatus());
        self::assertStringStartsWith(self::CALLBACK . '?error=invalid_request', (string) $back->getHeader('location'));
    }

    public function testAKnownKeyIsSentBackWithACode(): void {
        $key = AgentIdentity::generate();
        $this->agents[$key->fingerprint()] = 7;

        $answer = $this->signIn($key, $this->nonce());

        self::assertSame(200, $answer->getStatus());
        self::assertSame('no-store', $answer->getHeader('cache-control'));
        self::assertStringStartsWith(self::CALLBACK . '?code=', self::redirect(self::json($answer)));
    }

    public function testAnUnknownKeyWaitsAndThePageAsksAgain(): void {
        $key = AgentIdentity::generate();
        $nonce = $this->nonce();

        self::assertSame(['wait' => true], self::json($this->signIn($key, $nonce)));
        $state = fn(): Response => $this->handler->handleRequest(new Request($this->createMock(Client::class), 'GET', Http::new(self::BASE . '/mcp/login/state?nonce=' . $nonce)));
        self::assertSame(['wait' => true], self::json($state()));
        $this->agents[$key->fingerprint()] = 8;
        self::assertStringStartsWith(self::CALLBACK . '?code=', self::redirect(self::json($state())));
    }

    public function testAWrongSignInSaysWhyInTheLanguageOfTheAgent(): void {
        $answer = $this->post((string) json_encode(['nonce' => $this->nonce(), 'token' => 'wrong', 'key' => '', 'signature' => '', 'name' => '']));

        self::assertSame(400, $answer->getStatus());
        $body = self::json($answer);
        self::assertSame('bad_token', $body['error'] ?? null);
        self::assertIsString($body['message'] ?? null);
        self::assertNotSame('', $body['message']);
    }

    public function testABodyOverSixteenKilobytesOrNotJsonIsRefused(): void {
        self::assertSame(413, $this->post(str_repeat('a', 16 * 1024 + 1))->getStatus());
        self::assertSame(400, $this->post('not json')->getStatus());
    }

    public function testTheScriptIsServedByTheSameHandler(): void {
        $script = $this->handler->handleRequest(new Request($this->createMock(Client::class), 'GET', Http::new(self::BASE . '/mcp/login.js')));

        self::assertSame(200, $script->getStatus());
        self::assertSame('text/javascript; charset=utf-8', $script->getHeader('content-type'));
        self::assertStringContainsString('crypto.subtle', buffer($script->getBody()));
    }
}
