<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use Closure;
use Mercurius\Device\MethodNotFound;
use Mercurius\Device\LinkParams;
use Mercurius\Device\RpcError;
use Mercurius\Device\Session;
use Mercurius\Messenger\Websocket\Connection;
use OpenCCK\App\Api\AppProtocol;
use OpenCCK\App\Api\DeviceOutbox;
use OpenCCK\App\Api\WsApiGateway;
use OpenCCK\App\Api\WsApiSession;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\MachineRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use Psr\Log\LoggerInterface;
use WeakMap;

/**
 * A desktop client that came in over /connect/ws (role "chat") talks to the agent through the WebSocket API, the same
 * gateway a client with an `mk_` key uses: frames of the agent go to the device as the notification `chat.frame`, the
 * device sends its frames with the request `chat.send`. Same member, same rights, same private chat. Every frame
 * of the device checks that the device is still active and its member too.
 *
 * The client app speaks the protocol of the app over the same session: any other method goes to AppProtocol, and
 * after `app.hello` the frames of the agent come as `chat.event` through the device's outbox, which joins the deltas
 * of a stream and closes a device that does not read.
 *
 * spec: brief/connections.md#вход-клиента-без-мессенджеров
 * spec: brief/client-app.md#устройство-протокола
 */
final class DeviceChat {
    /** methods of the chat role: `chat.send` (device → server), `chat.frame` (server → device) */
    public const SEND = Machine::TYPE_CHAT . '.send';
    public const FRAME = Machine::TYPE_CHAT . '.frame';
    /** a frame that would not fit one text message of the device protocol is cut down */
    private const MAX_FRAME = LinkParams::MAX_TEXT - 4096;

    /** @var WeakMap<Session, WsApiSession> */
    private WeakMap $open;
    /** @var WeakMap<Session, array{DeviceOutbox, int}> devices that said hello: their outbox and their key in the protocol */
    private WeakMap $app;
    private ?WsApiGateway $gateway = null;
    private ?AppProtocol $protocol = null;

    public function __construct(
        private readonly MemberRepository $members,
        private readonly MachineRepository $machines,
        private readonly LoggerInterface $logger,
    ) {
        /** @var WeakMap<Session, WsApiSession> $open */
        $open = new WeakMap();
        $this->open = $open;
        /** @var WeakMap<Session, array{DeviceOutbox, int}> $app */
        $app = new WeakMap();
        $this->app = $app;
    }

    /** The protocol of the client app; until it is given only the frames of the WebSocket API are served. */
    public function useProtocol(AppProtocol $protocol): void {
        $this->protocol = $protocol;
    }

    /** The gateway is made after the entrance; until then desktop clients are not served. */
    public function useGateway(WsApiGateway $gateway): void {
        $this->gateway = $gateway;
    }

    /** @return Closure(string, mixed, Session): mixed the methods a desktop client may call */
    public function handler(Machine $device): Closure {
        return function (string $method, mixed $params, Session $session) use ($device): mixed {
            if ($method !== self::SEND) {
                return $this->app($device, $method, $params, $session);
            }
            $api = $this->open[$session] ?? null;
            $gateway = $this->gateway;
            if ($api === null || $gateway === null || !$this->alive($device->id)) {
                $this->logger->notice('Desktop client not heard', ['machine' => $device->id]);
                $session->close();
                throw new RpcError('this device is not let in', RpcError::SERVER);
            }
            if (!is_array($params)) {
                throw new RpcError('a frame object is expected', RpcError::INVALID);
            }
            $gateway->frame($api, json_encode($params, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            return true;
        };
    }

    /** Attaches the device to its member's private chat; false — not served, the caller closes the session. */
    public function open(Machine $device, Session $session): bool {
        $gateway = $this->gateway;
        $member = $this->members->find($device->memberId);
        if ($gateway === null || $member === null || $member->status !== MemberStatus::Active || !$this->alive($device->id)) {
            return false;
        }
        $this->open[$session] = $gateway->open($member, self::connection($session, fn(): ?DeviceOutbox => $this->outbox($session)), 0, $session->close(...));
        return true;
    }

    /** How many devices of the client app are on the line now, for the metrics. */
    public function online(): int {
        return count($this->open);
    }

    public function close(Session $session): void {
        $app = $this->app[$session] ?? null;
        if ($app !== null) {
            unset($this->app[$session]);
            $app[0]->close();
            $this->protocol?->detach($app[1]);
        }
        $api = $this->open[$session] ?? null;
        if ($api !== null) {
            unset($this->open[$session]);
            $this->gateway?->close($api);
        }
    }

    /**
     * A method of the protocol of the client app, checked like a frame: the device and its member are still active.
     * The hello switches the frames of the agent to chat events.
     */
    private function app(Machine $device, string $method, mixed $params, Session $session): mixed {
        $protocol = $this->protocol;
        if ($protocol === null) {
            throw new MethodNotFound();
        }
        $member = $this->alive($device->id) ? $this->members->find($device->memberId) : null;
        if ($member === null || !isset($this->open[$session])) {
            $this->logger->notice('Desktop client not heard', ['machine' => $device->id]);
            $session->close();
            throw new RpcError('this device is not let in', RpcError::SERVER);
        }
        if ($method === 'app.hello' && !isset($this->app[$session])) {
            $outbox = new DeviceOutbox($session, logger: $this->logger);
            $this->app[$session] = [$outbox, $protocol->attach($member->id, $outbox->notify(...))];
        }
        $this->reads($device, $session);
        /** @var mixed $answer */
        $answer = $protocol->call($member, $device->id, $method, $params);
        // the answer may be a picture: one that does not read its answers is closed before they fill the memory
        $this->reads($device, $session);
        return $answer;
    }

    /** the most bytes of answers a device may leave unread, as the outbox of its events */
    private const UNREAD_MAX = 4 << 20;

    /** Closes a device that asks and does not read what it is answered. */
    private function reads(Machine $device, Session $session): void {
        if ($session->backlog() <= self::UNREAD_MAX) {
            return;
        }
        $this->logger->notice('Device of the client app closed: it does not read its answers', ['machine' => $device->id, 'bytes' => $session->backlog()]);
        $session->close();
        throw new RpcError('this device does not read its answers', RpcError::SERVER);
    }

    /** The outbox of a device that said hello; null — the device speaks only the frames of the WebSocket API. */
    private function outbox(Session $session): ?DeviceOutbox {
        $app = $this->app[$session] ?? null;
        return $app === null ? null : $app[0];
    }

    private function alive(int $deviceId): bool {
        $device = $this->machines->byId($deviceId);
        if ($device === null || $device->status !== Machine::ACTIVE || $device->type !== Machine::TYPE_CHAT) {
            return false;
        }
        return $this->members->find($device->memberId)?->status === MemberStatus::Active;
    }

    /**
     * The WebSocket API's connection over the device session: each frame becomes one `chat.frame` notification, or,
     * once the device said hello, one `chat.event` through its outbox.
     *
     * @param Closure(): ?DeviceOutbox $outbox
     */
    private static function connection(Session $session, Closure $outbox): Connection {
        return new class($session, $outbox) implements Connection {
            /** @param Closure(): ?DeviceOutbox $outbox */
            public function __construct(private readonly Session $session, private readonly Closure $outbox) {}

            public function send(string $frame): bool {
                $app = ($this->outbox)();
                if ($app !== null) {
                    try {
                        /** @var mixed $data */
                        $data = json_decode($frame, true, 64, JSON_THROW_ON_ERROR);
                    } catch (\JsonException) {
                        return true;
                    }
                    return !is_array($data) || $app->send(AppProtocol::event($data));
                }
                try {
                    /** @var mixed $data */
                    $data = json_decode(strlen($frame) > DeviceChat::maxFrame() ? DeviceChat::cut($frame) : $frame, true, 64, JSON_THROW_ON_ERROR);
                    $this->session->notify(DeviceChat::FRAME, $data);
                    return true;
                } catch (\Throwable) {
                    return false;
                }
            }
        };
    }

    /** @internal */
    public static function maxFrame(): int {
        return self::MAX_FRAME;
    }

    /**
     * A frame too big for the device protocol: a file keeps its name and caption without the content, anything else
     * becomes an error frame. Files of the agent over this entrance come later.
     *
     * @internal
     */
    public static function cut(string $frame): string {
        try {
            /** @var mixed $data */
            $data = json_decode($frame, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $data = null;
        }
        if (is_array($data) && ($data['type'] ?? null) === 'file') {
            unset($data['content_base64']);
            $data['too_big'] = true;
            $out = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            if (strlen($out) <= self::MAX_FRAME) {
                return $out;
            }
        }
        return json_encode(['type' => 'error', 'message' => 'a frame too big for this connection was not delivered'], JSON_THROW_ON_ERROR);
    }
}
