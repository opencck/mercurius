<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\Http;

use Amp\Cancellation;
use Amp\PHPUnit\AsyncTestCase;
use Amp\Socket\ConnectContext;
use Amp\Socket\ConnectException;
use Amp\Socket\Socket;
use Amp\Socket\SocketAddress;
use Amp\Socket\SocketConnector;
use OpenCCK\App\Agent\Tool\Guard\AddressGuard;
use OpenCCK\Infrastructure\Http\NamedRouteConnector;

/** spec: brief/agent-loop.md#прокси-по-умолчанию — a route resolves the name on its far side; here only the name is checked */
final class NamedRouteConnectorTest extends AsyncTestCase {
    /** @var list<string> */
    public array $dialed = [];
    /** @var list<string> */
    public array $resolved = [];

    private function connector(?string $permitted = null): NamedRouteConnector {
        $route = new class($this) implements SocketConnector {
            public function __construct(private readonly NamedRouteConnectorTest $test) {}

            public function connect(SocketAddress|string $uri, ?ConnectContext $context = null, ?Cancellation $cancellation = null): Socket {
                $this->test->dialed[] = (string) $uri;
                throw new ConnectException('stop here');
            }
        };
        $guard = new AddressGuard(function (string $host): array {
            $this->resolved[] = $host;
            return ['10.0.0.1'];
        });
        return new NamedRouteConnector($route, $permitted === null ? $guard : $guard->permitting($permitted));
    }

    private function dial(NamedRouteConnector $c, string $uri): ?string {
        try {
            $c->connect($uri);
        } catch (ConnectException $e) {
            return $e->getMessage();
        }
        return null;
    }

    public function testANameGoesToTheRouteUnresolved(): void {
        self::assertSame('stop here', $this->dial($this->connector(), 'tcp://cdn.provider.example:443'));
        self::assertSame(['tcp://cdn.provider.example:443'], $this->dialed);
        self::assertSame([], $this->resolved, 'nothing is asked of the local DNS');
    }

    public function testAnInternalLiteralAndANameWithoutADotAreRefused(): void {
        foreach (['tcp://127.0.0.1:2053', 'tcp://[::1]:80', 'tcp://10.1.2.3:80', 'tcp://169.254.169.254:80', 'tcp://[::ffff:127.0.0.1]:80', 'tcp://localhost:80', 'tcp://postgres:5432'] as $uri) {
            $refusal = $this->dial($this->connector(), $uri);
            self::assertNotNull($refusal, $uri);
            self::assertNotSame('stop here', $refusal, $uri);
        }
        self::assertSame([], $this->dialed);
        self::assertSame([], $this->resolved);
    }

    public function testAPublicLiteralGoesThrough(): void {
        $this->dial($this->connector(), 'tcp://93.184.216.34:443');
        self::assertSame(['tcp://93.184.216.34:443'], $this->dialed);
    }

    public function testTheHostTheOwnerAllowedGoesThrough(): void {
        $this->dial($this->connector('postgres'), 'tcp://postgres:5432');
        self::assertSame(['tcp://postgres:5432'], $this->dialed);
    }

    public function testABadAddressIsRefused(): void {
        self::assertNotNull($this->dial($this->connector(), 'unix:///tmp/x'));
        self::assertSame([], $this->dialed);
    }
}
