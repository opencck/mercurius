<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\API\Handler;

use Amp\ByteStream\ReadableIterableStream;
use Amp\ByteStream\ReadableStream;
use Amp\ByteStream\BufferException;
use Amp\ByteStream\StreamException;
use Amp\CancelledException;
use Amp\File\File;
use Amp\File\FilesystemException;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestBody;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\Router;
use Amp\TimeoutCancellation;
use Closure;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use OpenCCK\App\Api\AppBrowserControl;
use OpenCCK\App\Api\AppChatError;
use OpenCCK\App\Api\AppChats;
use OpenCCK\App\Api\AppFiles;
use OpenCCK\App\Api\AppFileTickets;
use OpenCCK\App\Api\FileExplorer;
use OpenCCK\App\Api\FileShelf;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\MemberRepository;
use Psr\Log\LoggerInterface;

use function Amp\ByteStream\buffer;
use function Amp\File\openFile;

/**
 * PUT /api/app/files/<ticket> — the bytes of a file the member announced with `files.upload`; GET
 * /api/app/files/<ticket> — a file a message of the chat carried, after `files.get`. The ticket is the only key: wrong,
 * expired, spent or of the other direction, or its member no longer writing (reading) in the chat, it is 404 with no
 * detail. An upload is read as a stream and cut off past the size it announced or past READ_TIMEOUT; the announced
 * sizes of the uploads read at once are reserved against IN_FLIGHT_MAX, and a member reads at most PER_MEMBER at once.
 * A big upload goes to the disk instead, and a player reads a file by parts with a ticket that serves many times.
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
    /** bytes of a file read from the disk at once */
    private const CHUNK = 262_144;
    /** seconds a file of the explorer may take */
    private const SOURCE_TIMEOUT = 3600;
    /** seconds the body of a big upload may be silent */
    public const BIG_IDLE = 120.0;

    private int $inFlight = 0;
    /** @var array<int, true> members whose big upload is coming now */
    private array $big = [];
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
        private readonly float $bigIdle = self::BIG_IDLE,
        /** the files of the explorer; null — it is not served */
        private readonly ?FileExplorer $explorer = null,
    ) {
        $this->clock = $clock ?? static fn(): float => microtime(true);
    }

    public function handleRequest(Request $request): Response {
        /** @var mixed $args */
        $args = $request->hasAttribute(Router::class) ? $request->getAttribute(Router::class) : [];
        /** @var mixed $given */
        $given = is_array($args) ? ($args['ticket'] ?? null) : null;
        $ticket = is_string($given) ? $given : '';
        return $request->getMethod() === 'PUT' ? $this->put($request, $ticket) : $this->get($ticket, $request->getHeader('range'));
    }

    /**
     * The file behind the address of a download, whole: for a peer that takes it over its connection.
     *
     * spec: brief/network.md#управление-по-a2a
     *
     * @return array{name: string, mediaType: string, bytes: string}|null null — no such file or it is bigger than `$max`
     */
    public function taken(string $ticket, int $max): ?array {
        $response = $this->get($ticket, null);
        if ($response->getStatus() !== 200 || (int) ($response->getHeader('content-length') ?? '0') > $max) {
            $response->getBody()->close();
            return null;
        }
        try {
            $bytes = buffer($response->getBody(), new TimeoutCancellation($this->readTimeout), $max);
        } catch (CancelledException | BufferException | StreamException) {
            $response->getBody()->close();
            return null;
        }
        $name = rawurldecode(explode("''", $response->getHeader('content-disposition') ?? '', 2)[1] ?? '');
        return ['name' => $name === '' ? 'file' : $name, 'mediaType' => explode(';', $response->getHeader('content-type') ?? '', 2)[0], 'bytes' => $bytes];
    }

    /** The bytes of a file a page of the browser asked for, from a peer; the status of HTTP. */
    public function given(string $ticket, string $bytes): int {
        $entry = $this->tickets->take($ticket, AppFileTickets::TAB_IN);
        return $entry === null ? 404 : $this->intoTab(new RequestBody($bytes), (string) strlen($bytes), $entry['member'], $entry['chat'], $entry['file'])->getStatus();
    }

    private function put(Request $request, string $ticket): Response {
        $entry = $this->tickets->take($ticket, AppFileTickets::UPLOAD, AppFileTickets::TAB_IN);
        if ($entry !== null && $entry['direction'] === AppFileTickets::TAB_IN) {
            return $this->intoTab($request->getBody(), $request->getHeader('content-length'), $entry['member'], $entry['chat'], $entry['file']);
        }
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
        if ($size > WebsocketMessenger::UPLOAD_MAX) {
            return $this->putBig($request, $entry, $upload);
        }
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

    /**
     * A big upload goes to the disk as it comes, by one at a time of a member; it may take hours, but not be silent longer
     * than BIG_IDLE. The rights are checked again when it is whole.
     *
     * spec: brief/client-app.md#большие-файлы-чатов
     *
     * @param array{device: int, member: int, chat: string, direction: string, file: string, expires: float} $entry
     * @param array{member: int, chat: string, name: string, mime: ?string, size: int} $upload
     */
    private function putBig(Request $request, array $entry, array $upload): Response {
        $memberId = $entry['member'];
        $shelf = $this->files->shelf();
        if ($shelf === null || isset($this->big[$memberId])) {
            $this->refused($memberId, 'busy');
            return self::status(429);
        }
        $part = $shelf->begin($upload['size']);
        if ($part === null) {
            $this->refused($memberId, 'disk');
            return self::status(507);
        }
        $this->big[$memberId] = true;
        $whole = false;
        try {
            $refused = $this->write($request, $part, $upload['size']);
            if ($refused !== null) {
                $this->refused($memberId, $refused[1]);
                return self::status($refused[0]);
            }
            $member = $this->members->find($memberId);
            if ($member === null || !$this->chats->canWrite($member, $entry['chat']) || $this->files->expected($entry['file']) === null) {
                $this->refused($memberId, 'rights');
                return self::status(404);
            }
            $id = $this->messenger->nameUpload('p' . $memberId, $upload['name'], $upload['mime'], $upload['size']);
            $whole = true;
            if (!$shelf->adopt($part, FileShelf::UPLOAD, $id, $upload['name'])) {
                return self::status(503);
            }
            $this->files->arrived($entry['file'], $id);
            return new Response(204, ['cache-control' => 'no-store']);
        } catch (\OverflowException) {
            $this->refused($memberId, 'budget');
            return self::status(503);
        } finally {
            unset($this->big[$memberId]);
            if (!$whole) {
                $shelf->abandon($part);
            }
        }
    }

    /** @return array{int, string}|null the status and the reason when the body did not come whole */
    private function write(Request $request, string $path, int $size): ?array {
        $body = $request->getBody();
        $body->increaseSizeLimit($size + 1);
        $got = 0;
        try {
            $file = openFile($path, 'w');
            try {
                while (($chunk = $body->read(new TimeoutCancellation($this->bigIdle, 'the body of an upload is silent'))) !== null) {
                    $got += strlen($chunk);
                    if ($got > $size) {
                        $body->close();
                        return [413, 'too_large'];
                    }
                    $file->write($chunk);
                }
            } finally {
                $file->close();
            }
        } catch (CancelledException) {
            $body->close();
            return [408, 'timeout'];
        } catch (StreamException | FilesystemException $e) {
            $this->logger->warning('A big upload was not written', ['error' => $e->getMessage()]);
            return [503, 'body'];
        }
        return $got === $size ? null : [400, 'short'];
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

    private function get(string $ticket, ?string $asked): Response {
        $player = $this->tickets->watched($ticket);
        $entry = $player ?? $this->tickets->take($ticket, AppFileTickets::DOWNLOAD, AppFileTickets::SOURCE, AppFileTickets::TAB_OUT);
        $member = $entry === null ? null : $this->members->find($entry['member']);
        if ($entry !== null && $entry['direction'] === AppFileTickets::SOURCE) {
            return $member === null ? self::status(404) : $this->source($member, $entry['chat'], $entry['file']);
        }
        if ($entry !== null && $entry['direction'] === AppFileTickets::TAB_OUT) {
            return $member === null ? self::status(404) : $this->fromTab($member, $entry['chat'], $entry['file']);
        }
        if ($entry === null || !$member instanceof Member || !$this->chats->canRead($member, $entry['chat'])) {
            return self::status(404);
        }
        $range = $player === null ? null : $asked;
        $big = $this->files->shelved($entry['chat'], $entry['file']);
        if ($big !== null) {
            return $this->stream($big, $player !== null, $range);
        }
        $file = $this->files->get($entry['chat'], $entry['file']);
        if ($file === null) {
            return self::status(404);
        }
        $size = strlen($file['bytes']);
        [$status, $start, $length, $more] = self::part($range, $size, $player !== null);
        return $length === 0 && $status === 416 ? new Response(416, $more) : new Response(
            $status,
            $more + self::headers(self::type($file['bytes']), $file['name']),
            $length === $size ? $file['bytes'] : substr($file['bytes'], $start, $length),
        );
    }

    private ?AppBrowserControl $tabs = null;

    /** spec: brief/internet.md#окна-страницы-и-браузера */
    public function useBrowser(AppBrowserControl $tabs): void {
        $this->tabs = $tabs;
    }

    /** A file of a member for a page that asks for one goes on to the browser as it comes and is kept nowhere here. */
    private function intoTab(RequestBody $body, ?string $declared, int $memberId, string $context, string $carried): Response {
        $member = $this->members->find($memberId);
        $size = AppBrowserControl::announced($carried);
        $tabs = $this->tabs;
        if ($tabs === null || $member === null || $size === null) {
            return self::status(404);
        }
        if ($declared !== null && $declared !== (string) $size) {
            $this->refused($memberId, 'too_large');
            return self::status(413);
        }
        if (($this->reading[$memberId] ?? 0) >= self::PER_MEMBER) {
            $this->refused($memberId, 'busy');
            return self::status(429);
        }
        $this->reading[$memberId] = ($this->reading[$memberId] ?? 0) + 1;
        $body->increaseSizeLimit($size + 1);
        try {
            $bytes = new ReadableIterableStream((function () use ($body): \Generator {
                while (($chunk = $body->read(new TimeoutCancellation($this->bigIdle, 'the body of an upload is silent'))) !== null) {
                    yield $chunk;
                }
            })());
            return $tabs->receive($member, $context, $carried, $bytes) ? new Response(204, ['cache-control' => 'no-store']) : self::status(409);
        } catch (AppChatError) {
            $this->refused($memberId, 'rights');
            return self::status(404);
        } finally {
            $body->close();
            if (--$this->reading[$memberId] <= 0) {
                unset($this->reading[$memberId]);
            }
        }
    }

    /** A file a page of the browser gave, as the browser reads it. */
    private function fromTab(Member $member, string $context, string $carried): Response {
        try {
            $file = $this->tabs?->fetch($member, $context, $carried);
        } catch (AppChatError) {
            $file = null;
        }
        if ($file === null) {
            $this->refused($member->id, 'tab');
            return self::status(404);
        }
        return $this->passed($file['body'], $file['name'], null);
    }

    /**
     * A file of the explorer, passed on as the sandbox reads it. The explorer asks the right once more.
     *
     * spec: brief/client-app.md#протокол-обозревателя
     */
    private function source(Member $member, string $source, string $path): Response {
        $opened = $this->explorer?->open($member, $source, $path, new TimeoutCancellation(self::SOURCE_TIMEOUT));
        if ($opened === null) {
            $this->refused($member->id, 'source');
            return self::status(404);
        }
        [$bytes, $size, $name] = $opened;
        return $this->passed($bytes, $name, $size);
    }

    /** Bytes of a file as they come, as an attachment of the type their beginning shows. */
    private function passed(ReadableStream $bytes, string $name, ?int $size): Response {
        try {
            $head = $bytes->read() ?? '';
        } catch (StreamException) {
            return self::status(404);
        }
        $body = new ReadableIterableStream((static function () use ($head, $bytes): \Generator {
            yield $head;
            while (($chunk = $bytes->read()) !== null) {
                yield $chunk;
            }
        })());
        $response = new Response(200, ($size === null ? [] : ['content-length' => (string) $size]) + self::headers(self::type($head), AppFiles::cleanName($name) ?? 'file'), $body);
        $response->onDispose($bytes->close(...));
        return $response;
    }

    /**
     * What part of a file is asked for, as one range of bytes (RFC 9110, 14); several ranges and a malformed one are
     * answered with the whole file.
     *
     * @return array{int, int, int, array<non-empty-string, string>} the status, the first byte, how many and the headers
     */
    private static function part(?string $range, int $size, bool $player): array {
        $headers = ['content-length' => (string) $size] + ($player ? ['accept-ranges' => 'bytes', 'x-accel-buffering' => 'no'] : []);
        if ($range === null || $size === 0 || preg_match('/^bytes=(\d{0,15})-(\d{0,15})$/D', trim($range)) !== 1 || trim($range) === 'bytes=-') {
            return [200, 0, $size, $headers];
        }
        [$from, $to] = array_pad(explode('-', substr(trim($range), strlen('bytes=')), 2), 2, '');
        $start = $from === '' ? max(0, $size - (int) $to) : (int) $from;
        $end = $from === '' || $to === '' ? $size - 1 : min($size - 1, (int) $to);
        if ($start >= $size || $start > $end) {
            return [416, 0, 0, ['content-range' => 'bytes */' . $size, 'cache-control' => 'no-store']];
        }
        return [206, $start, $end - $start + 1, ['content-length' => (string) ($end - $start + 1), 'content-range' => sprintf('bytes %d-%d/%d', $start, $end, $size)] + $headers];
    }

    /**
     * A big file goes from the disk as a stream, never whole in the memory; a player takes the part it plays.
     *
     * spec: brief/client-app.md#большие-файлы-чатов
     *
     * @param array{path: string, name: string, size: int} $big
     */
    private function stream(array $big, bool $player, ?string $range): Response {
        [$status, $start, $length, $more] = self::part($range, $big['size'], $player);
        if ($status === 416) {
            return new Response(416, $more);
        }
        try {
            $file = openFile($big['path'], 'r');
            $head = $file->read(length: self::SNIFF) ?? '';
            $file->seek($start);
        } catch (FilesystemException | StreamException $e) {
            $this->logger->warning('A big file of a chat was not read', ['error' => $e->getMessage()]);
            return self::status(404);
        }
        $response = new Response($status, $more + self::headers(self::type($head), $big['name']), new ReadableIterableStream(self::chunks($file, $length)));
        $response->onDispose($file->close(...));
        return $response;
    }

    /** @return \Generator<int, string> the next `$length` bytes of the file, as they are asked for */
    private static function chunks(File $file, int $length): \Generator {
        while ($length > 0) {
            $chunk = $file->read(length: min($length, self::CHUNK));
            if ($chunk === null) {
                return;
            }
            $length -= strlen($chunk);
            yield $chunk;
        }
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
