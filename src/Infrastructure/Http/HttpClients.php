<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Http;

use Amp\Http\Client\Connection\DefaultConnectionFactory;
use Amp\Http\Client\Connection\UnlimitedConnectionPool;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Socket\DnsSocketConnector;
use Mercurius\Connectors\RouteFactory;
use OpenCCK\App\Agent\Tool\Guard\AddressGuard;
use Psr\Log\LoggerInterface;
use SensitiveParameter;

/**
 * HTTP clients of the application. A route URI (VLESS, proxy) makes all connections of the client go through it;
 * connections are pooled, so a VLESS tunnel is not opened per request.
 */
final class HttpClients {
    public static function create(#[SensitiveParameter] ?string $routeUri = null, ?LoggerInterface $logger = null): HttpClient {
        $connector = RouteFactory::fromUri($routeUri, $logger);

        return (new HttpClientBuilder())
            ->usingPool(new UnlimitedConnectionPool(new DefaultConnectionFactory($connector)))
            ->retry(0)
            ->build();
    }

    /**
     * A client for agent tools: direct route, every dialed address checked by the guard, redirects handled by the tool.
     */
    public static function guarded(AddressGuard $guard): HttpClient {
        return (new HttpClientBuilder())
            ->usingPool(new UnlimitedConnectionPool(new DefaultConnectionFactory(new GuardedConnector(new DnsSocketConnector(), $guard))))
            ->followRedirects(0)
            ->retry(0)
            ->build();
    }

    /**
     * A client for the web tools sent through the tunnel (WEB_TOOLS_ROUTE=vless): the guard resolves by DNS over HTTPS
     * through the same route (DohResolver) and checks every address, and the route dials the checked address — the
     * same protection as the direct client, with nothing asked of the local DNS. Redirects are the tool's.
     *
     * spec: brief/agent-loop.md#dns-при-vless — веб-инструменты через туннель
     */
    public static function tunnelled(#[SensitiveParameter] string $routeUri, AddressGuard $guard, ?LoggerInterface $logger = null): HttpClient {
        return (new HttpClientBuilder())
            ->usingPool(new UnlimitedConnectionPool(new DefaultConnectionFactory(new GuardedConnector(RouteFactory::fromUri($routeUri, $logger), $guard))))
            ->followRedirects(0)
            ->retry(0)
            ->build();
    }

    /**
     * The fetch of DohResolver over a client: a GET of DNS in JSON, 5 seconds at most; null — no answer.
     *
     * @return \Closure(string): ?string
     */
    public static function dohFetch(HttpClient $http): \Closure {
        return static function (string $url) use ($http): ?string {
            try {
                $request = new \Amp\Http\Client\Request($url);
                $request->setHeader('accept', 'application/dns-json');
                $request->setTransferTimeout(5);
                $request->setBodySizeLimit(65_536);
                $response = $http->request($request, new \Amp\TimeoutCancellation(5));
                return $response->getStatus() === 200 ? $response->getBody()->buffer() : null;
            } catch (\Throwable) {
                return null;
            }
        };
    }

    /**
     * A client for addresses that come from outside (a link in the answer of a provider): through the route when one is
     * set — the name is resolved on its far side and only checked by name here (NamedRouteConnector) — and directly
     * with the local check of every address otherwise. Redirects are the caller's.
     *
     * spec: brief/agent-loop.md#прокси-по-умолчанию — при VLESS имя резолвит сервер VLESS
     */
    public static function guardedRoute(#[SensitiveParameter] ?string $routeUri, AddressGuard $guard, ?LoggerInterface $logger = null): HttpClient {
        if ($routeUri === null || trim($routeUri) === '') {
            return self::guarded($guard);
        }
        return (new HttpClientBuilder())
            ->usingPool(new UnlimitedConnectionPool(new DefaultConnectionFactory(new NamedRouteConnector(RouteFactory::fromUri($routeUri, $logger), $guard))))
            ->followRedirects(0)
            ->retry(0)
            ->build();
    }
}
