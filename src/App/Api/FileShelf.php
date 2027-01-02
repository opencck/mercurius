<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Closure;
use Psr\Log\LoggerInterface;
use Throwable;

use function Amp\File\createDirectoryRecursively;
use function Amp\File\deleteFile;
use function Amp\File\move;
use function Amp\File\openFile;
use function Amp\File\write;

/**
 * Files of chats too big for the memory and the base, on the disk of the application: a file the agent sent is copied
 * here in parts and given later as a stream, so it is watched and saved from the client whatever messenger carried it,
 * and after a restart too. The shelf has a bound of bytes: the oldest files go first when a new one needs the room, and
 * a file that fits neither the bound nor the disk is not taken. A file lies under hashes of its chat and id, its name
 * beside it.
 *
 * spec: brief/client-app.md#большие-файлы-чатов
 */
final class FileShelf {
    /** the largest file, the most a local server of the Bot API takes from a bot */
    public const FILE_MAX = 2_000_000_000;
    public const TOTAL_DEFAULT_MB = 4096;
    /** room the disk keeps beside a file */
    public const SPARE = 1_000_000_000;
    /** the chat of a file of a place: the id is then `<entry>:<no>` of the feed */
    public const FEED = 'feed';
    /** the chat of an upload no message names yet, and the seconds it waits for one */
    public const UPLOAD = 'upload';
    private const UPLOAD_KEPT = 2 * \Mercurius\Messenger\Websocket\WebsocketMessenger::BIG_TTL;
    private const CHUNK = 1_048_576;

    /** @var array<string, int> bytes of the files coming now, by the path they are written to */
    private array $coming = [];
    /** @var Closure(): ?float */
    private readonly Closure $free;

    /** @param (Closure(): ?float)|null $free the free bytes of the disk; null — not known */
    public function __construct(
        private readonly string $root,
        private readonly int $total,
        private readonly LoggerInterface $logger,
        ?Closure $free = null,
    ) {
        $this->free = $free ?? function (): ?float {
            $free = @disk_free_space(is_dir($this->root) ? $this->root : dirname($this->root));
            return $free === false ? null : $free;
        };
    }

    /** The bound of bytes by APP_FILES_DISK_MB: empty or not a number — the default, 0 — nothing is kept. */
    public static function totalOf(?string $megabytes): int {
        $value = trim((string) $megabytes);
        return ($value !== '' && ctype_digit($value) ? (int) $value : self::TOTAL_DEFAULT_MB) * 1_048_576;
    }

    /** The largest file the shelf takes. */
    public function max(): int {
        return min(self::FILE_MAX, $this->total);
    }

    /** Copies the file at `$path`; false — it is not kept (too big, no room, the disk failed). */
    public function keep(string $chat, string $id, string $name, string $path): bool {
        clearstatcache(true, $path);
        $size = @filesize($path);
        if ($size === false) {
            return false;
        }
        $part = $this->begin($size);
        if ($part === null) {
            return false;
        }
        try {
            $in = openFile($path, 'r');
            try {
                $out = openFile($part, 'w');
                try {
                    while (($chunk = $in->read(length: self::CHUNK)) !== null) {
                        $out->write($chunk);
                    }
                } finally {
                    $out->close();
                }
            } finally {
                $in->close();
            }
        } catch (Throwable $e) {
            $this->logger->warning('A big file of a chat was not kept', ['size' => $size, 'error' => $e->getMessage()]);
            $this->abandon($part);
            return false;
        }
        return $this->adopt($part, $chat, $id, $name);
    }

    /** Keeps a file held in the memory: a player reads it by parts while the memory may let it go. */
    public function put(string $chat, string $id, string $name, string $bytes, bool $evict = true): bool {
        $part = $this->begin(strlen($bytes), $evict);
        if ($part === null) {
            return false;
        }
        try {
            write($part, $bytes);
        } catch (Throwable $e) {
            $this->logger->warning('A file of a chat was not kept', ['error' => $e->getMessage()]);
            $this->abandon($part);
            return false;
        }
        return $this->adopt($part, $chat, $id, $name);
    }

    /**
     * Room for a file of `$size` bytes that comes by parts: the path to write it to, then `adopt()` or `abandon()` it;
     * null — it does not fit. The room is taken at once, so two files coming together do not both count on it. Without
     * `$evict` no file leaves for it: a full shelf refuses.
     */
    public function begin(int $size, bool $evict = true): ?string {
        $free = ($this->free)();
        $coming = array_sum($this->coming);
        if ($size > $this->max() || $size + $coming > $this->total || ($free !== null && $free < $size + $coming + self::SPARE)) {
            $this->logger->warning('A big file of a chat was not taken', ['size' => $size, 'max' => $this->max(), 'coming' => $coming, 'free' => $free]);
            return null;
        }
        $part = $this->root . '/parts/' . bin2hex(random_bytes(12));
        $this->coming[$part] = $size;
        try {
            createDirectoryRecursively(dirname($part), 0700);
            // what a process that died was writing, and what was uploaded and never sent
            foreach (self::paths($this->root . '/parts/*') as $old) {
                if (!isset($this->coming[$old])) {
                    deleteFile($old);
                }
            }
            $this->older(self::UPLOAD, self::UPLOAD_KEPT);
            if ($evict) {
                $this->makeRoom($size + $coming);
            } elseif ($this->used() + $size + $coming > $this->total) {
                unset($this->coming[$part]);
                return null;
            }
        } catch (Throwable $e) {
            unset($this->coming[$part]);
            $this->logger->warning('A big file of a chat was not taken', ['size' => $size, 'error' => $e->getMessage()]);
            return null;
        }
        return $part;
    }

    /** The file written at `$part` is whole: it becomes the file `$id` of the chat. */
    public function adopt(string $part, string $chat, string $id, string $name): bool {
        $target = $this->at($chat, $id);
        try {
            createDirectoryRecursively(dirname($target), 0700);
            write($target . '.name', $name);
            move($part, $target);
            return true;
        } catch (Throwable $e) {
            $this->logger->warning('A big file of a chat was not kept', ['error' => $e->getMessage()]);
            $this->abandon($part);
            return false;
        } finally {
            unset($this->coming[$part]);
        }
    }

    /** The file that was coming did not come whole. */
    public function abandon(string $part): void {
        unset($this->coming[$part]);
        $this->remove($part);
    }

    /** An upload was named in a message: it becomes a file of that chat. */
    public function settle(string $id, string $chat): bool {
        $file = $this->find(self::UPLOAD, $id);
        if ($file === null) {
            return false;
        }
        $this->coming[$file['path']] = 0;
        $done = $this->adopt($file['path'], $chat, $id, $file['name']);
        $this->forget(self::UPLOAD, $id);
        return $done;
    }

    public function has(string $chat, string $id): bool {
        return is_file($this->at($chat, $id));
    }

    /** @return array{path: string, name: string, size: int}|null */
    public function find(string $chat, string $id): ?array {
        $path = $this->at($chat, $id);
        clearstatcache(true, $path);
        $size = is_file($path) ? @filesize($path) : false;
        if ($size === false) {
            return null;
        }
        $name = @file_get_contents($path . '.name');
        return ['path' => $path, 'name' => $name === false || $name === '' ? 'file' : $name, 'size' => $size];
    }

    public function forget(string $chat, string $id): void {
        $this->remove($this->at($chat, $id));
    }

    /** The chat is deleted: its files go. */
    public function forgetChat(string $chat): void {
        $dir = $this->root . '/' . sha1($chat);
        foreach (self::files($dir) as $path) {
            $this->remove($path);
        }
        @rmdir($dir);
    }

    /** Files of places older than `$days` days go with their entries; 0 keeps all. */
    public function prune(int $days): void {
        if ($days > 0) {
            $this->older(self::FEED, $days * 86_400);
        }
    }

    private function older(string $chat, int $seconds): void {
        clearstatcache();
        foreach (self::files($this->root . '/' . sha1($chat)) as $path) {
            if ((int) @filemtime($path) < time() - $seconds) {
                $this->remove($path);
            }
        }
    }

    private function at(string $chat, string $id): string {
        return $this->root . '/' . sha1($chat) . '/' . sha1($id);
    }

    /** Bytes of the files on the shelf. */
    public function used(): int {
        return array_sum(array_column($this->all(), 2));
    }

    /** The bound of the shelf. */
    public function total(): int {
        return $this->total;
    }

    /** The age of a file moved here is that of its message: it leaves in its own turn, not as the newest. */
    public function stamp(string $chat, string $id, int $at): void {
        $path = $this->at($chat, $id);
        if (is_file($path)) {
            touch($path, $at, $at);
            clearstatcache(true, $path);
        }
    }

    /** @return list<array{int, string, int}> the time, the path and the size of every file, the oldest first */
    private function all(): array {
        $kept = [];
        clearstatcache();
        foreach (self::paths($this->root . '/*') as $dir) {
            foreach (self::files($dir) as $path) {
                $kept[] = [(int) @filemtime($path), $path, (int) @filesize($path)];
            }
        }
        sort($kept);
        return $kept;
    }

    /** The oldest files leave until `$size` more bytes fit the bound; the log says how many. */
    private function makeRoom(int $size): void {
        $kept = $this->all();
        $used = array_sum(array_column($kept, 2));
        [$files, $gone] = [0, 0];
        foreach ($kept as [, $path, $bytes]) {
            if ($used + $size <= $this->total) {
                break;
            }
            $this->remove($path);
            $used -= $bytes;
            $files++;
            $gone += $bytes;
        }
        if ($files > 0) {
            $this->logger->notice('The shelf of files is full: the oldest left', ['files' => $files, 'bytes' => $gone, 'oldest_days' => intdiv(max(0, time() - $kept[0][0]), 86_400)]);
        }
    }

    private function remove(string $path): void {
        foreach ([$path, $path . '.name'] as $file) {
            // a file just moved away is still a file to the cache of stat
            clearstatcache(true, $file);
            if (is_file($file)) {
                try {
                    deleteFile($file);
                } catch (Throwable $e) {
                    $this->logger->warning('A big file of a chat was not deleted', ['error' => $e->getMessage()]);
                }
            }
        }
    }

    /** @return list<string> */
    private static function paths(string $pattern): array {
        $found = glob($pattern, GLOB_NOSORT);
        return $found === false ? [] : $found;
    }

    /** @return list<string> the kept files of a folder, without their names and unfinished copies */
    private static function files(string $dir): array {
        return array_values(array_filter(self::paths($dir . '/*'), static fn(string $p): bool => preg_match('~/[0-9a-f]{40}$~D', $p) === 1));
    }
}
