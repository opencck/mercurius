<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Closure;
use Mercurius\Messenger\Websocket\WebsocketMessenger;

/**
 * The files of the chats of the messenger ws for the client app, in memory. Downloads: the bytes of every file a chat
 * carried — a file the bot sent (from the recorder of the adapter) and a file of a member's message — by the chat and
 * the id the events and the history name, the least recently used forgotten first past TOTAL_BYTES; a file larger than
 * FILE_MAX is not kept. Uploads: a file a member announced with `files.upload`, bound to that member and chat, until
 * its bytes arrive and a message of the member names it, or UPLOAD_TTL passes; a named one stays in the budget of the
 * member while the adapter keeps it for the agent (UPLOAD_KEPT). A member has at most MEMBER_UPLOADS uploads and
 * MEMBER_BYTES of them; past that, or past UPLOADS_MAX of all, a new one is refused and nobody else's is pushed out.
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
    /** seconds a named upload stays in the budget: as long as the adapter keeps its bytes */
    public const UPLOAD_KEPT = \Mercurius\Messenger\Websocket\WebsocketMessenger::UPLOAD_KEPT;
    /** uploads of all members at once */
    public const UPLOADS_MAX = 1000;
    /** uploads of one member at once, and their bytes: ten files of the largest size */
    public const MEMBER_UPLOADS = 20;
    public const MEMBER_BYTES = 10 * \Mercurius\Messenger\Websocket\WebsocketMessenger::UPLOAD_MAX;
    /** bytes of a file name */
    public const NAME_MAX = 255;

    /** @var array<string, array{name: string, mime: ?string, bytes: string}> by chat and id, the least recently used first */
    private array $kept = [];
    private int $bytes = 0;
    /** @var array<string, array{member: int, chat: string, name: string, mime: ?string, size: int, at: float, file: ?string, used: bool, voice: bool, duration: ?int, dictation: bool}> */
    private array $uploads = [];
    /** @var Closure(): float */
    private readonly Closure $clock;

    /** @param (Closure(): float)|null $clock seconds */
    public function __construct(
        private readonly int $totalBytes = self::TOTAL_BYTES,
        private readonly int $fileMax = self::FILE_MAX,
        ?Closure $clock = null,
        private readonly ?FileShelf $shelf = null,
    ) {
        $this->clock = $clock ?? static fn(): float => microtime(true);
    }

    /**
     * A big file of a chat on the disk; a file of a place lies there under the feed, whatever place reads it — whether
     * the file is of that place is the caller's check, made before the ticket.
     *
     * spec: brief/client-app.md#большие-файлы-чатов
     *
     * @return array{path: string, name: string, size: int}|null
     */
    public function shelved(string $chat, string $id): ?array {
        return $this->shelf?->find(self::shelfChat($chat), $id);
    }

    private static function shelfChat(string $chat): string {
        return str_starts_with($chat, WebsocketMessenger::PREFIX) ? $chat : FileShelf::FEED;
    }

    /** A file held in the memory goes to the disk, so a player may read it by parts for as long as it plays. */
    public function shelve(string $chat, string $id): void {
        $file = $this->shelved($chat, $id) === null ? $this->get($chat, $id) : null;
        if ($file !== null) {
            $this->shelf?->put(self::shelfChat($chat), $id, $file['name'], $file['bytes']);
        }
    }

    /** The largest file a member may upload: of any size the disk takes, else one the memory holds. */
    public function uploadMax(): int {
        return max(WebsocketMessenger::UPLOAD_MAX, $this->shelf?->max() ?? 0);
    }

    /** Where the bytes of a big upload are written; the shelf itself — its room is taken before the first byte. */
    public function shelf(): ?FileShelf {
        return $this->shelf;
    }

    /** A message of the chat named the upload: a big one becomes a file of that chat. */
    public function settle(string $fileId, string $chat): void {
        $this->shelf?->settle($fileId, $chat);
    }

    /** The chat is deleted: the files kept of it go. */
    public function forgetChat(string $chat): void {
        $this->shelf?->forgetChat($chat);
        foreach (array_keys($this->kept) as $key) {
            if (str_starts_with($key, $chat . "\0")) {
                $this->forget($key);
            }
        }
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
        if (($frame['type'] ?? null) === 'delete' && is_string($id)) {
            $this->shelf?->forget($chat, $id);
            return;
        }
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

    /**
     * A file a member is about to upload into a chat: its id for `chat.submit`; null — past a budget. A recorded voice
     * and the seconds a sound plays go with it to the message (spec: brief/client-app.md#голос-в-клиентском-приложении).
     */
    public function expect(int $memberId, string $chat, string $name, ?string $mime, int $size, bool $voice = false, ?int $duration = null, bool $dictation = false): ?string {
        $now = ($this->clock)();
        $count = 0;
        // a big upload lies on the disk: it does not spend the budget of the memory, the big ones share the disk
        $big = $size > WebsocketMessenger::UPLOAD_MAX;
        $bytes = $size;
        foreach ($this->uploads as $id => $upload) {
            if ($now - $upload['at'] > ($upload['used'] ? self::UPLOAD_KEPT : self::ttl($upload['size']))) {
                unset($this->uploads[$id]);
            } elseif ($upload['member'] === $memberId) {
                $count++;
                $bytes += $big === ($upload['size'] > WebsocketMessenger::UPLOAD_MAX) && !($big && $upload['used']) ? $upload['size'] : 0;
            }
        }
        if ($count >= self::MEMBER_UPLOADS || $bytes > ($big ? $this->uploadMax() : self::MEMBER_BYTES) || count($this->uploads) >= self::UPLOADS_MAX) {
            return null;
        }
        $id = 'u' . bin2hex(random_bytes(12));
        $this->uploads[$id] = ['member' => $memberId, 'chat' => $chat, 'name' => $name, 'mime' => $mime, 'size' => $size, 'at' => $now, 'file' => null, 'used' => false, 'voice' => $voice, 'duration' => $duration, 'dictation' => $dictation];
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
        // a dictation is never a file of a message (spec: brief/client-app.md#диктовка-удержанием-пробела)
        return $upload === null || $upload['dictation'] || $upload['member'] !== $memberId || $upload['chat'] !== $chat ? null : $upload['file'];
    }

    /** The id the adapter knows a dictation of the member by, once its bytes came; null — not one, not come or gone. */
    public function dictation(string $id, int $memberId): ?string {
        $upload = $this->live($id);
        return $upload === null || !$upload['dictation'] || $upload['member'] !== $memberId ? null : $upload['file'];
    }

    /**
     * Whether a live upload is a recorded voice and how long it plays, as announced; an unknown one is neither.
     *
     * @return array{voice: bool, duration: ?int}
     */
    public function sound(string $id): array {
        $upload = $this->live($id);
        return ['voice' => $upload['voice'] ?? false, 'duration' => $upload['duration'] ?? null];
    }

    /** A message named the upload: it is not named again, and stays in the budget while the adapter keeps it. */
    public function used(string $id): void {
        if (isset($this->uploads[$id])) {
            $this->uploads[$id] = ['used' => true, 'at' => ($this->clock)()] + $this->uploads[$id];
        }
    }

    /**
     * The upload a message taken back had named: its id, good for another message of the same member and chat; null —
     * not one, or no longer kept.
     *
     * spec: brief/client-app.md#отзыв-сообщения
     */
    public function returned(string $fileId, int $memberId, string $chat): ?string {
        foreach ($this->uploads as $id => $upload) {
            if ($upload['file'] === $fileId && $upload['used'] && $upload['member'] === $memberId && $upload['chat'] === $chat) {
                $this->uploads[$id] = ['used' => false, 'at' => ($this->clock)()] + $upload;
                return $id;
            }
        }
        return null;
    }

    /** The bytes of an upload will not come: it leaves the budget. */
    public function dropped(string $id): void {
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

    /**
     * An upload not named yet and not expired.
     *
     * @return array{member: int, chat: string, name: string, mime: ?string, size: int, at: float, file: ?string, used: bool, voice: bool, duration: ?int, dictation: bool}|null
     */
    private function live(string $id): ?array {
        $upload = $this->uploads[$id] ?? null;
        if ($upload === null || $upload['used']) {
            return null;
        }
        if (($this->clock)() - $upload['at'] > self::ttl($upload['size'])) {
            unset($this->uploads[$id]);
            return null;
        }
        return $upload;
    }

    /** seconds an upload waits: a big one, and the other files of its message, may come for hours */
    private static function ttl(int $size): int {
        return $size > WebsocketMessenger::UPLOAD_MAX ? WebsocketMessenger::BIG_TTL : self::UPLOAD_TTL;
    }

    private function forget(string $key): void {
        if (isset($this->kept[$key])) {
            $this->bytes -= strlen($this->kept[$key]['bytes']);
            unset($this->kept[$key]);
        }
    }
}
