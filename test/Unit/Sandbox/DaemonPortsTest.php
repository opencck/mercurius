<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Sandbox;

use OpenCCK\Sandbox\DaemonPorts;
use PHPUnit\Framework\TestCase;

/**
 * The ports of daemons: the range closed at the start, a port opened to a uid only while that uid listens on it,
 * closed again when someone else does.
 *
 * spec: brief/agent-loop.md#сеть-служб
 */
final class DaemonPortsTest extends TestCase {
    private string $proc;
    /** @var list<list<string>> */
    private array $calls = [];

    protected function setUp(): void {
        $this->proc = sys_get_temp_dir() . '/ports-' . bin2hex(random_bytes(4));
        mkdir($this->proc . '/net', 0700, true);
        foreach (['tcp', 'tcp6', 'udp', 'udp6'] as $file) {
            file_put_contents($this->proc . '/net/' . $file, "  sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode\n");
        }
    }

    protected function tearDown(): void {
        $files = glob($this->proc . '/net/*');
        foreach ($files === false ? [] : $files as $file) {
            unlink($file);
        }
        rmdir($this->proc . '/net');
        rmdir($this->proc);
    }

    private function ports(int $failsAt = -1): DaemonPorts {
        return new DaemonPorts(function (array $args) use ($failsAt): array {
            $this->calls[] = $args;
            if (count($this->calls) - 1 === $failsAt) {
                return [1, ''];
            }
            if (($args[1] ?? '') === 'list') {
                return [0, "table inet mercurius_daemons {\n chain out {\n  meta skuid 1001 th dport 47000 accept comment \"port 47000\" # handle 7\n }\n}\n"];
            }
            return [0, ''];
        }, $this->proc);
    }

    /** @return list<string> */
    private function last(): array {
        return $this->calls === [] ? [] : $this->calls[array_key_last($this->calls)];
    }

    /** @return list<string>|null */
    private function call(int $index): ?array {
        return $this->calls[$index] ?? null;
    }

    private function listens(int $port, int $uid, string $file = 'tcp'): void {
        file_put_contents($this->proc . '/net/' . $file, sprintf("   0: 0100007F:%04X 00000000:0000 0A 00000000:00000000 00:00000000 00000000  %d        0 12345\n", $port, $uid), FILE_APPEND);
    }

    public function testTheRangeIsClosedForEveryoneOnLocalAddresses(): void {
        $ports = $this->ports();
        self::assertTrue($ports->setUp());
        $rule = implode(' ', $this->last());
        self::assertStringContainsString('fib daddr type local', $rule);
        self::assertStringContainsString('{ tcp, udp }', $rule, 'TCP and UDP');
        self::assertStringContainsString('47000-47999 reject', $rule);
        self::assertSame('inet', ($this->call(1) ?? [])[2] ?? null, 'IPv4 and IPv6 in one table');
        $this->calls = [];
        self::assertFalse($this->ports(2)->setUp(), 'where nft does not work: sockets only');
    }

    /** an answer goes to the port the asking side took, and that one may be in the range; the DNS of Docker listens on a port of its own choice */
    public function testAnswersAndTheNamesOfDockerPassWhateverPortTheyGot(): void {
        $ports = $this->ports();
        $ports->setUp();
        $rules = array_map(static fn(array $c): string => implode(' ', $c), array_values(array_filter($this->calls, static fn(array $c): bool => $c[1] === 'rule')));
        self::assertSame([
            'add rule inet mercurius_daemons out ct direction reply accept',
            'add rule inet mercurius_daemons out meta l4proto { tcp, udp } ct original ip daddr 127.0.0.11 ct original proto-dst 53 accept',
        ], array_slice($rules, 0, 2), 'before the rule that closes the range');
        self::assertCount(3, $rules);
    }

    public function testTheDnsOfDockerOnAPortOfTheRangeIsNoForeignListener(): void {
        $ports = $this->ports();
        $ports->setUp();
        file_put_contents($this->proc . '/net/udp', sprintf("   0: 0B00007F:%04X 00000000:0000 07 00000000:00000000 00:00000000 00000000     0        0 12345\n", 47341), FILE_APPEND);
        self::assertSame('none', $ports->check(47341, 1001));
        $this->listens(47341, 1001);
        self::assertSame('own', $ports->check(47341, 1001));
        file_put_contents($this->proc . '/net/tcp', sprintf("   1: 0B00007F:%04X 00000000:0000 0A 00000000:00000000 00:00000000 00000000  1002        0 12346\n", 47341), FILE_APPEND);
        self::assertSame('foreign', $ports->check(47341, 1001), 'the address alone does not make it the DNS of Docker');
    }

    public function testAPortOpensOnlyToTheUidThatListens(): void {
        $ports = $this->ports();
        $ports->setUp();
        $this->calls = [];
        self::assertSame('none', $ports->check(47000, 1001), 'nobody listens yet: closed');
        self::assertNull($this->call(0));

        $this->listens(47000, 1001);
        self::assertSame('own', $ports->check(47000, 1001));
        self::assertSame(['insert', 'rule', 'inet', 'mercurius_daemons', 'out', 'meta', 'skuid', '1001', 'th', 'dport', '47000', 'accept', 'comment', '"port 47000"'], $this->call(0));

        $this->listens(47000, 1002, 'tcp6');
        $this->calls = [];
        self::assertSame('foreign', $ports->check(47000, 1001), 'someone else listens too');
        self::assertSame(['delete', 'rule', 'inet', 'mercurius_daemons', 'out', 'handle', '7'], $this->call(1), 'the rule is taken off');
        self::assertSame('none', $ports->check(48000, 1001), 'a port outside the range is not ours');
    }
}
