<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\API\Handler;

use Amp\Http\Server\Middleware\Forwarded;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Response;
use Amp\Socket\InternetAddress;
use OpenCCK\App\Api\MiniAppEndpoint;

/**
 * POST /web/telegram — the Mini App asks for a code with its initData. The body is small and read with a cap; the
 * answer is never stored by a cache or a proxy and carries no CORS headers: only the page of the agent's own address
 * calls it.
 *
 * spec: brief/connections.md#вход-клиента-без-мессенджеров
 */
final class MiniAppHandler implements RequestHandler {
    private const MAX_BODY = 8192;

    public function __construct(private readonly MiniAppEndpoint $entrance) {}

    public function handleRequest(Request $request): Response {
        $request->getBody()->increaseSizeLimit(self::MAX_BODY);
        try {
            $body = $request->getBody()->buffer(limit: self::MAX_BODY);
        } catch (\Throwable) {
            $body = '';
        }
        [$status, $answer] = $this->entrance->handle($body, self::address($request));
        return new Response($status, [
            'content-type' => 'application/json; charset=utf-8',
            'cache-control' => 'no-store',
            'x-content-type-options' => 'nosniff',
        ], json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /** The address of the browser: the one the proxy forwarded, else the peer; the sign-in entrances limit by it. */
    public static function address(Request $request): string {
        if ($request->hasAttribute(Forwarded::class)) {
            /** @var mixed $forwarded */
            $forwarded = $request->getAttribute(Forwarded::class);
            if ($forwarded instanceof Forwarded) {
                return $forwarded->getFor()->getAddress();
            }
        }
        $peer = $request->getClient()->getRemoteAddress();
        return $peer instanceof InternetAddress ? $peer->getAddress() : $peer->toString();
    }
}
