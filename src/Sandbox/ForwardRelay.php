<?php

declare(strict_types=1);

namespace OpenCCK\Sandbox;

use Amp\Socket\ConnectContext;
use Amp\Socket\ResourceServerSocket;
use Amp\Socket\Socket;
use Amp\Socket\SocketConnector;
use Amp\TimeoutCancellation;
use Throwable;

use function Amp\async;
use function Amp\ByteStream\pipe;
use function Amp\delay;
use function Amp\Socket\listen;

/**
 * The relay of one forward, run as the participant: a Unix socket in `.machines` of their folder, private to them
 * (0700 folder, 0600 socket), and every connection to it taken through the machine door to one direction. It ends when
 * its time is up and removes its socket.
 *
 * spec: brief/connections.md#сеть-через-машину
 */
final class ForwardRelay {
    private const MAX_CONNECTIONS = 16;
    private const CONNECT_SECONDS = 30.0;

    private int $active = 0;
    private ?ResourceServerSocket $server = null;

    public function __construct(
        private readonly SocketConnector $door,
        private readonly string $host,
        private readonly int $port,
    ) {}

    /**
     * Creates the private folder and the socket; refuses a folder that is a link or not the participant's own.
     *
     * @return string the path of the socket
     */
    public function open(string $home, string $name): string {
        $dir = $home . '/.machines';
        if (!is_dir($dir) && !@mkdir($dir, 0700)) {
            throw new \RuntimeException('.machines cannot be created');
        }
        clearstatcache(true, $dir);
        if (is_link($dir) || !is_dir($dir) || fileowner($dir) !== posix_geteuid()) {
            throw new \RuntimeException('.machines is not a folder of this participant');
        }
        @chmod($dir, 0700);
        $path = $dir . '/' . $name . '.sock';
        if (file_exists($path) || is_link($path)) {
            @unlink($path);
        }
        $old = umask(0177);
        try {
            $this->server = listen('unix://' . $path);
        } finally {
            umask($old);
        }
        @chmod($path, 0600);
        return $path;
    }

    /** Takes connections until the time is up, then closes the socket and removes it. */
    public function run(string $path, int $ttl): void {
        $server = $this->server ?? throw new \LogicException('open first');
        async(function () use ($server): void {
            while (($client = $server->accept()) !== null) {
                if ($this->active >= self::MAX_CONNECTIONS) {
                    $client->close();
                    continue;
                }
                ++$this->active;
                async(function () use ($client): void {
                    try {
                        $this->carry($client);
                    } catch (Throwable) {
                        // the door refused or a side went away: the connection closes below
                    } finally {
                        --$this->active;
                        $client->close();
                    }
                })->ignore();
            }
        })->ignore();
        delay($ttl);
        $server->close();
        @unlink($path);
    }

    private function carry(Socket $client): void {
        // the door waits for the machine to dial (up to 25 s): the whole handshake gets longer than that
        $remote = $this->door->connect(
            sprintf('tcp://%s:%d', str_contains($this->host, ':') ? '[' . $this->host . ']' : $this->host, $this->port),
            (new ConnectContext())->withConnectTimeout(self::CONNECT_SECONDS),
            new TimeoutCancellation(self::CONNECT_SECONDS),
        );
        try {
            $up = async(static function () use ($client, $remote): void {
                try {
                    pipe($client, $remote);
                } finally {
                    $remote->end();
                }
            });
            try {
                pipe($remote, $client);
                $client->end();
            } catch (Throwable $e) {
                // close both sides first: the other way is still waiting to read
                $client->close();
                $remote->close();
                throw $e;
            } finally {
                $up->await();
            }
        } finally {
            $remote->close();
        }
    }
}
