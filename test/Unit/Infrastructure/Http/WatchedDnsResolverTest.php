<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\Http;

use Amp\Cancellation;
use Amp\Dns\DnsRecord;
use Amp\Dns\DnsResolver;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\Infrastructure\Http\WatchedDnsResolver;
use Psr\Log\AbstractLogger;

/** spec: brief/agent-loop.md#dns-при-vless — with VLESS on, a name asked of the local DNS is told once in the journal */
final class WatchedDnsResolverTest extends AsyncTestCase {
    public function testANameAskedLocallyIsToldOnceAndTheAnswerPassesThrough(): void {
        $inner = new class implements DnsResolver {
            /** @var list<string> */
            public array $asked = [];

            public function resolve(string $name, ?int $typeRestriction = null, ?Cancellation $cancellation = null): array {
                $this->asked[] = $name;
                return [new DnsRecord('93.184.216.34', DnsRecord::A, 60)];
            }

            public function query(string $name, int $type, ?Cancellation $cancellation = null): array {
                $this->asked[] = $name;
                return [new DnsRecord('93.184.216.34', DnsRecord::A, 60)];
            }
        };
        $logger = new class extends AbstractLogger {
            /** @var list<array{string, mixed}> */
            public array $lines = [];

            public function log($level, string|\Stringable $message, array $context = []): void {
                $this->lines[] = [(string) $message, $context['name'] ?? null];
            }
        };
        $watched = new WatchedDnsResolver($inner, $logger, ['vpn.example']);

        self::assertSame('93.184.216.34', $watched->resolve('api.mcp.example')[0]->getValue());
        $watched->resolve('API.mcp.example.');
        $watched->query('api.mcp.example', DnsRecord::A);
        $watched->resolve('vpn.example');
        $watched->resolve('postgres');
        $watched->resolve('localhost');
        $watched->resolve('10.0.0.1');

        self::assertSame([['Local DNS lookup with VLESS on', 'api.mcp.example']], $logger->lines, 'the server of VLESS, services and addresses are expected');
        self::assertCount(7, $inner->asked, 'nothing is changed in what is resolved');
    }

    public function testTheNamesRememberedAreBounded(): void {
        $inner = new class implements DnsResolver {
            public function resolve(string $name, ?int $typeRestriction = null, ?Cancellation $cancellation = null): array {
                return [new DnsRecord('93.184.216.34', DnsRecord::A, 60)];
            }

            public function query(string $name, int $type, ?Cancellation $cancellation = null): array {
                return [new DnsRecord('93.184.216.34', DnsRecord::A, 60)];
            }
        };
        $logger = new class extends AbstractLogger {
            public int $count = 0;

            public function log($level, string|\Stringable $message, array $context = []): void {
                $this->count++;
            }
        };
        $watched = new WatchedDnsResolver($inner, $logger, []);
        for ($i = 0; $i < WatchedDnsResolver::NAMES_MAX + 50; $i++) {
            $watched->resolve('h' . $i . '.example');
        }
        self::assertSame(WatchedDnsResolver::NAMES_MAX, $logger->count);
    }
}
