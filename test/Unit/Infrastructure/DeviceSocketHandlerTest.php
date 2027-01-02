<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure;

use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\SocketHttpServer;
use Amp\PHPUnit\AsyncTestCase;
use Amp\Socket\InternetAddress;
use Amp\Websocket\Client\WebsocketConnection;
use Amp\Websocket\Client\WebsocketHandshake;
use Amp\Websocket\Server\Websocket;
use Mercurius\Device\DeviceKey;
use Mercurius\Device\Handshake;
use Mercurius\Device\LinkParams;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use OpenCCK\App\Api\WsApiGateway;
use OpenCCK\App\Api\WsApiKeys;
use OpenCCK\App\Machine\DeviceChat;
use OpenCCK\App\Machine\DeviceEndpoint;
use OpenCCK\App\Machine\EnrollCode;
use OpenCCK\App\Machine\HandshakeLimiter;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Infrastructure\API\Handler\DeviceSocketHandler;
use OpenCCK\Test\Support\InMemoryApiKeyRepository;
use OpenCCK\Test\Support\InMemoryMachineRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use Psr\Log\NullLogger;

use function Amp\delay;
use function Amp\Websocket\Client\connect;

/**
 * A desktop client over a real WebSocket: it signs in with a code, stays connected and is served — the path of the
 * entrance, the handler and the session together, as on a server.
 *
 * spec: brief/connections.md#вход-клиента-без-мессенджеров
 */
final class DeviceSocketHandlerTest extends AsyncTestCase {
    private SocketHttpServer $http;
    private MachineHub $hub;
    /** @var list<IncomingMessage> */
    private array $messages = [];

    protected function tearDown(): void {
        $this->http->stop();
        parent::tearDown();
    }

    public function testADesktopClientStaysConnectedAndIsServed(): void {
        $members = new InMemoryMemberRepository();
        $agentOwner = $members->ensureAgentOwner('telegram', '42', 'Owner');
        $machines = new InMemoryMachineRepository();
        $codes = new EnrollCode($machines);
        $this->hub = new MachineHub();
        $instanceKey = DeviceKey::generate();
        $chat = new DeviceChat($members, $machines, new NullLogger());
        $wsMessenger = new WebsocketMessenger();
        // something waits in the private chat before the device connects, as the news of its sign-in does
        $wsMessenger->send(new \Mercurius\Messenger\OutgoingMessage('ws:p' . $agentOwner->id, 'waiting'));
        $chat->useGateway(new WsApiGateway(
            $wsMessenger,
            new WsApiKeys(new InMemoryApiKeyRepository(), $members),
            function (IncomingMessage $m): void {
                $this->messages[] = $m;
            },
            static fn(IncomingCallback $c) => null,
        ));

        $this->http = SocketHttpServer::createForDirectAccess(new NullLogger());
        $this->http->expose('127.0.0.1:0');
        $this->http->start(
            new Websocket($this->http, new NullLogger(), $acceptor = new class() implements \Amp\Websocket\Server\WebsocketAcceptor {
                public ?DeviceSocketHandler $inner = null;

                public function handleHandshake(\Amp\Http\Server\Request $request): \Amp\Http\Server\Response {
                    return $this->inner?->handleHandshake($request) ?? new \Amp\Http\Server\Response(500);
                }
            }, $client = new class() implements \Amp\Websocket\Server\WebsocketClientHandler {
                public ?DeviceSocketHandler $inner = null;

                public function handleClient(\Amp\Websocket\WebsocketClient $client, \Amp\Http\Server\Request $request, \Amp\Http\Server\Response $response): void {
                    $this->inner?->handleClient($client, $request, $response);
                }
            }, clientFactory: new \Amp\Websocket\Server\Rfc6455ClientFactory(
                heartbeatQueue: new \Amp\Websocket\PeriodicHeartbeatQueue(heartbeatPeriod: 10, queuedPingLimit: 3),
                rateLimit: DeviceSocketHandler::rateLimit(),
                parserFactory: new \Amp\Websocket\Parser\Rfc6455ParserFactory(messageSizeLimit: LinkParams::MAX_TEXT + \Mercurius\Device\Frame::HEADER, frameSizeLimit: LinkParams::MAX_TEXT + \Mercurius\Device\Frame::HEADER),
            )),
            new DefaultErrorHandler(),
        );
        $address = $this->http->getServers()[0]->getAddress();
        self::assertInstanceOf(InternetAddress::class, $address);
        $base = 'http://127.0.0.1:' . $address->getPort();
        $entrance = new DeviceEndpoint($machines, $codes, $this->hub, $instanceKey, Handshake::audience($base), new LinkParams(),
            static fn(int $id): bool => $id === $agentOwner->id, static fn(Machine $m) => null, static fn(Machine $m) => null, new NullLogger(), chat: $chat);
        $acceptor->inner = $client->inner = new DeviceSocketHandler($entrance, $this->hub, new HandshakeLimiter(), new LinkParams(), $log = new \OpenCCK\Test\Support\RecordingLogger(), chat: $chat);

        $ws = connect((new WebsocketHandshake('ws://127.0.0.1:' . $address->getPort() . '/connect/ws'))->withHeader('Sec-WebSocket-Protocol', Handshake::SUBPROTOCOL));
        $device = DeviceKey::generate();
        $ready = $this->signIn($ws, $device, $instanceKey, Handshake::audience($base), $codes->issue($agentOwner->id, null, 'ws:p' . $agentOwner->id, null, Machine::TYPE_CHAT));
        self::assertSame('ready', $ready['type'] ?? null);
        self::assertIsString($ready['device'] ?? null);
        $id = (int) $ready['device'];

        delay(0.2);
        $ws->sendText(json_encode(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'chat.send', 'params' => ['type' => 'projects']], JSON_THROW_ON_ERROR));
        $ws->sendText(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'chat.send', 'params' => ['type' => 'message', 'text' => 'hi']], JSON_THROW_ON_ERROR));
        $frames = [];
        do {
            $reply = $this->read($ws);
            $frames[] = $reply;
        } while (($reply['id'] ?? null) !== 1 && count($frames) < 10);
        delay(0.1);

        self::assertSame(['jsonrpc' => '2.0', 'id' => 1, 'result' => true], $reply);
        $types = array_map(static fn(array $f): mixed => is_array($f['params'] ?? null) ? ($f['params']['type'] ?? null) : null, $frames);
        self::assertSame('message', $types[0], 'what waited in the chat comes first');
        self::assertContains('ack', $types);
        self::assertCount(1, $this->messages);
        self::assertTrue($this->hub->online($id), 'still connected after a request');

        // spec: brief/connections.md#окно-потока-файла — more than the hundred frames and the megabyte of the library in a second
        $started = microtime(true);
        for ($i = 0; $i < 300; $i++) {
            $ws->sendText(json_encode(['jsonrpc' => '2.0', 'method' => 'nothing', 'params' => str_repeat('x', 10_000)], JSON_THROW_ON_ERROR));
        }
        $ws->sendText(json_encode(['jsonrpc' => '2.0', 'id' => 99, 'method' => 'chat.send', 'params' => ['type' => 'projects']], JSON_THROW_ON_ERROR));
        do {
            $reply = $this->read($ws);
        } while (($reply['id'] ?? null) !== 99);
        self::assertLessThan(1.5, microtime(true) - $started);
        $ws->close();
        delay(0.1);

        // spec: brief/connections.md#причина-потери-связи — a word and numbers: no address, no text of an error
        $ended = array_values(array_filter($log->records, static fn(array $r): bool => $r['message'] === 'Machine disconnected'))[0]['context'] ?? [];
        self::assertSame(['machine', 'type', 'reason', 'by', 'code', 'age', 'idle'], array_keys($ended));
        self::assertSame([$id, Machine::TYPE_CHAT, 'peer', 'peer', 1000], [$ended['machine'], $ended['type'], $ended['reason'], $ended['by'], $ended['code']]);
    }

    /** @return array<string, mixed> */
    private function signIn(WebsocketConnection $ws, DeviceKey $device, DeviceKey $server, string $audience, string $code): array {
        $nonce = base64_encode(random_bytes(32));
        $ws->sendText(json_encode(['type' => 'hello', 'protocol' => ['min' => 1, 'max' => 1], 'client' => 'mercurius-desktop/test', 'role' => 'chat',
            'key' => $device->publicKey, 'nonce' => $nonce, 'info' => ['os' => 'linux', 'arch' => 'amd64', 'host' => 'pc', 'user' => 'me'], 'capabilities' => [], 'enroll' => $code], JSON_THROW_ON_ERROR));
        $challenge = $this->read($ws);
        $serverNonce = $challenge['nonce'] ?? null;
        self::assertIsString($serverNonce);
        $ws->sendText(json_encode(['type' => 'auth', 'signature' => $device->sign(Handshake::clientData($audience, $serverNonce, $nonce, $server->fingerprint()))], JSON_THROW_ON_ERROR));
        return $this->read($ws);
    }

    /** @return array<string, mixed> */
    private function read(WebsocketConnection $ws): array {
        $m = $ws->receive(new \Amp\TimeoutCancellation(5));
        self::assertNotNull($m, 'the connection closed');
        $v = json_decode($m->buffer(), true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($v);
        /** @var array<string, mixed> $v */
        return $v;
    }
}
