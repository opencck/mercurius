<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\API\Handler;

use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Response;
use OpenCCK\App\Mcp\Http\McpOAuth;
use Throwable;

/**
 * What a client of Claude reads to sign in to /mcp: the metadata of the protected resource (at the root and at the
 * path of the entrance) and of the authorization server; registration of a client (JSON) and the token endpoint
 * (a form).
 *
 * spec: brief/network.md#требования-клиентов-claude-к-входу
 * ref: references/hermes-agent/evals/desktop_mcp_oauth/backend_http_fixture.py@e96221fa:L59-L114 — the documents and the
 *      two POST endpoints of the fixture
 */
final class McpWellKnownHandler implements RequestHandler {
    public const BODY_MAX = 16384;

    public function __construct(private readonly McpOAuth $oauth) {}

    public function handleRequest(Request $request): Response {
        $path = $request->getUri()->getPath();
        if ($request->getMethod() === 'GET') {
            return match ($path) {
                '/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource/mcp' => self::json(200, $this->oauth->metadataResource()),
                '/.well-known/oauth-authorization-server' => self::json(200, $this->oauth->metadataServer()),
                default => self::json(404, ['error' => 'not_found']),
            };
        }
        try {
            $request->getBody()->increaseSizeLimit(self::BODY_MAX + 1);
            $body = $request->getBody()->buffer(limit: self::BODY_MAX + 1);
        } catch (Throwable) {
            return self::json(413, ['error' => 'invalid_request', 'error_description' => 'too large']);
        }
        if (strlen($body) > self::BODY_MAX) {
            return self::json(413, ['error' => 'invalid_request', 'error_description' => 'too large']);
        }
        if ($path === '/mcp/register') {
            /** @var mixed $form */
            $form = json_decode($body, true);
            [$status, $answer] = is_array($form) ? $this->oauth->register($form) : [400, ['error' => 'invalid_client_metadata']];
            return self::json($status, $answer);
        }
        parse_str($body, $form);
        [$status, $answer] = $this->oauth->token($form);
        return self::json($status, $answer);
    }

    /** @param array<string, mixed> $body */
    private static function json(int $status, array $body): Response {
        return new Response($status, ['content-type' => 'application/json', 'cache-control' => 'no-store', 'pragma' => 'no-cache'], json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
