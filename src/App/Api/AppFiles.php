<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Closure;

/**
 * The files of the chats of the messenger ws for the client app, in memory. Downloads: the bytes of every file a chat
 * carried — a file the bot sent (from the recorder of the adapter) and a file of a member's message — by the chat and
 * the id the events and the history name, the least recently used forgotten first past TOTAL_BYTES; a file larger than
 * FILE_MAX is not kept. Uploads: a file a member announced with `files.upload`, bound to that member and chat, until
 * its bytes arrive and a message of the member names it, or UPLOAD_TTL passes.
 *
 * spec: brief/client-app.md#файлы-клиентского-приложения
 * ref: references/hermes-agent/hermes_cli/web_routers/uploads.py@e96221f:L22-L55 (upload_chat_file) — a file of the
 *      browser is staged apart from the message and named in it later; the client never chooses where it goes. Here
 *      the stage is memory bounded by bytes, not a folder, and the name is cleaned as untrusted text
 */
final class AppFiles {
    public const TOTAL_BYTES = 256_000_000;
    public const FILE_MAX = 64_000_000;
    /** seconds an upload waits for its bytes and its message: the life of a ticket for each */
    public const UPLOAD_TTL = 2 * AppFileTickets::TTL;
    /** uploads waiting at once; the oldest is forgotten past it */
    public const UPLOADS_MAX = 1000;
    /** bytes of a file name */
    public const NAME_MAX = 255;

    /** @var array<string, array{name: string, mime: ?string, bytes: string}> by chat and id, the least recently used first */
    private array $kept = [];
    private int $bytes = 0;
    /** @var array<string, array{member: int, chat: string, name: string, mime: ?string, size: int, at: float, file: ?string}> */
    private array $uploads = [];
    /** @var Closure(): float */
    private readonly Closure $clock;

    /** @param (Closure(): float)|null $clock seconds */
    public function __construct(
        private readonly int $totalBytes = self::TOTAL_BYTES,
        private readonly int $fileMax = self::FILE_MAX,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn(): float => microtime(true);
    }

    /** Keeps the bytes of a file of a chat for download. */
    public function keep(string $chat, string $id, string $name, ?string $mime, string $bytes): void {
        $key = $chat . "\0" . $id;
        $this->forget($key);
        if (strlen($bytes) > $this->fileMax) {
            return;
        }
        $this->kept[$key] = ['name' => $name, 'mime' => $mime, 'bytes' => $bytes];
        $this->bytes += strlen($bytes);
        while ($this->bytes > $this->totalBytes && ($oldest = array_key_first($this->kept)) !== null && $oldest !== $key) {
            $this->forget($oldest);
        }
    }

    /**
     * A kept file of a chat; reading it makes it the most recently used.
     *
     * @return array{name: string, mime: ?string, bytes: string}|null
     */
    public function get(string $chat, string $id): ?array {
        $key = $chat . "\0" . $id;
        $file = $this->kept[$key] ?? null;
        if ($file !== null) {
            unset($this->kept[$key]);
            $this->kept[$key] = $file;
        }
        return $file;
    }

    public function has(string $chat, string $id): bool {
        return isset($this->kept[$chat . "\0" . $id]);
    }

    /** Bytes kept now. */
    public function bytes(): int {
        return $this->bytes;
    }

    /**
     * A chat event of the adapter, as the recorder passes it: a file the bot sent is kept by the id of its message.
     *
     * @param array<string, mixed> $frame
     */
    public function recorded(string $chat, array $frame): void {
        $id = $frame['id'] ?? null;
        $content = $frame['content_base64'] ?? null;
        if (($frame['type'] ?? null) !== 'file' || !is_string($id) || !is_string($content) || intdiv(strlen($content), 4) * 3 > $this->fileMax) {
            return;
        }
        $bytes = base64_decode($content, true);
        if ($bytes === false) {
            return;
        }
        /** @var mixed $given */
        $given = $frame['name'] ?? null;
        $name = is_string($given) ? self::cleanName($given) : null;
        $this->keep($chat, $id, $name ?? 'file', null, $bytes);
    }

    /** A file a member is about to upload into a chat: its id for `chat.submit`. */
    public function expect(int $memberId, string $chat, string $name, ?string $mime, int $size): string {
        $now = ($this->clock)();
        while (($old = array_key_first($this->uploads)) !== null && ($now - $this->uploads[$old]['at'] > self::UPLOAD_TTL || count($this->uploads) >= self::UPLOADS_MAX)) {
            unset($this->uploads[$old]);
        }
        $id = 'u' . bin2hex(random_bytes(12));
        $this->uploads[$id] = ['member' => $memberId, 'chat' => $chat, 'name' => $name, 'mime' => $mime, 'size' => $size, 'at' => $now, 'file' => null];
        return $id;
    }

    /**
     * An upload whose bytes have not come yet.
     *
     * @return array{member: int, chat: string, name: string, mime: ?string, size: int}|null
     */
    public function expected(string $id): ?array {
        $upload = $this->live($id);
        return $upload === null || $upload['file'] !== null ? null
            : ['member' => $upload['member'], 'chat' => $upload['chat'], 'name' => $upload['name'], 'mime' => $upload['mime'], 'size' => $upload['size']];
    }

    /** The bytes of an upload came and the adapter keeps them under `$fileId`. */
    public function arrived(string $id, string $fileId): void {
        if ($this->live($id) !== null) {
            $this->uploads[$id]['file'] = $fileId;
        }
    }

    /** The id the adapter knows an upload by, for its own member and chat only; null — not this member's, not come or gone. */
    public function claim(string $id, int $memberId, string $chat): ?string {
        $upload = $this->live($id);
        return $upload === null || $upload['member'] !== $memberId || $upload['chat'] !== $chat ? null : $upload['file'];
    }

    /** A message named the upload: it is not named again. */
    public function used(string $id): void {
        unset($this->uploads[$id]);
    }

    /**
     * A file name from a client or the bot as it may be shown and sent: the last part of a path, no control or format
     * characters, at most NAME_MAX bytes of UTF-8; null when nothing is left.
     */
    public static function cleanName(string $given): ?string {
        $name = mb_scrub(str_replace('\\', '/', $given), 'UTF-8');
        $name = substr($name, (int) strrpos('/' . $name, '/'));
        $name = trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', '', $name));
        $name = mb_strcut($name, 0, self::NAME_MAX, 'UTF-8');
        return $name === '' || $name === '.' || $name === '..' ? null : $name;
    }

    /** @return array{member: int, chat: string, name: string, mime: ?string, size: int, at: float, file: ?string}|null */
    private function live(string $id): ?array {
        $upload = $this->uploads[$id] ?? null;
        if ($upload !== null && ($this->clock)() - $upload['at'] > self::UPLOAD_TTL) {
            unset($this->uploads[$id]);
            return null;
        }
        return $upload;
    }

    private function forget(string $key): void {
        if (isset($this->kept[$key])) {
            $this->bytes -= strlen($this->kept[$key]['bytes']);
            unset($this->kept[$key]);
        }
    }
}
