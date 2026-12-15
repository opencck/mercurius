<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Media;

use Amp\Cancellation;
use Amp\Http\Client\HttpClient;
use Amp\Websocket\Client\Rfc6455Connector;
use Amp\Websocket\Client\WebsocketConnection;
use Amp\Websocket\Client\WebsocketHandshake;
use Amp\Websocket\WebsocketClosedException;

/**
 * A websocket to a model of speech over amphp/websocket-client, through the models' client: the same route (VLESS)
 * as the other calls to the provider.
 */
final class AmpSpeechSocket implements SpeechSocket {
    /** the largest frame read: an event of the model is a few kilobytes */
    private const FRAME_MAX = 1_000_000;

    private function __construct(private readonly WebsocketConnection $connection) {}

    /** @param array<non-empty-string, string> $headers */
    public static function open(HttpClient $http, string $url, array $headers, Cancellation $cancellation): self {
        $connector = new Rfc6455Connector(httpClient: $http);
        return new self($connector->connect(new WebsocketHandshake($url, $headers), $cancellation));
    }

    public function send(string $text): void {
        $this->connection->sendText($text);
    }

    public function sendBinary(string $bytes): void {
        $this->connection->sendBinary($bytes);
    }

    public function receive(?Cancellation $cancellation = null): ?string {
        try {
            return $this->connection->receive($cancellation)?->buffer($cancellation, self::FRAME_MAX);
        } catch (WebsocketClosedException) {
            return null;
        }
    }

    public function close(): void {
        if (!$this->connection->isClosed()) {
            $this->connection->close();
        }
    }
}
