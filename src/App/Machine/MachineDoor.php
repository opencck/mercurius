<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use Amp\Socket\ResourceServerSocket;
use Amp\Socket\Socket;
use Amp\Socket\SocketAddress;
use Amp\DeferredCancellation;
use Amp\TimeoutCancellation;
use Mercurius\Device\RpcError;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Machine\MachineDoorKey;
use OpenCCK\Domain\Repository\CommandAuditRepository;
use OpenCCK\Domain\Repository\MachineNetRepository;
use OpenCCK\Domain\Repository\MachineRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use Psr\Log\LoggerInterface;
use Revolt\EventLoop;
use Throwable;

use function Amp\async;
use function Amp\Socket\listen;

/**
 * The door of the sandbox to the network of a machine: SOCKS5, CONNECT only, login and password only (RFC 1929). The
 * login names door credentials (`d<number>`), the password is checked against their hash. On every connection the
 * credentials must be live, their participant active, the machine active, on the line and still in their context, and
 * the direction open for that context (a forward — exactly its own); then a stream to the machine carries the bytes and
 * the connection is in the command journal.
 *
 * spec: brief/connections.md#сеть-через-машину
 * ref: references/amphp-vless/src/Server/Socks5ProxyServer.php@065417f (serve) — the greeting, the request and the
 *      reply codes; the login (RFC 1929) and the check of every connection are ours
 * ref: references/chisel/server/server_handler.go@5ee6c74:L166-L175 — access is checked again on every connection
 */
final class MachineDoor {
    public const LOGIN_PREFIX = 'd';
    private const MAX_CONNECTIONS = 64;
    /** connections that have not logged in yet: a cap and a short time of their own, apart from the working ones */
    private const MAX_NEGOTIATING = 32;
    private const MAX_PER_KEY = 16;
    private const NEGOTIATION_SECONDS = 5.0;
    private const DIAL_SECONDS = 25.0;
    private const IDLE_SECONDS = 900.0;

    /** @var list<ResourceServerSocket> */
    private array $servers = [];
    private int $active = 0;
    private int $negotiating = 0;
    /** @var array<int, int> live connections by credentials */
    private array $perKey = [];
    /** when a failed login was last written to the log: one line per ten seconds at most */
    private int $loggedFailure = 0;

    public function __construct(
        private readonly MachineNetRepository $net,
        private readonly MachineRepository $machines,
        private readonly MachineHub $hub,
        private readonly MemberRepository $principals,
        private readonly CommandAuditRepository $audit,
        private readonly LoggerInterface $logger,
        /** whether a participant still belongs to a project (owner, member or owner of the agent); null — no projects */
        private readonly ?\Closure $inProject = null,
        /** the time now, seconds; null — the clock of the system */
        private readonly ?\Closure $clock = null,
    ) {}

    /**
     * The check of membership the door needs for keys of a project: the owner of the agent, the owner of the project or
     * a participant it is shared with. Without it every project key is refused.
     *
     * spec: brief/connections.md#сеть-через-машину
     *
     * @return \Closure(int, int): bool
     */
    public static function projectMembership(\OpenCCK\Domain\Repository\ProjectRepository $projects, MemberRepository $principals): \Closure {
        return static function (int $principalId, int $projectId) use ($projects, $principals): bool {
            $principal = $principals->find($principalId);
            $project = $projects->find($projectId);
            return $principal !== null && $project !== null && $project->levelOf($principal, $projects->memberLevel($projectId, $principalId)) !== null;
        };
    }

    public function listen(string $address): SocketAddress {
        $server = listen($address);
        $this->servers[] = $server;
        async(function () use ($server): void {
            while (($client = $server->accept()) !== null) {
                if ($this->negotiating >= self::MAX_NEGOTIATING) {
                    $client->close();
                    continue;
                }
                ++$this->negotiating;
                async(function () use ($client): void {
                    $working = false;
                    $admit = function () use (&$working): bool {
                        --$this->negotiating;
                        $working = true;
                        if ($this->active >= self::MAX_CONNECTIONS) {
                            return false;
                        }
                        ++$this->active;
                        return true;
                    };
                    $admitted = false;
                    try {
                        $this->serve($client, function () use ($admit, &$admitted): bool {
                            return $admitted = $admit();
                        });
                    } catch (Throwable) {
                        // a client that went away or kept silent: its connection is closed below
                    } finally {
                        if (!$working) {
                            --$this->negotiating;
                        }
                        if ($admitted) {
                            --$this->active;
                        }
                        $client->close();
                    }
                })->ignore();
            }
        })->ignore();
        return $server->getAddress();
    }

    public function stop(): void {
        foreach ($this->servers as $server) {
            $server->close();
        }
        $this->servers = [];
    }

    /** @param \Closure(): bool $admit takes a working place after the login; false — the door is full */
    private function serve(Socket $client, \Closure $admit): void {
        $wait = new TimeoutCancellation(self::NEGOTIATION_SECONDS);
        $buffer = '';
        $take = static function (int $length) use ($client, $wait, &$buffer): ?string {
            while (strlen($buffer) < $length) {
                $chunk = $client->read($wait);
                if ($chunk === null) {
                    return null;
                }
                $buffer .= $chunk;
            }
            $bytes = substr($buffer, 0, $length);
            $buffer = substr($buffer, $length);
            return $bytes;
        };

        $greeting = $take(2);
        if ($greeting === null || $greeting[0] !== "\x05") {
            return;
        }
        $methods = $take(ord($greeting[1]));
        if ($methods === null) {
            return;
        }
        if (!str_contains($methods, "\x02")) {
            $client->write("\x05\xff"); // only a login and a password
            return;
        }
        $client->write("\x05\x02");
        $head = $take(2);
        if ($head === null || $head[0] !== "\x01") {
            return;
        }
        $login = $take(ord($head[1]));
        $length = $take(1);
        $password = $length === null ? null : $take(ord($length));
        $key = $login === null || $password === null ? null : $this->key($login, $password);
        // no lockout: a password of 256 bits cannot be guessed, and a lockout would let one participant shut the door
        // for all of them (they share the address of the sandbox)
        if ($key === null) {
            $this->failed(self::host((string) $client->getRemoteAddress()));
            $client->write("\x01\x01");
            return;
        }
        if (!$admit()) {
            $client->write("\x01\x01");
            return;
        }
        $client->write("\x01\x00");

        $request = $take(4);
        if ($request === null || $request[0] !== "\x05") {
            return;
        }
        $host = match ($request[3]) {
            "\x01" => ($raw = $take(4)) === null ? null : inet_ntop($raw),
            "\x04" => ($raw = $take(16)) === null ? null : inet_ntop($raw),
            "\x03" => ($n = $take(1)) === null ? null : $take(ord($n)),
            default => false,
        };
        $portBytes = is_string($host) ? $take(2) : null;
        if ($host === false || $request[1] !== "\x01") {
            $client->write($host === false ? self::reply(8) : self::reply(7));
            return;
        }
        if (!is_string($host) || $portBytes === null) {
            return;
        }
        $host = self::normal($host);
        $port = (ord($portBytes[0]) << 8) | ord($portBytes[1]);
        $machine = $host === null ? null : $this->machineFor($key, $host, $port);
        if ($host === null || $machine === null) {
            $client->write(self::reply(2)); // not allowed by the rules
            return;
        }
        if (($this->perKey[$key->id] ?? 0) >= self::MAX_PER_KEY) {
            $client->write(self::reply(1));
            return;
        }
        $this->perKey[$key->id] = ($this->perKey[$key->id] ?? 0) + 1;
        try {
            $this->connect($client, $buffer, $key, $machine, $host, $port);
        } finally {
            if (--$this->perKey[$key->id] <= 0) {
                unset($this->perKey[$key->id]);
            }
        }
    }

    private function connect(Socket $client, string $first, MachineDoorKey $key, Machine $machine, string $host, int $port): void {
        $record = ['principal' => $key->principalId, 'run' => null, 'server' => 'machine:' . $machine->id, 'command' => sprintf('net %s:%d (%s %s)', $host, $port, $key->kind, $key->label), 'class' => 'change', 'exit' => null, 'ms' => null, 'error' => null];
        $session = $this->hub->session($machine->id);
        if ($session === null) {
            $client->write(self::reply(3));
            return;
        }
        try {
            $stream = $this->hub->openStream($session);
        } catch (Throwable) {
            $client->write(self::reply(1));
            return;
        }
        try {
            $session->request('net.dial', ['host' => $host, 'port' => $port, 'stream' => $stream->id], self::DIAL_SECONDS, new TimeoutCancellation(self::DIAL_SECONDS));
        } catch (Throwable $e) {
            $stream->reset('refused');
            $refused = $e instanceof RpcError && $e->getCode() === -32010;
            $this->journal(['event' => $refused ? 'refused' : 'failed', 'error' => mb_substr($e instanceof RpcError ? $e->getMessage() : $e::class, 0, 200)] + $record);
            $client->write(self::reply($refused ? 2 : 5));
            return;
        }
        $client->write(self::reply(0));
        $this->journal(['event' => 'start'] + $record);
        $started = hrtime(true);
        $counts = ['up' => 0, 'down' => 0, 'last' => microtime(true)];
        $stop = new DeferredCancellation();
        // one idle timer for both ways: a long upload with a quiet answer is alive, a dead peer frees its place
        $watch = EventLoop::repeat(30, static function () use (&$counts, $stop): void {
            if (microtime(true) - $counts['last'] > self::IDLE_SECONDS) {
                $stop->cancel();
            }
        });
        $outcome = null;
        $upFailed = null;
        $end = static function () use ($client, $stream, $stop): void {
            $stop->cancel();
            $stream->reset('closed');
            $client->close();
        };
        try {
            if ($first !== '') {
                $stream->write($first, $stop->getCancellation());
                $counts['up'] += strlen($first);
            }
            $toMachine = async(static function () use ($client, $stream, $stop, &$counts, $end): void {
                try {
                    while (($chunk = $client->read($stop->getCancellation())) !== null) {
                        $counts['last'] = microtime(true);
                        $stream->write($chunk, $stop->getCancellation());
                        $counts['up'] += strlen($chunk);
                    }
                    $stream->closeWrite();
                } catch (Throwable $e) {
                    $end();
                    throw $e;
                }
            });
            try {
                while (($chunk = $stream->read($stop->getCancellation())) !== null) {
                    $counts['last'] = microtime(true);
                    $client->write($chunk);
                    $counts['down'] += strlen($chunk);
                }
                $client->end();
            } catch (Throwable $e) {
                // close both sides first: the other way is still waiting to read
                $end();
                throw $e;
            } finally {
                try {
                    $toMachine->await();
                } catch (Throwable $e) {
                    $upFailed = $e::class;
                }
            }
        } catch (Throwable $e) {
            // the machine reset the stream, the session ended, the client went away or kept silent
            $outcome = $e::class;
        } finally {
            EventLoop::cancel($watch);
            $client->close();
        }
        $outcome ??= $upFailed;
        $this->journal(['event' => $outcome === null ? 'done' : 'failed', 'exit' => 0, 'ms' => (int) ((hrtime(true) - $started) / 1_000_000), 'error' => sprintf('%d bytes out, %d in', $counts['up'], $counts['down']) . ($outcome === null ? '' : ', ' . $outcome)] + $record);
    }

    /** Live credentials whose password matches; null otherwise, without saying which part was wrong. */
    private function key(string $login, string $password): ?MachineDoorKey {
        if (preg_match('~^' . self::LOGIN_PREFIX . '([1-9]\d{0,17})$~', $login, $m) !== 1) {
            return null;
        }
        $key = $this->net->key((int) $m[1]);
        if ($key === null || !hash_equals($key->hash, hash('sha256', $password)) || !$key->live($this->now())) {
            return null;
        }
        $member = $this->principals->find($key->principalId);
        if ($member === null || $member->status !== MemberStatus::Active) {
            return null;
        }
        // a participant who left the project keeps no way into its machines
        if (preg_match('~^project:(\d+)$~', $key->context, $m) === 1 && ($this->inProject === null || ($this->inProject)($key->principalId, (int) $m[1]) !== true)) {
            return null;
        }
        return $key;
    }

    /** The machine of the credentials, if it is still theirs to use and the direction is open for their context. */
    private function machineFor(MachineDoorKey $key, string $host, int $port): ?Machine {
        if ($key->kind === MachineDoorKey::FORWARD && ($key->host !== $host || $key->port !== $port)) {
            return null;
        }
        $machine = $this->machines->byId($key->machineId);
        if ($machine === null || $machine->role !== Machine::ROLE_MACHINE || $machine->status !== Machine::ACTIVE || !self::inContext($machine, $key->context)) {
            return null;
        }
        return $this->net->allowed($machine->id, $key->context, $host, $port) ? $machine : null;
    }

    public static function inContext(Machine $machine, string $context): bool {
        if (preg_match('~^member:(\d+)$~', $context, $m) === 1) {
            return $machine->projectId === null && $machine->principalId === (int) $m[1];
        }
        return preg_match('~^project:(\d+)$~', $context, $m) === 1 && $machine->projectId === (int) $m[1];
    }

    /** A host as directions keep it: lower case, without the end dot; null — not a host. */
    public static function normal(string $host): ?string {
        $h = rtrim(strtolower(trim($host)), '.');
        if (filter_var($h, FILTER_VALIDATE_IP) !== false) {
            $packed = inet_pton($h);
            $text = $packed === false ? false : inet_ntop($packed);
            return $text === false ? null : $text;
        }
        return preg_match('~^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$~', $h) === 1 && strlen($h) <= 253 ? $h : null;
    }

    private function failed(string $address): void {
        $now = $this->now();
        if ($now - $this->loggedFailure >= 10) {
            $this->loggedFailure = $now;
            $this->logger->notice('machine door: a login did not fit', ['address' => $address]);
        }
    }

    /** @param array{principal: ?int, run: ?int, server: string, command: string, class: string, event: string, exit: ?int, ms: ?int, error: ?string} $record */
    private function journal(array $record): void {
        try {
            $this->audit->append($record);
        } catch (Throwable $e) {
            $this->logger->error('Command journal record lost', ['server' => $record['server'], 'event' => $record['event'], 'error' => $e::class]);
        }
    }

    private static function reply(int $code): string {
        return "\x05" . chr($code) . "\x00\x01\x00\x00\x00\x00\x00\x00";
    }

    private static function host(string $address): string {
        $colon = strrpos($address, ':');
        return trim($colon === false ? $address : substr($address, 0, $colon), '[]');
    }

    private function now(): int {
        if ($this->clock === null) {
            return time();
        }
        /** @var mixed $now */
        $now = ($this->clock)();
        return is_int($now) ? $now : time();
    }
}
