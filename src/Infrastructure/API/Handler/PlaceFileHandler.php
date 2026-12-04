<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\API\Handler;

use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\Router;
use OpenCCK\App\Peer\PlaceFiles;

/**
 * GET /files/place/<sign> — a file of the feed of a place by a link GetPlaceFile gave, for half an hour and without
 * signing in: the sign names one file and is checked before anything is read. A wrong or old sign is 404, nothing more.
 *
 * spec: brief/network.md#чтение-мест-агентами
 */
final class PlaceFileHandler implements RequestHandler {
    public function __construct(private readonly PlaceFiles $files) {}

    public function handleRequest(Request $request): Response {
        /** @var mixed $args */
        $args = $request->hasAttribute(Router::class) ? $request->getAttribute(Router::class) : [];
        /** @var mixed $given */
        $given = is_array($args) ? ($args['sign'] ?? null) : null;
        $file = is_string($given) && strlen($given) <= 200 ? $this->files->byToken($given) : null;
        if ($file === null) {
            return new Response(404, ['content-type' => 'text/plain; charset=utf-8', 'cache-control' => 'no-store'], 'not found');
        }
        return new Response(200, [
            'content-type' => $file['mediaType'],
            'content-length' => (string) strlen($file['bytes']),
            'content-disposition' => 'inline; filename*=UTF-8\'\'' . rawurlencode($file['name']),
            'cache-control' => 'private, max-age=' . PlaceFiles::LINK_SECONDS,
            'x-content-type-options' => 'nosniff',
            // a page of the feed opened in a browser runs nothing
            'content-security-policy' => "default-src 'none'; img-src 'self'; media-src 'self'; style-src 'unsafe-inline'; sandbox",
        ], $file['bytes']);
    }
}
