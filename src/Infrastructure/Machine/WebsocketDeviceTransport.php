<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Machine;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\TimeoutCancellation;
use Amp\Websocket\WebsocketClient;
use Mercurius\Device\Transport;
use Mercurius\Device\Frame;
use Mercurius\Device\Handshake;
use Mercurius\Device\LinkParams;
use Throwable;

use function Amp\async;

/**
 * A WebSocket of a device as the transport of the handshake and the session, with the duties the package leaves to
 * the application: the two messages of the handshake are small (16 KiB) whoever sent them, later ones are capped by
 * kind (text — 1 MiB, binary — a frame of the policy), and a send that the device does not take within the time
 * closes the connection instead of holding the writer.
 *
 * spec: brief/connections.md#рукопожатие-и-опознание-устройства
 */
final class WebsocketDeviceTransport implements Transport {
    /** hello and auth: two messages before anyone is known */
    private const HANDSHAKE_MESSAGES = 2;
    private int $received = 0;
    private bool $timedOut = false;
    private ?float $heardAt = null;

    public function __construct(
        private readonly WebsocketClient $socket,
        private readonly LinkParams $policy,
        private readonly float $sendTimeout = 10.0,
        /** says why a connection was dropped while reading: the class and text of the failure, never the data */
        private readonly ?\Psr\Log\LoggerInterface $logger = null,
    ) {}

    public function sendText(string $text): void {
        $this->send(fn() => $this->socket->sendText($text));
    }

    public function sendBinary(string $bytes): void {
        $this->send(fn() => $this->socket->sendBinary($bytes));
    }

    /** @param \Closure(): void $send */
    private function send(\Closure $send): void {
        try {
            async($send)->await(new TimeoutCancellation($this->sendTimeout));
        } catch (CancelledException) {
            $this->timedOut = true;
            $this->socket->close();
            throw new \RuntimeException('the device does not take what is sent');
        }
    }

    /** A send was not taken in time. */
    public function timedOut(): bool {
        return $this->timedOut;
    }

    /** Seconds since the last message of the device; null — none came. */
    public function idle(): ?float {
        return $this->heardAt === null ? null : microtime(true) - $this->heardAt;
    }

    public function receive(?Cancellation $cancellation = null): ?array {
        try {
            $message = $this->socket->receive($cancellation);
            if ($message === null) {
                return null;
            }
            $this->heardAt = microtime(true);
            $binary = $message->isBinary();
            $limit = $this->received++ < self::HANDSHAKE_MESSAGES
                ? Handshake::MAX_MESSAGE
                : ($binary ? Frame::HEADER + $this->policy->frame : LinkParams::MAX_TEXT);
            return [$binary, $message->buffer($cancellation, $limit)];
        } catch (CancelledException $e) {
            throw $e;
        } catch (Throwable $e) {
            // over the limit or broken: the connection goes, nothing is parsed
            $this->logger?->notice('Device connection dropped while reading', ['error' => $e::class, 'reason' => mb_substr($e->getMessage(), 0, 200)]);
            $this->close(4002, 'too_big');
            return null;
        }
    }

    public function close(int $code, string $reason): void {
        if (!$this->socket->isClosed()) {
            $this->socket->close($code, $reason);
        }
    }
}
