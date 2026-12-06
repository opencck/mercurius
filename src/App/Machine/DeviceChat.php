<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use Closure;
use Mercurius\Device\MethodNotFound;
use Mercurius\Device\Policy;
use Mercurius\Device\RpcError;
use Mercurius\Device\Session;
use Mercurius\Messenger\Websocket\Connection;
use OpenCCK\App\Api\ApiGateway;
use OpenCCK\App\Api\ApiSession;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\MachineRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use Psr\Log\LoggerInterface;
use WeakMap;

/**
 * A desktop client that came in over /connect/ws (role "chat") talks to the agent through the WebSocket API, the same
 * gateway a client with an `mk_` key uses: frames of the agent go to the device as the notification `chat.frame`, the
 * device sends its frames with the request `chat.send`. Same participant, same rights, same private chat. Every frame
 * of the device checks that the device is still active and its participant too.
 *
 * spec: brief/connections.md#клиент-для-рабочего-стола
 */
final class DeviceChat {
    /** methods of the chat role: `chat.send` (device → server), `chat.frame` (server → device) */
    public const SEND = Machine::ROLE_CHAT . '.send';
    public const FRAME = Machine::ROLE_CHAT . '.frame';
    /** a frame that would not fit one text message of the device protocol is cut down */
    private const MAX_FRAME = Policy::MAX_TEXT - 4096;

    /** @var WeakMap<Session, ApiSession> */
    private WeakMap $open;
    private ?ApiGateway $gateway = null;

    public function __construct(
        private readonly MemberRepository $principals,
        private readonly MachineRepository $machines,
        private readonly LoggerInterface $logger,
    ) {
        /** @var WeakMap<Session, ApiSession> $open */
        $open = new WeakMap();
        $this->open = $open;
    }

    /** The gateway is made after the entrance; until then desktop clients are not served. */
    public function useGateway(ApiGateway $gateway): void {
        $this->gateway = $gateway;
    }

    /** @return Closure(string, mixed, Session): mixed the methods a desktop client may call */
    public function handler(Machine $device): Closure {
        return function (string $method, mixed $params, Session $session) use ($device): mixed {
            if ($method !== self::SEND) {
                throw new MethodNotFound();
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

    /** Attaches the device to its participant's private chat; false — not served, the caller closes the session. */
    public function open(Machine $device, Session $session): bool {
        $gateway = $this->gateway;
        $principal = $this->principals->find($device->principalId);
        if ($gateway === null || $principal === null || $principal->status !== MemberStatus::Active || !$this->alive($device->id)) {
            return false;
        }
        $this->open[$session] = $gateway->open($principal, self::connection($session), 0, $session->close(...));
        return true;
    }

    public function close(Session $session): void {
        $api = $this->open[$session] ?? null;
        if ($api !== null) {
            unset($this->open[$session]);
            $this->gateway?->close($api);
        }
    }

    private function alive(int $deviceId): bool {
        $device = $this->machines->byId($deviceId);
        if ($device === null || $device->status !== Machine::ACTIVE || $device->role !== Machine::ROLE_CHAT) {
            return false;
        }
        return $this->principals->find($device->principalId)?->status === MemberStatus::Active;
    }

    /** The WebSocket API's connection over the device session: each frame becomes one `chat.frame` notification. */
    private static function connection(Session $session): Connection {
        return new class($session) implements Connection {
            public function __construct(private readonly Session $session) {}

            public function send(string $frame): bool {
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
