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
    private const CHUNK = 1_048_576;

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
        $free = ($this->free)();
        if ($size === false || $size > $this->max() || ($free !== null && $free < $size + self::SPARE)) {
            $this->logger->warning('A big file of a chat was not kept', ['size' => $size, 'max' => $this->max(), 'free' => $free]);
            return false;
        }
        $target = $this->at($chat, $id);
        $part = $target . '.' . bin2hex(random_bytes(6)) . '.part';
        try {
            createDirectoryRecursively(dirname($target), 0700);
            $this->makeRoom($size);
            $in = openFile($path, 'r');
            try {
                $out = openFile($part, 'x');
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
            write($target . '.name', $name);
            move($part, $target);
            return true;
        } catch (Throwable $e) {
            @unlink($part);
            $this->logger->warning('A big file of a chat was not kept', ['size' => $size, 'error' => $e->getMessage()]);
            return false;
        }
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
        $before = time() - $days * 86_400;
        clearstatcache();
        foreach ($days > 0 ? self::files($this->root . '/' . sha1(self::FEED)) : [] as $path) {
            if ((int) @filemtime($path) < $before) {
                $this->remove($path);
            }
        }
    }

    private function at(string $chat, string $id): string {
        return $this->root . '/' . sha1($chat) . '/' . sha1($id);
    }

    /** The oldest files leave until `$size` more bytes fit the bound. */
    private function makeRoom(int $size): void {
        $kept = [];
        $used = 0;
        clearstatcache();
        foreach (self::paths($this->root . '/*') as $dir) {
            foreach (self::files($dir) as $path) {
                $bytes = (int) @filesize($path);
                $kept[] = [(int) @filemtime($path), $path, $bytes];
                $used += $bytes;
            }
        }
        sort($kept);
        foreach ($kept as [, $path, $bytes]) {
            if ($used + $size <= $this->total) {
                return;
            }
            $this->remove($path);
            $used -= $bytes;
        }
    }

    private function remove(string $path): void {
        foreach ([$path, $path . '.name'] as $file) {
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
