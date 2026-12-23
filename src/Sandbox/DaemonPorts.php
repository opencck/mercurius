<?php

declare(strict_types=1);

namespace OpenCCK\Sandbox;

use Closure;
use Throwable;

/**
 * Ports of the daemons on the shared loopback of the sandbox. A range is closed for everyone; a port is opened to the
 * user of a context only while the executor sees that a process of that user listens on it. The rules are nftables in
 * the network namespace of the container (by the user who connects, "meta skuid"), for IPv4 and IPv6, TCP and UDP;
 * the host is not touched. The executor alone has NET_ADMIN; the commands of members run without it.
 *
 * spec: brief/agent-loop.md#сеть-служб
 */
final class DaemonPorts {
    public const FIRST = 47000;
    public const LAST = 47999;
    private const TABLE = 'mercurius_daemons';
    /** the DNS of Docker inside a container, and its address as /proc/net writes it */
    private const DOCKER_DNS = '127.0.0.11';
    private const DOCKER_DNS_HEX = '0B00007F';
    /** @var array<int, int> the uid each open port is open to */
    private array $open = [];
    private ?bool $works = null;

    /**
     * @param Closure(list<string>): array{int, string} $nft runs nft with its arguments: the exit code and the output
     * @param string $proc where /proc is: the sockets that listen are read from net/tcp, tcp6, udp, udp6
     */
    public function __construct(
        private readonly Closure $nft,
        private readonly string $proc = '/proc',
    ) {}

    /** The closed range, once at the start; false — nftables does not work here and daemons get sockets only. */
    public function setUp(): bool {
        if ($this->works !== null) {
            return $this->works;
        }
        $range = self::FIRST . '-' . self::LAST;
        ($this->nft)(['delete', 'table', 'inet', self::TABLE]);
        $steps = [
            ['add', 'table', 'inet', self::TABLE],
            ['add', 'chain', 'inet', self::TABLE, 'out', '{ type filter hook output priority 0; policy accept; }'],
            // An answer goes to the port the asking side took, and the system may take one of the range: without this
            // rule such a connection hung. The first packet of a connection to a closed port is still refused.
            ['add', 'rule', 'inet', self::TABLE, 'out', 'ct', 'direction', 'reply', 'accept'],
            // Docker sends the questions about names from port 53 to a port it chose at the start of the container; one
            // of the range left the sandbox without names until the next start.
            ['add', 'rule', 'inet', self::TABLE, 'out', 'meta', 'l4proto', '{ tcp, udp }', 'ct', 'original', 'ip', 'daddr', self::DOCKER_DNS, 'ct', 'original', 'proto-dst', '53', 'accept'],
            // the rules that open a port stand before this one: inserted at the top of the chain
            ['add', 'rule', 'inet', self::TABLE, 'out', 'fib', 'daddr', 'type', 'local', 'meta', 'l4proto', '{ tcp, udp }', 'th', 'dport', $range, 'reject'],
        ];
        foreach ($steps as $step) {
            [$code] = ($this->nft)($step);
            if ($code !== 0) {
                return $this->works = false;
            }
        }
        return $this->works = true;
    }

    public function works(): bool {
        return $this->works ?? false;
    }

    /**
     * Opens or closes a port by who listens on it now: open to the uid when a process of that uid listens, closed when
     * nobody or someone else does. 'own', 'none' or 'foreign'.
     */
    public function check(int $port, int $uid): string {
        if (!$this->works() || $port < self::FIRST || $port > self::LAST) {
            return 'none';
        }
        $listeners = $this->listeners($port);
        $state = $listeners === [] ? 'none' : (array_unique($listeners) === [$uid] ? 'own' : 'foreign');
        if ($state === 'own' && ($this->open[$port] ?? null) !== $uid) {
            $this->close($port);
            [$code] = ($this->nft)(['insert', 'rule', 'inet', self::TABLE, 'out', 'meta', 'skuid', (string) $uid, 'th', 'dport', (string) $port, 'accept', 'comment', '"port ' . $port . '"']);
            if ($code === 0) {
                $this->open[$port] = $uid;
            }
        } elseif ($state !== 'own') {
            $this->close($port);
        }
        return $state;
    }

    /** Takes the rule of a port off. */
    public function close(int $port): void {
        if (!isset($this->open[$port])) {
            return;
        }
        unset($this->open[$port]);
        [$code, $listed] = ($this->nft)(['-a', 'list', 'chain', 'inet', self::TABLE, 'out']);
        if ($code !== 0) {
            return;
        }
        foreach (explode("\n", $listed) as $line) {
            if (str_contains($line, 'comment "port ' . $port . '"') && preg_match('/# handle (\d+)/', $line, $m) === 1) {
                ($this->nft)(['delete', 'rule', 'inet', self::TABLE, 'out', 'handle', $m[1]]);
            }
        }
    }

    /**
     * The uids of the sockets that listen on a port of the loopback or any address, TCP or UDP; the DNS of Docker,
     * which has an address of its own, is none of them.
     *
     * @return list<int>
     */
    public function listeners(int $port): array {
        $uids = [];
        $hex = sprintf('%04X', $port);
        foreach (['tcp' => '0A', 'tcp6' => '0A', 'udp' => '07', 'udp6' => '07'] as $file => $listen) {
            try {
                $rows = @file($this->proc . '/net/' . $file, FILE_IGNORE_NEW_LINES);
            } catch (Throwable) {
                $rows = false;
            }
            foreach ($rows === false ? [] : array_slice($rows, 1) as $row) {
                $cols = preg_split('/\s+/', trim($row)) ?: [];
                // sl local_address rem_address st tx:rx tr:when retrnsmt uid
                if (count($cols) > 7 && str_ends_with($cols[1], ':' . $hex) && $cols[3] === $listen && ctype_digit($cols[7]) && !($cols[7] === '0' && $cols[1] === self::DOCKER_DNS_HEX . ':' . $hex)) {
                    $uids[] = (int) $cols[7];
                }
            }
        }
        return $uids;
    }
}
