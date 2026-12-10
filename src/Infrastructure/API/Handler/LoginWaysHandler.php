<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\API\Handler;

use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Response;

/**
 * `GET /web/login/ways`: which ways to sign in to the client app this agent offers, so the sign-in screen shows only
 * those buttons before any key exists. Nothing secret: only switches.
 *
 * spec: brief/client-app.md#вход-в-клиентское-приложение
 */
final class LoginWaysHandler implements RequestHandler {
    /** @param array{bot: bool, oidc: bool, miniApp: bool} $ways */
    public function __construct(private readonly array $ways) {}

    public function handleRequest(Request $request): Response {
        return new Response(200, [
            'content-type' => 'application/json',
            'cache-control' => 'no-store',
            'x-content-type-options' => 'nosniff',
        ], json_encode($this->ways, JSON_THROW_ON_ERROR));
    }
}
