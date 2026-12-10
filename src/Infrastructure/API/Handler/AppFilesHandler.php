<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\API\Handler;

use Amp\ByteStream\StreamException;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\Router;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use OpenCCK\App\Api\AppFiles;
use OpenCCK\App\Api\AppFileTickets;
use Psr\Log\LoggerInterface;

/**
 * PUT /api/app/files/<ticket> — the bytes of a file the member announced with `files.upload`; GET
 * /api/app/files/<ticket> — a file a message of the chat carried, after `files.get`. The ticket is the only key: wrong,
 * expired, spent or of the other direction, it is 404 with no detail. An upload is read as a stream and cut off past
 * the size it announced; a download is an attachment of a type the server found by the bytes, never a page.
 *
 * spec: brief/client-app.md#файлы-клиентского-приложения
 * ref: references/hermes-agent/hermes_cli/web_routers/uploads.py@e96221f:L36-L42 (upload_chat_file) — the size of a
 *      staged upload is checked against the cap, 413 past it; here the body is cut off while it is read instead of
 *      after it is spooled whole, and the cap is the size the client announced
 */
final class AppFilesHandler implements RequestHandler {
    /** types a client may get as they are: pictures, sound and video it shows from a blob, PDF and plain text */
    private const SHOWN = [
        'image/png', 'image/jpeg', 'image/gif', 'image/webp',
        'audio/ogg', 'audio/mpeg', 'audio/webm', 'audio/wav', 'audio/x-wav',
        'video/mp4', 'video/webm',
        'application/pdf', 'text/plain',
    ];
    /** bytes of the head of a file the type is found by */
    private const SNIFF = 65_536;

    public function __construct(
        private readonly AppFileTickets $tickets,
        private readonly AppFiles $files,
        private readonly WebsocketMessenger $messenger,
        private readonly LoggerInterface $logger,
    ) {}

    public function handleRequest(Request $request): Response {
        /** @var mixed $args */
        $args = $request->hasAttribute(Router::class) ? $request->getAttribute(Router::class) : [];
        /** @var mixed $given */
        $given = is_array($args) ? ($args['ticket'] ?? null) : null;
        $ticket = is_string($given) ? $given : '';
        return $request->getMethod() === 'PUT' ? $this->put($request, $ticket) : $this->get($ticket);
    }

    private function put(Request $request, string $ticket): Response {
        $entry = $this->tickets->take($ticket, AppFileTickets::UPLOAD);
        $upload = $entry === null ? null : $this->files->expected($entry['file']);
        if ($entry === null || $upload === null || $upload['member'] !== $entry['member'] || $upload['chat'] !== $entry['chat']) {
            return self::status(404);
        }
        $size = $upload['size'];
        $declared = $request->getHeader('content-length');
        if ($declared !== null && (!ctype_digit($declared) || (int) $declared > $size)) {
            $this->refused($entry['member'], 'too_large');
            return self::status(413);
        }
        // read as a stream, each part through the loop: the body may not grow past the size the client announced
        $body = $request->getBody();
        $body->increaseSizeLimit($size + 1);
        $bytes = '';
        try {
            while (($chunk = $body->read()) !== null) {
                $bytes .= $chunk;
                if (strlen($bytes) > $size) {
                    $body->close();
                    $this->refused($entry['member'], 'too_large');
                    return self::status(413);
                }
            }
        } catch (StreamException) {
            $this->refused($entry['member'], 'body');
            return self::status(413);
        }
        if (strlen($bytes) !== $size) {
            $this->refused($entry['member'], 'short');
            return self::status(400);
        }
        try {
            $this->files->arrived($entry['file'], $this->messenger->keepUpload($upload['name'], $upload['mime'], $bytes));
        } catch (\InvalidArgumentException) {
            return self::status(413);
        }
        return new Response(204, ['cache-control' => 'no-store']);
    }

    private function get(string $ticket): Response {
        $entry = $this->tickets->take($ticket, AppFileTickets::DOWNLOAD);
        $file = $entry === null ? null : $this->files->get($entry['chat'], $entry['file']);
        if ($file === null) {
            return self::status(404);
        }
        return new Response(200, [
            'content-type' => self::type($file['bytes']),
            'content-disposition' => "attachment; filename*=UTF-8''" . rawurlencode($file['name']),
            'x-content-type-options' => 'nosniff',
            'cache-control' => 'no-store',
        ], $file['bytes']);
    }

    /** The type the bytes show, if it is one a client may get; else bytes and nothing more. */
    private static function type(string $bytes): string {
        $finfo = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : false;
        $found = $finfo === false ? false : finfo_buffer($finfo, substr($bytes, 0, self::SNIFF));
        return is_string($found) && in_array($found, self::SHOWN, true) ? $found : 'application/octet-stream';
    }

    private function refused(int $memberId, string $reason): void {
        $this->logger->notice('App file refused', ['member' => $memberId, 'reason' => $reason]);
    }

    private static function status(int $status): Response {
        return new Response($status, ['content-type' => 'text/plain; charset=utf-8', 'cache-control' => 'no-store'], '');
    }
}
