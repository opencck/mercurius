<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\API\Handler;

use Amp\ByteStream\StreamException;
use Amp\CancelledException;
use Amp\File\FilesystemException;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\Router;
use Amp\TimeoutCancellation;
use Closure;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use OpenCCK\App\Api\AppChats;
use OpenCCK\App\Api\AppFiles;
use OpenCCK\App\Api\AppFileTickets;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\MemberRepository;
use Psr\Log\LoggerInterface;

use function Amp\File\openFile;

/**
 * PUT /api/app/files/<ticket> — the bytes of a file the member announced with `files.upload`; GET
 * /api/app/files/<ticket> — a file a message of the chat carried, after `files.get`. The ticket is the only key: wrong,
 * expired, spent or of the other direction, or its member no longer writing (reading) in the chat, it is 404 with no
 * detail. An upload is read as a stream and cut off past the size it announced or past READ_TIMEOUT; the announced
 * sizes of the uploads read at once are reserved against IN_FLIGHT_MAX, and a member reads at most PER_MEMBER at once.
 * A download is a sandboxed attachment of a type the server found by the bytes, never a page.
 *
 * spec: brief/client-app.md#файлы-клиентского-приложения
 * ref: references/hermes-agent/hermes_cli/web_routers/uploads.py@e96221f:L36-L42 (upload_chat_file) — the size of a
 *      staged upload is checked against the cap, 413 past it; here the body is cut off while it is read instead of
 *      after it is spooled whole, and the cap is the size the client announced
 */
final class AppFilesHandler implements RequestHandler {
    /** bytes of the uploads read at once in this process */
    public const IN_FLIGHT_MAX = 256_000_000;
    /** uploads of one member read at once */
    public const PER_MEMBER = 3;
    /** seconds the body of an upload may take */
    public const READ_TIMEOUT = 120.0;
    /** types a client may get as they are: pictures, sound and video it shows from a blob, PDF and plain text */
    private const SHOWN = [
        'image/png', 'image/jpeg', 'image/gif', 'image/webp',
        'audio/ogg', 'audio/mpeg', 'audio/webm', 'audio/wav', 'audio/x-wav',
        'video/mp4', 'video/webm',
        'application/pdf', 'text/plain',
    ];
    /** bytes of the head of a file the type is found by */
    private const SNIFF = 65_536;

    private int $inFlight = 0;
    /** @var array<int, int> uploads being read, by member */
    private array $reading = [];
    /** @var Closure(): float */
    private readonly Closure $clock;

    /** @param (Closure(): float)|null $clock seconds, the clock of the tickets */
    public function __construct(
        private readonly AppFileTickets $tickets,
        private readonly AppFiles $files,
        private readonly WebsocketMessenger $messenger,
        private readonly AppChats $chats,
        private readonly MemberRepository $members,
        private readonly LoggerInterface $logger,
        private readonly int $inFlightMax = self::IN_FLIGHT_MAX,
        private readonly float $readTimeout = self::READ_TIMEOUT,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn(): float => microtime(true);
    }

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
        // the rights of now, not of when the ticket was given
        $member = $this->members->find($entry['member']);
        if ($member === null || !$this->chats->canWrite($member, $entry['chat'])) {
            $this->refused($entry['member'], 'rights');
            return self::status(404);
        }
        $size = $upload['size'];
        $declared = $request->getHeader('content-length');
        if ($declared !== null && (!ctype_digit($declared) || (int) $declared > $size)) {
            $this->refused($entry['member'], 'too_large');
            return self::status(413);
        }
        $memberId = $entry['member'];
        if (($this->reading[$memberId] ?? 0) >= self::PER_MEMBER) {
            $this->refused($memberId, 'busy');
            return self::status(429);
        }
        if ($this->inFlight + $size > $this->inFlightMax) {
            $this->refused($memberId, 'memory');
            return self::status(503);
        }
        $this->inFlight += $size;
        $this->reading[$memberId] = ($this->reading[$memberId] ?? 0) + 1;
        try {
            $bytes = $this->read($request, $size, $memberId);
        } finally {
            $this->inFlight -= $size;
            if (--$this->reading[$memberId] <= 0) {
                unset($this->reading[$memberId]);
            }
        }
        if ($bytes instanceof Response) {
            return $bytes;
        }
        if (($this->clock)() > $entry['expires']) {
            // the ticket ended while the body came: its bytes are not kept
            $this->files->dropped($entry['file']);
            $this->refused($memberId, 'expired');
            return self::status(410);
        }
        try {
            $this->files->arrived($entry['file'], $this->messenger->keepUpload('p' . $memberId, $upload['name'], $upload['mime'], $bytes));
        } catch (\OverflowException) {
            $this->refused($memberId, 'budget');
            return self::status(503);
        } catch (\InvalidArgumentException) {
            return self::status(413);
        }
        return new Response(204, ['cache-control' => 'no-store']);
    }

    /** The body, each part through the loop: no more than the announced size, no longer than the deadline. */
    private function read(Request $request, int $size, int $memberId): string|Response {
        $body = $request->getBody();
        $body->increaseSizeLimit($size + 1);
        $deadline = new TimeoutCancellation($this->readTimeout, 'the body of an upload took too long');
        $bytes = '';
        try {
            while (($chunk = $body->read($deadline)) !== null) {
                $bytes .= $chunk;
                if (strlen($bytes) > $size) {
                    $body->close();
                    $this->refused($memberId, 'too_large');
                    return self::status(413);
                }
            }
        } catch (CancelledException) {
            $body->close();
            $this->refused($memberId, 'timeout');
            return self::status(408);
        } catch (StreamException) {
            $this->refused($memberId, 'body');
            return self::status(413);
        }
        if (strlen($bytes) !== $size) {
            $this->refused($memberId, 'short');
            return self::status(400);
        }
        return $bytes;
    }

    private function get(string $ticket): Response {
        $entry = $this->tickets->take($ticket, AppFileTickets::DOWNLOAD);
        $member = $entry === null ? null : $this->members->find($entry['member']);
        if ($entry === null || !$member instanceof Member || !$this->chats->canRead($member, $entry['chat'])) {
            return self::status(404);
        }
        $file = $this->files->get($entry['chat'], $entry['file']);
        if ($file !== null) {
            return new Response(200, self::headers(self::type($file['bytes']), $file['name']), $file['bytes']);
        }
        $big = $this->files->shelved($entry['chat'], $entry['file']);
        return $big === null ? self::status(404) : $this->stream($big);
    }

    /**
     * A big file goes from the disk as a stream, never whole in the memory.
     *
     * spec: brief/client-app.md#большие-файлы-чатов
     *
     * @param array{path: string, name: string, size: int} $big
     */
    private function stream(array $big): Response {
        try {
            $file = openFile($big['path'], 'r');
            $head = $file->read(length: self::SNIFF) ?? '';
            $file->seek(0);
        } catch (FilesystemException | StreamException $e) {
            $this->logger->warning('A big file of a chat was not read', ['error' => $e->getMessage()]);
            return self::status(404);
        }
        $response = new Response(200, self::headers(self::type($head), $big['name']) + ['content-length' => (string) $big['size']], $file);
        $response->onDispose($file->close(...));
        return $response;
    }

    /** @return array<non-empty-string, string> */
    private static function headers(string $type, string $name): array {
        return [
            'content-type' => $type === 'text/plain' ? 'text/plain; charset=utf-8' : $type,
            'content-disposition' => "attachment; filename*=UTF-8''" . rawurlencode($name),
            'content-security-policy' => 'sandbox',
            'x-content-type-options' => 'nosniff',
            'cache-control' => 'no-store',
        ];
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
