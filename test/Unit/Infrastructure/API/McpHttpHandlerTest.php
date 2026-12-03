<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\API;

use Amp\ByteStream\ReadableBuffer;
use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use Amp\PHPUnit\AsyncTestCase;
use League\Uri\Http;
use Mercurius\Peer\Mcp\EventBuffer;
use Mercurius\Peer\Mcp\NetworkTools;
use OpenCCK\App\Mcp\Http\LocalLink;
use OpenCCK\App\Mcp\Http\McpOAuth;
use OpenCCK\App\Mcp\Http\McpSessions;
use OpenCCK\App\Peer\AgentListeners;
use OpenCCK\Infrastructure\API\Handler\McpHttpHandler;
use OpenCCK\Infrastructure\API\Handler\McpWellKnownHandler;
use OpenCCK\Test\Support\Json;
use OpenCCK\Test\Support\MemoryMcpOAuthRepository;

use function Amp\ByteStream\buffer;

/**
 * The entrance /mcp over Streamable HTTP: a bearer token of the sign-in, a session from initialize, the tools of the
 * network; and the documents a client of Claude reads to find how to sign in.
 *
 * spec: brief/network.md#требования-клиентов-claude-к-входу
 * spec: brief/network.md#как-устроен-вход-mcp
 */
final class McpHttpHandlerTest extends AsyncTestCase {
    private const BASE = 'https://agent.example.com';
    private const TOKEN = 'access-token-1';

    private MemoryMcpOAuthRepository $store;
    private McpOAuth $oauth;
    private AgentListeners $listeners;
    private McpHttpHandler $handler;
    private McpSessions $sessions;
    /** @var array<string, int> */
    private array $agents = ['SHA256:aa' => 5];

    protected function setUp(): void {
        parent::setUp();
        $this->store = new MemoryMcpOAuthRepository();
        $this->oauth = new McpOAuth(
            $this->store,
            self::BASE,
            fn(string $fingerprint): ?int => $this->agents[$fingerprint] ?? null,
            static fn(string $fingerprint, string $name): string => '',
            static fn(string $token): bool => false,
            fn(): int => $this->store->now,
        );
        $this->store->addToken(hash('sha256', self::TOKEN), 'access', ['clientId' => 'mcp-1', 'principal' => 5, 'fingerprint' => 'SHA256:aa', 'resource' => self::BASE . '/mcp', 'expiresAt' => $this->store->now + 3600]);
        $this->listeners = new AgentListeners();
        $this->sessions = $sessions = new McpSessions(
            static fn(int $principal, string $fingerprint, EventBuffer $events): NetworkTools => new NetworkTools(
                new LocalLink(static fn(array $r): array => [200, ['jsonrpc' => '2.0', 'id' => $r['id'] ?? null, 'result' => ['places' => []]]], static fn(string $id): ?array => null, static fn(): array => ['name' => 'Mercurius']),
                $events,
                static function (string $path): array {
                    throw new \RuntimeException('no files');
                },
                static fn(string $name, string $bytes): string => '',
                static function (float $seconds): void {},
            ),
            $this->listeners,
            fn(): int => $this->store->now,
        );
        $this->handler = new McpHttpHandler($this->oauth, $sessions, self::BASE, '1.2.3');
    }

    /**
     * @param array<array-key, mixed>|string $body
     * @param array<non-empty-string, string> $headers
     * @param non-empty-string $method
     */
    private function post(array|string $body, array $headers = [], string $method = 'POST'): Response {
        $headers += ['authorization' => 'Bearer ' . self::TOKEN, 'content-type' => 'application/json', 'accept' => 'application/json, text/event-stream'];
        $headers = array_filter($headers, static fn(string $v): bool => $v !== '');
        $text = is_string($body) ? $body : (string) json_encode($body);
        return $this->handler->handleRequest(new Request($this->createMock(Client::class), $method, Http::new(self::BASE . '/mcp'), $headers, new ReadableBuffer($text)));
    }

    /** @return array<array-key, mixed> */
    private static function json(Response $response): array {
        $body = json_decode(buffer($response->getBody()), true);
        self::assertIsArray($body);
        return $body;
    }

    private function session(): string {
        $answer = $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'claude', 'version' => '1']]]);
        self::assertSame(200, $answer->getStatus());
        $id = $answer->getHeader('mcp-session-id');
        self::assertIsString($id);
        return $id;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<array-key, mixed>
     */
    private function call(string $session, string $method, array $params = []): array {
        $answer = $this->post(['jsonrpc' => '2.0', 'id' => 7, 'method' => $method, 'params' => (object) $params], ['mcp-session-id' => $session, 'mcp-protocol-version' => '2025-06-18']);
        self::assertSame(200, $answer->getStatus());
        self::assertSame('application/json', $answer->getHeader('content-type'));
        return self::json($answer);
    }

    public function testWithoutATokenTheAnswerSaysWhereToSignIn(): void {
        foreach (['', 'Bearer wrong'] as $authorization) {
            $answer = $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'], ['authorization' => $authorization]);
            self::assertSame(401, $answer->getStatus());
            self::assertSame($this->oauth->challenge(), $answer->getHeader('www-authenticate'));
        }
    }

    public function testInitializeOpensASessionAndDeclaresTheModels(): void {
        $answer = $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-03-26']]);
        $body = self::json($answer);

        self::assertMatchesRegularExpression('~^[0-9a-f]{32}$~', (string) $answer->getHeader('mcp-session-id'));
        self::assertSame('2025-03-26', Json::at($body, 'result', 'protocolVersion'));
        self::assertSame(['version' => 1, 'catalog' => 'models_list'], Json::at($body, 'result', 'capabilities', 'experimental', 'mercurius.models'));
        self::assertSame('1.2.3', Json::at($body, 'result', 'serverInfo', 'version'));
        self::assertStringContainsString(NetworkTools::GUIDE, Json::text($body, 'result', 'instructions'), 'the client knows where each tool writes');
        $unknown = self::json($this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2099-01-01']]));
        self::assertSame('2025-11-25', Json::at($unknown, 'result', 'protocolVersion'), 'a version not known gets the newest known');
    }

    public function testTheToolsAndTheEventsOfTheKey(): void {
        $session = $this->session();
        $tools = $this->call($session, 'tools/list');
        self::assertContains('events', array_column(Json::list($tools, 'result', 'tools'), 'name'));
        self::assertContains('model_call', array_column(Json::list($tools, 'result', 'tools'), 'name'));

        $this->listeners->notify('SHA256:aa', 'TaskStatusUpdate', ['id' => 't-9', 'state' => 'TASK_STATE_COMPLETED']);
        $events = $this->call($session, 'tools/call', ['name' => 'events', 'arguments' => ['cursor' => 0]]);

        self::assertFalse(Json::at($events, 'result', 'isError') ?? true);
        self::assertStringContainsString('t-9', Json::text($events, 'result', 'content', 0, 'text'));
        self::assertSame([], $this->call($session, 'ping')['result'] ?? null);
        self::assertSame(-32601, Json::at($this->call($session, 'resources/list'), 'error', 'code'));
    }

    /**
     * spec: brief/network.md#как-устроен-вход-mcp — the journal names each call of a tool and its refusal, not its
     *       arguments: what a client did and why it failed is seen without the text it sent
     */
    public function testACallOfAToolIsInTheJournalWithoutItsArguments(): void {
        $logger = new class extends \Psr\Log\AbstractLogger {
            /** @var list<array{string, array<array-key, mixed>}> */
            public array $lines = [];

            public function log($level, string|\Stringable $message, array $context = []): void {
                $this->lines[] = [(string) $message, $context];
            }
        };
        $this->handler = new McpHttpHandler($this->oauth, $this->sessions, self::BASE, '1.2.3', $logger);

        $this->call($this->session(), 'tools/call', ['name' => 'message_send', 'arguments' => ['text' => 'secret words', 'files' => ['/etc/passwd']]]);

        self::assertCount(1, $logger->lines);
        [$message, $context] = $logger->lines[0];
        self::assertSame('MCP tool call', $message);
        self::assertSame('message_send', $context['tool'] ?? null);
        self::assertSame(5, $context['principal'] ?? null);
        self::assertTrue($context['refused'] ?? false);
        self::assertStringNotContainsString('secret words', (string) json_encode($context));
    }

    public function testFilesByPathAreNotOfThisEntrance(): void {
        $sent = $this->call($this->session(), 'tools/call', ['name' => 'message_send', 'arguments' => ['text' => 'hi', 'files' => ['/etc/passwd']]]);

        self::assertTrue(Json::at($sent, 'result', 'isError') ?? false);
    }

    public function testASessionIsNeededKnownAndOfThisKey(): void {
        $request = ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'];

        self::assertSame(400, $this->post($request)->getStatus(), 'no session');
        self::assertSame(404, $this->post($request, ['mcp-session-id' => str_repeat('0', 32)])->getStatus());
        $session = $this->session();
        $this->store->addToken(hash('sha256', 'other'), 'access', ['clientId' => 'mcp-1', 'principal' => 6, 'fingerprint' => 'SHA256:bb', 'resource' => self::BASE . '/mcp', 'expiresAt' => $this->store->now + 3600]);
        $this->agents['SHA256:bb'] = 6;
        self::assertSame(404, $this->post($request, ['mcp-session-id' => $session, 'authorization' => 'Bearer other'])->getStatus(), 'the session of another agent');
    }

    public function testAKeyNoLongerLetInGetsAChallenge(): void {
        $session = $this->session();
        unset($this->agents['SHA256:aa']);

        self::assertSame(401, $this->post(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], ['mcp-session-id' => $session])->getStatus());
    }

    public function testAVersionNotKnownOrAForeignOriginIsRefused(): void {
        $session = $this->session();
        $request = ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'];

        self::assertSame(400, $this->post($request, ['mcp-session-id' => $session, 'mcp-protocol-version' => '2024-11-05'])->getStatus());
        self::assertSame(403, $this->post($request, ['mcp-session-id' => $session, 'origin' => 'https://evil.example'])->getStatus());
        self::assertSame(200, $this->post($request, ['mcp-session-id' => $session, 'origin' => 'https://claude.ai'])->getStatus());
        self::assertSame(200, $this->post($request, ['mcp-session-id' => $session, 'origin' => self::BASE])->getStatus());
    }

    public function testANotificationIsAcceptedWithoutAnAnswer(): void {
        $answer = $this->post(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], ['mcp-session-id' => $this->session()]);

        self::assertSame(202, $answer->getStatus());
        self::assertSame('', buffer($answer->getBody()));
    }

    public function testABrokenOrBatchedOrHugeBodyIsRefused(): void {
        $session = $this->session();

        self::assertSame(-32700, Json::at(self::json($this->post('{', ['mcp-session-id' => $session])), 'error', 'code'));
        self::assertSame(400, $this->post([['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']], ['mcp-session-id' => $session])->getStatus());
        self::assertSame(413, $this->post(str_repeat(' ', McpHttpHandler::BODY_MAX + 1), ['mcp-session-id' => $session])->getStatus());
    }

    public function testGetIsNotServedAndDeleteClosesTheSession(): void {
        $session = $this->session();

        self::assertSame(405, $this->post('', ['mcp-session-id' => $session], 'GET')->getStatus());
        self::assertSame(204, $this->post('', ['mcp-session-id' => $session], 'DELETE')->getStatus());
        self::assertSame(404, $this->post(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping'], ['mcp-session-id' => $session])->getStatus());
    }

    public function testTheDocumentsOfTheSignIn(): void {
        $known = new McpWellKnownHandler($this->oauth);
        $get = fn(string $path): Response => $known->handleRequest(new Request($this->createMock(Client::class), 'GET', Http::new(self::BASE . $path)));

        foreach (['/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource/mcp'] as $path) {
            self::assertSame($this->oauth->metadataResource(), self::json($get($path)), $path);
        }
        self::assertSame($this->oauth->metadataServer(), self::json($get('/.well-known/oauth-authorization-server')));
        self::assertSame(404, $get('/.well-known/oauth-authorization-server/other')->getStatus());
    }

    public function testRegistrationTakesJsonAndTheTokenEndpointAForm(): void {
        $known = new McpWellKnownHandler($this->oauth);
        $post = fn(string $path, string $type, string $body): Response => $known->handleRequest(new Request($this->createMock(Client::class), 'POST', Http::new(self::BASE . $path), ['content-type' => $type], new ReadableBuffer($body)));

        $registered = $post('/mcp/register', 'application/json', (string) json_encode(['client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']]));
        self::assertSame(201, $registered->getStatus());
        self::assertIsString(self::json($registered)['client_id'] ?? null);
        self::assertSame(400, $post('/mcp/register', 'application/json', 'not json')->getStatus());

        $token = $post('/mcp/token', 'application/x-www-form-urlencoded', 'grant_type=authorization_code&code=nope&client_id=x&redirect_uri=y&code_verifier=z');
        self::assertSame(400, $token->getStatus());
        self::assertSame('invalid_grant', self::json($token)['error'] ?? null);
        self::assertSame('no-store', $token->getHeader('cache-control'));
        self::assertSame(413, $post('/mcp/token', 'application/x-www-form-urlencoded', str_repeat('a', McpWellKnownHandler::BODY_MAX + 1))->getStatus());
    }
}
