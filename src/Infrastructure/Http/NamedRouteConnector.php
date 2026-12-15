<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Http;

use Amp\Cancellation;
use Amp\Socket\ConnectContext;
use Amp\Socket\ConnectException;
use Amp\Socket\Socket;
use Amp\Socket\SocketAddress;
use Amp\Socket\SocketConnector;
use OpenCCK\App\Agent\Tool\Guard\AddressGuard;
use OpenCCK\App\Agent\Tool\Guard\AddressRefused;

/**
 * A connector over a route (VLESS, a proxy) for addresses that come from outside: the name goes to the route as it is
 * and is resolved on its far side — nothing is asked of the local DNS — so only what is visible here is checked: an
 * internal literal address and a name without a dot (a service of the compose project, localhost) are refused. Whether a
 * name resolves to an internal address of the far side cannot be seen from here; that is the cost of the route, and the
 * reason a direct client with a local check (GuardedConnector) stays the choice where no route is set.
 *
 * spec: brief/agent-loop.md#прокси-по-умолчанию — при VLESS имя резолвит сервер VLESS
 * ref: docs/notes/amphp-vless.md:L61, L236 — имя уходит в заголовке VLESS, итоговый адрес с нашей стороны не виден
 */
final class NamedRouteConnector implements SocketConnector {
    public function __construct(
        private readonly SocketConnector $route,
        private readonly AddressGuard $guard,
    ) {}

    public function connect(SocketAddress|string $uri, ?ConnectContext $context = null, ?Cancellation $cancellation = null): Socket {
        $uri = (string) $uri;
        $authority = preg_replace('#^tcp://#i', '', $uri) ?? $uri;
        if (str_contains($authority, '://') || preg_match('#^\[?([^\]]+?)\]?:(\d+)$#', $authority, $match) !== 1) {
            throw new ConnectException(sprintf('Unsupported address %s', $uri));
        }
        try {
            $this->guard->checkName($match[1]);
        } catch (AddressRefused $e) {
            throw new ConnectException($e->getMessage(), 0, $e);
        }
        return $this->route->connect($uri, $context, $cancellation);
    }
}
