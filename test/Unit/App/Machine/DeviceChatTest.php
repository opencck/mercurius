<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Machine;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Device\LinkParams;
use Mercurius\Device\RpcError;
use Mercurius\Device\Session;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\OutgoingMessage;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use OpenCCK\App\Api\WsApiGateway;
use OpenCCK\App\Api\WsApiKeys;
use OpenCCK\App\Machine\DeviceChat;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Test\Support\InMemoryApiKeyRepository;
use OpenCCK\Test\Support\InMemoryMachineRepository;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\MemoryDeviceTransport;
use Psr\Log\NullLogger;

use function Amp\async;
use function Amp\delay;

/**
 * A desktop client that came in over /connect/ws talks to the agent through the same WebSocket API as a client with a
 * key: frames of the agent come as `chat.frame`, frames of the client go as `chat.send`.
 *
 * spec: brief/connections.md#вход-клиента-без-мессенджеров
 */
final class DeviceChatTest extends AsyncTestCase {
    private InMemoryMemberRepository $members;
    private InMemoryMachineRepository $machines;
    private WebsocketMessenger $messenger;
    private DeviceChat $chat;
    private Member $agentOwner;
    /** @var list<IncomingMessage> */
    private array $messages = [];
    /** @var list<IncomingCallback> */
    private array $presses = [];
    /** @var list<array{string, mixed}> what the device heard */
    private array $heard = [];

    protected function setUp(): void {
        parent::setUp();
        $this->members = new InMemoryMemberRepository();
        $this->agentOwner = $this->members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->machines = new InMemoryMachineRepository();
        $this->messenger = new WebsocketMessenger();
        $gateway = new WsApiGateway(
            $this->messenger,
            new WsApiKeys(new InMemoryApiKeyRepository(), $this->members),
            function (IncomingMessage $m): void {
                $this->messages[] = $m;
            },
            function (IncomingCallback $c): void {
                $this->presses[] = $c;
            },
            static fn(Member $sender, string $what): ?array => $what === 'projects' ? [['id' => 1, 'name' => 'Site']] : null,
        );
        $this->chat = new DeviceChat($this->members, $this->machines, new NullLogger());
        $this->chat->useGateway($gateway);
        $this->heard = [];
    }

    private function device(int $member = 0): Machine {
        return $this->machines->add($member === 0 ? $this->agentOwner->id : $member, null, 'desk', Machine::TYPE_CHAT, 'SHA256:' . bin2hex(random_bytes(32)), 'k', ['os' => 'windows', 'arch' => 'amd64', 'host' => 'desk', 'user' => 'me'], Machine::ACTIVE, 'ws:p1', null);
    }

    /** @return array{Session, Session} [the server side, the device side] */
    private function link(Machine $device): array {
        [$serverEnd, $deviceEnd] = MemoryDeviceTransport::pair();
        $server = new Session($serverEnd, new LinkParams(), $this->chat->handler($device));
        $client = new Session($deviceEnd, new LinkParams(), function (string $method, mixed $params, Session $s): mixed {
            $this->heard[] = [$method, $params];
            return null;
        });
        async($server->run(...))->ignore();
        async($client->run(...))->ignore();
        return [$server, $client];
    }

    public function testTheAgentsMessageReachesTheDevice(): void {
        $device = $this->device();
        [$server] = $this->link($device);
        self::assertTrue($this->chat->open($device, $server));

        $this->messenger->send(new OutgoingMessage('ws:p' . $this->agentOwner->id, 'hello from the agent'));
        delay(0.05);

        $first = $this->heard[0] ?? null;
        self::assertNotNull($first);
        [$method, $frame] = $first;
        self::assertSame('chat.frame', $method);
        self::assertIsArray($frame);
        self::assertSame(['message', 'hello from the agent'], [$frame['type'] ?? null, $frame['text'] ?? null]);
    }

    public function testTheDevicesMessageGoesToTheAgentAsTheAgentOwner(): void {
        $device = $this->device();
        [$server, $client] = $this->link($device);
        $this->chat->open($device, $server);

        self::assertTrue($client->request('chat.send', ['type' => 'message', 'text' => 'hi']));

        self::assertCount(1, $this->messages);
        self::assertSame(['hi', 'p' . $this->agentOwner->id], [$this->messages[0]->text, $this->messages[0]->userId]);
    }

    public function testAPressOfTheDeviceGoesToTheAgent(): void {
        $device = $this->device();
        [$server, $client] = $this->link($device);
        $this->chat->open($device, $server);

        $client->request('chat.send', ['type' => 'callback', 'data' => 'ok:1', 'message_id' => 'm1']);

        self::assertCount(1, $this->presses);
        self::assertSame('ok:1', $this->presses[0]->data);
    }

    public function testListsAnswerThroughTheSameFrame(): void {
        $device = $this->device();
        [$server, $client] = $this->link($device);
        $this->chat->open($device, $server);

        $client->request('chat.send', ['type' => 'projects']);
        delay(0.05);

        self::assertSame(['chat.frame', ['type' => 'projects', 'items' => [['id' => 1, 'name' => 'Site']]]], $this->heard[0] ?? null);
    }

    public function testARevokedDeviceIsNotHeard(): void {
        $device = $this->device();
        [$server, $client] = $this->link($device);
        $this->chat->open($device, $server);
        $this->machines->setStatus($device->id, Machine::REVOKED);

        try {
            $client->request('chat.send', ['type' => 'message', 'text' => 'still here?'], 1.0);
            self::fail('a revoked device is answered');
        } catch (RpcError|\Mercurius\Device\SessionClosed) {
        }
        self::assertSame([], $this->messages);
    }

    public function testAMemberWhoIsNoLongerActiveIsNotLetIn(): void {
        $visitor = $this->members->createVisitor('telegram', '77', 'Roman');
        $device = $this->device($visitor->id);
        [$server] = $this->link($device);
        self::assertSame(MemberStatus::Pending, $visitor->status);

        self::assertFalse($this->chat->open($device, $server));
    }

    /** spec: brief/client-app.md#протокол-клиентского-приложения — after the hello frames come as chat events */
    public function testAfterTheHelloTheAgentsFramesComeAsChatEvents(): void {
        $this->useProtocol();
        $device = $this->device();
        [$server, $client] = $this->link($device);
        $this->chat->open($device, $server);

        $hello = $client->request('app.hello', []);
        self::assertIsArray($hello);
        self::assertSame(1, $hello['protocol'] ?? null);
        $this->messenger->send(new OutgoingMessage('ws:p' . $this->agentOwner->id, 'hello from the agent'));
        delay(0.05);

        $event = $this->heard[0] ?? null;
        self::assertNotNull($event);
        self::assertSame('chat.event', $event[0]);
        self::assertIsArray($event[1]);
        self::assertSame(['ws:p' . $this->agentOwner->id, 1, 'message'], [$event[1]['chat'] ?? null, $event[1]['seq'] ?? null, $event[1]['type'] ?? null]);
        $payload = $event[1]['payload'] ?? null;
        self::assertIsArray($payload);
        self::assertSame('hello from the agent', $payload['text'] ?? null);
        // the old method keeps working
        self::assertTrue($client->request('chat.send', ['type' => 'message', 'text' => 'hi']));
        self::assertCount(1, $this->messages);
    }

    public function testAMethodOfTheProtocolOfARevokedDeviceIsNotServed(): void {
        $this->useProtocol();
        $device = $this->device();
        [$server, $client] = $this->link($device);
        $this->chat->open($device, $server);
        $this->machines->setStatus($device->id, Machine::REVOKED);

        try {
            $client->request('chats.list', [], 1.0);
            self::fail('a revoked device is answered');
        } catch (RpcError|\Mercurius\Device\SessionClosed) {
        }
        self::assertTrue($server->isClosed());
    }

    public function testAnUnknownMethodOfTheProtocolIsMethodNotFound(): void {
        $this->useProtocol();
        $device = $this->device();
        [$server, $client] = $this->link($device);
        $this->chat->open($device, $server);

        try {
            $client->request('layout.get', ['project' => 1], 1.0);
            self::fail('an unknown method is answered');
        } catch (RpcError $e) {
            self::assertSame(RpcError::METHOD_NOT_FOUND, $e->getCode());
        }
    }

    private function useProtocol(): void {
        $rows = new \OpenCCK\Test\Support\InMemoryAppChatRepository();
        $chats = new \OpenCCK\App\Api\AppChats($rows, new \OpenCCK\Test\Support\InMemoryProjectRepository(), new \OpenCCK\Test\Support\InMemoryGroupRepository(), $this->members, new NullLogger());
        $history = new \OpenCCK\App\Api\AppHistory(new \OpenCCK\Test\Support\InMemoryAppMessageRepository(), 'Mercurius', $rows);
        $this->messenger->useAudience($chats->audience(...));
        $this->chat->useProtocol(new \OpenCCK\App\Api\AppProtocol($chats, $history, $this->messenger, function (IncomingMessage $m): void {
            $this->messages[] = $m;
        }, new NullLogger()));
    }

    public function testOnlyTheChatMethodIsServed(): void {
        $device = $this->device();
        [$server, $client] = $this->link($device);
        $this->chat->open($device, $server);

        $this->expectException(RpcError::class);
        $client->request('exec', ['command' => 'id'], 1.0);
    }
}
