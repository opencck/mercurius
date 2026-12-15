<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\Http;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Tool\Guard\AddressGuard;
use OpenCCK\App\Agent\Tool\Guard\AddressRefused;
use OpenCCK\Infrastructure\Http\DohResolver;

/** spec: brief/agent-loop.md#dns-при-vless — the web tools through the tunnel ask DNS over HTTPS through it as well */
final class DohResolverTest extends AsyncTestCase {
    /** @var list<string> */
    private array $asked = [];

    /** @param array<string, string|null> $answers by the URL asked */
    private function resolver(array $answers, float &$now = 0.0): DohResolver {
        return new DohResolver(function (string $url) use ($answers): ?string {
            $this->asked[] = $url;
            return $answers[$url] ?? null;
        }, static function () use (&$now): float {
            return $now;
        });
    }

    private const A = 'https://1.1.1.1/dns-query?name=example.com&type=A';
    private const AAAA = 'https://1.1.1.1/dns-query?name=example.com&type=AAAA';

    public function testTheAddressesOfBothKindsAreTakenAndKept(): void {
        $now = 0.0;
        $doh = $this->resolver([
            self::A => '{"Status":0,"Answer":[{"name":"example.com","type":5,"TTL":60,"data":"cdn.example.net."},{"name":"cdn.example.net","type":1,"TTL":30,"data":"93.184.216.34"}]}',
            self::AAAA => '{"Status":0,"Answer":[{"type":28,"TTL":30,"data":"2606:2800:220:1::1"}]}',
        ], $now);

        self::assertSame(['93.184.216.34', '2606:2800:220:1::1'], $doh('Example.COM.'));
        $doh('example.com');
        self::assertCount(2, $this->asked, 'kept for the TTL');
        $now = 31.0;
        $doh('example.com');
        self::assertCount(4, $this->asked);
    }

    public function testAnAnswerThatIsNotOneGivesNothing(): void {
        $doh = $this->resolver([
            self::A => '{"Status":0,"Answer":[{"type":1,"TTL":30,"data":"not an address"},{"type":1,"data":"10.0.0.1"}]}',
            self::AAAA => 'not json',
        ]);
        self::assertSame(['10.0.0.1'], $doh('example.com'), 'only addresses; the guard then judges them');
        self::assertSame([], $this->resolver([])('example.com'), 'no answer at all');
        self::assertSame([], $this->resolver([])('bad name'), 'not a host name: not even asked');
    }

    public function testAHostTheOwnerAllowedIsResolvedByTheLocalDnsAndTheOthersThroughTheTunnel(): void {
        $local = [];
        $guard = new AddressGuard($this->resolver([self::A => '{"Status":0,"Answer":[{"type":1,"TTL":60,"data":"93.184.216.34"}]}'])(...), null, static function (string $host) use (&$local): array {
            $local[] = $host;
            return ['172.18.0.5'];
        });
        self::assertSame(['172.18.0.5'], $guard->permitting('postgres')->resolve('postgres'));
        self::assertSame(['93.184.216.34'], $guard->permitting('postgres')->resolve('example.com'));
        self::assertSame(['postgres'], $local, 'only the allowed host asked the local DNS');
    }

    public function testTheGuardRefusesAnInternalAddressFoundThroughTheTunnel(): void {
        $doh = $this->resolver([
            'https://1.1.1.1/dns-query?name=169.254.169.254.nip.io&type=A' => '{"Status":0,"Answer":[{"type":1,"TTL":60,"data":"169.254.169.254"}]}',
        ]);
        $this->expectException(AddressRefused::class);
        (new AddressGuard($doh(...)))->resolve('169.254.169.254.nip.io');
    }
}
