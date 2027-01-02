<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\API\Handler;

use Amp\Http\Server\Request;
use Amp\Http\Server\Response;
use Amp\Http\Server\Middleware\Forwarded;
use Amp\Socket\InternetAddress;
use Amp\Websocket\Server\Rfc6455Acceptor;
use Amp\Websocket\Server\WebsocketAcceptor;
use Amp\Websocket\Server\WebsocketClientHandler;
use Amp\Websocket\WebsocketClient;
use Mercurius\Device\Handshake;
use Mercurius\Device\LinkParams;
use Mercurius\Device\ProtocolError;
use OpenCCK\App\Machine\DeviceChat;
use OpenCCK\App\Machine\DeviceEndpoint;
use OpenCCK\App\Machine\HandshakeLimiter;
use OpenCCK\App\Machine\LinkCloseReason;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Infrastructure\Machine\WebsocketDeviceTransport;
use Psr\Log\LoggerInterface;

/**
 * GET /connect/ws — the entrance of machines. Only a client that speaks the device subprotocol is upgraded; the
 * handshake runs under a cap of handshakes in total and per address; a machine that got in is served until its
 * connection ends, and its place in the hub is freed then whatever happened.
 *
 * spec: brief/connections.md#рукопожатие-и-опознание-устройства
 */
final class DeviceSocketHandler implements WebsocketAcceptor, WebsocketClientHandler {
    public function __construct(
        private readonly DeviceEndpoint $entrance,
        private readonly MachineHub $hub,
        private readonly HandshakeLimiter $limiter,
        private readonly LinkParams $policy,
        private readonly LoggerInterface $logger,
        private readonly Rfc6455Acceptor $upgrade = new Rfc6455Acceptor(),
        /** serves desktop clients (role "chat") once they are in */
        private readonly ?DeviceChat $chat = null,
        /** @var (\Closure(int): void)|null told the number of a machine (role "machine") that came or went */
        private readonly ?\Closure $onMachine = null,
    ) {}

    /** What is read from one device in a second: bytes and frames. */
    private const BYTES_PER_SECOND = 64 << 20;
    private const FRAMES_PER_SECOND = 8192;

    /**
     * The library reads 1 MB and 100 frames a second of a client when nobody says otherwise, and a file of a machine went no
     * faster whatever its window was. What a device may send is bound by the windows of its streams and, before it is
     * known, by two small messages; this is only a bound on a flood.
     *
     * spec: brief/connections.md#окно-потока-файла
     */
    public static function rateLimit(): \Amp\Websocket\ConstantRateLimit {
        return new \Amp\Websocket\ConstantRateLimit(self::BYTES_PER_SECOND, self::FRAMES_PER_SECOND);
    }

    public function handleHandshake(Request $request): Response {
        $offered = array_map('trim', explode(',', $request->getHeader('sec-websocket-protocol') ?? ''));
        if (!in_array(Handshake::SUBPROTOCOL, $offered, true)) {
            return new Response(400, ['content-type' => 'application/json'], '{"error":"subprotocol ' . Handshake::SUBPROTOCOL . ' required"}');
        }
        $response = $this->upgrade->handleHandshake($request);
        if ($response->getStatus() === 101) {
            $response->setHeader('sec-websocket-protocol', Handshake::SUBPROTOCOL);
        }
        return $response;
    }

    public function handleClient(WebsocketClient $client, Request $request, Response $response): void {
        $address = self::address($request);
        if (!$this->limiter->acquire($address)) {
            $this->logger->notice('Machine handshakes over the limit', ['address' => $address]);
            $client->close(1013, 'busy');
            return;
        }
        $transport = new WebsocketDeviceTransport($client, $this->policy, logger: $this->logger);
        try {
            $admitted = $this->entrance->admit($transport, $address);
        } catch (\Throwable $e) {
            // the entrance has freed the place and closed the connection; the reason goes to the log, not the device
            $this->logger->warning('Machine admission failed', ['address' => $address, 'error' => $e::class]);
            return;
        } finally {
            $this->limiter->release($address);
        }
        if ($admitted === null) {
            return;
        }
        [$machine, $session] = $admitted;
        $since = microtime(true);
        $chat = $machine->type === Machine::TYPE_CHAT ? $this->chat : null;
        try {
            // a member's desktop client waiting for the owner stays connected unserved; the owner's approval
            // closes it, and it comes back served
            if ($machine->type === Machine::TYPE_CHAT && $machine->status === Machine::ACTIVE && ($chat === null || !$chat->open($machine, $session))) {
                // spec: brief/connections.md#вход-клиента-без-мессенджеров — not served (no gateway, the member
                //       is no longer active): the device does not stay connected doing nothing
                $session->close('unserved');
                return;
            }
            if ($machine->type === Machine::TYPE_MACHINE && $this->onMachine !== null) {
                ($this->onMachine)($machine->id);
            }
            $session->run();
        } catch (ProtocolError $e) {
            $this->logger->notice('Machine broke the protocol', ['machine' => $machine->id, 'reason' => $e->reason]);
        } finally {
            $chat?->close($session);
            $this->hub->detach($machine->id, $session);
            if ($machine->type === Machine::TYPE_MACHINE && $this->onMachine !== null) {
                // a revoked machine is closed: what is kept of it goes
                ($this->onMachine)($machine->id);
            }
            // spec: brief/connections.md#причина-потери-связи — a word and numbers: no address, no text of an error
            $info = $client->isClosed() ? $client->getCloseInfo() : null;
            $reason = LinkCloseReason::of($session->cause(), $info?->getCode(), $info?->isByPeer() === true, $transport->timedOut());
            $idle = $transport->idle();
            $this->logger->info('Machine disconnected', ['machine' => $machine->id, 'type' => $machine->type, 'reason' => $reason->value, 'by' => $reason->by(), 'code' => $info?->getCode(), 'age' => (int) round(microtime(true) - $since), 'idle' => $idle === null ? null : (int) round($idle)]);
        }
    }

    /** The client behind the trusted proxy, without the port: handshakes are counted per address. */
    private static function address(Request $request): string {
        if ($request->hasAttribute(Forwarded::class)) {
            /** @var mixed $forwarded */
            $forwarded = $request->getAttribute(Forwarded::class);
            if ($forwarded instanceof Forwarded) {
                return $forwarded->getFor()->getAddress();
            }
        }
        $peer = $request->getClient()->getRemoteAddress();
        return $peer instanceof InternetAddress ? $peer->getAddress() : $peer->toString();
    }
}
