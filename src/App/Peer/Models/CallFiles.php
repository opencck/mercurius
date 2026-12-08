<?php

declare(strict_types=1);

namespace OpenCCK\App\Peer\Models;

use Amp\ByteStream\ReadableStream;
use Amp\Cancellation;
use Closure;
use Mercurius\Peer\A2a;
use Mercurius\Peer\Models\ModelCallError;
use Throwable;

use function Amp\File\createDirectoryRecursively;
use function Amp\File\deleteFile;
use function Amp\File\exists;
use function Amp\File\getModificationTime;
use function Amp\File\getSize;
use function Amp\File\listFiles;
use function Amp\File\openFile;
use function Amp\File\read;
use function Amp\File\write;
use function Mercurius\I18n\t;

/**
 * The files of the model calls of neighbours: what a receiver sends ahead of a call, and what a call made for it. They
 * lie on the disk in a folder per member, not in the base, and go as they come — in parts over a connection, as
 * one stream over HTTP — so a file of gigabytes is never held in memory. The owner sets the largest file
 * (A2A_MODEL_FILES_MAX, 2 GB by default, 0 — no limit); a file the disk cannot hold with room to spare, beside the files
 * still coming, is refused before its first byte. A member has at most OPEN_MAX files coming at once. A file not
 * finished when its connection closed, or silent for OPEN_IDLE seconds, is dropped; a finished one lives an hour.
 *
 * The references have no files of a model call in parts: hermes takes a file of a message whole.
 *
 * spec: brief/network.md#виды-моделей-и-файлы-соседа
 */
final class CallFiles {
    public const DEFAULT_MAX = 2_147_483_648;
    /** seconds a file lives after it was finished */
    public const KEEP = 3600;
    /** room the disk keeps beside a file */
    public const SPARE = 100_000_000;
    /** files of one member coming at once */
    public const OPEN_MAX = 4;
    /** seconds an unfinished file waits for its next part */
    public const OPEN_IDLE = 300;
    private const ID = '~^m-[0-9a-f]{24}$~D';

    /** @var array<string, array{next: int, got: int, size: int, gone: ?string, cancellation: ?Cancellation, name: string, mime: string, at: int, http?: true}> files being received: owner|id */
    private array $open = [];
    /** @var Closure(): int */
    private readonly Closure $clock;
    /** @var Closure(): ?float */
    private readonly Closure $free;

    /**
     * @param Closure(): ?int $max the largest file now; null — no limit
     * @param ?Closure(): ?float $free the free bytes of the disk of $root; null — not known
     * @param ?Closure(): int $clock
     */
    public function __construct(
        private readonly string $root,
        private readonly Closure $max,
        ?Closure $free = null,
        ?Closure $clock = null,
    ) {
        $this->free = $free ?? function (): ?float {
            $free = @disk_free_space(is_dir($this->root) ? $this->root : dirname($this->root));
            return $free === false ? null : $free;
        };
        $this->clock = $clock ?? static fn(): int => time();
    }

    /**
     * The largest file by the owner's setting: empty or not a number — 2 GB, 0 — no limit.
     */
    public static function modelFilesMax(?string $value): ?int {
        $value = trim((string) $value);
        if ($value === '' || !ctype_digit($value)) {
            return self::DEFAULT_MAX;
        }
        return (int) $value === 0 ? null : (int) $value;
    }

    /** A reference to a file of a call, as a request or an answer names it. */
    public static function ref(string $id): string {
        return A2a::SCHEME . $id;
    }

    /**
     * PutFilePart: one part of a file; the first names it and tells its size, the last finishes it.
     *
     * @param array<array-key, mixed> $params untrusted
     * @param ?Cancellation $gone the connection of the parts: a file not finished when it closes is dropped
     * @return array{file: string}
     * @throws ModelCallError
     */
    public function part(int $holder, array $params, ?Cancellation $gone = null): array {
        /** @var mixed $n */
        $n = $params['n'] ?? null;
        $raw = isset($params['raw']) && is_string($params['raw']) ? base64_decode($params['raw'], true) : false;
        if (!is_int($n) || $n < 0 || $raw === false || strlen($raw) > A2a::FILE_PART) {
            throw self::bad('part');
        }
        $last = ($params['last'] ?? false) === true;
        if ($n === 0) {
            /** @var mixed $size */
            $size = $params['size'] ?? null;
            if (!is_int($size) || $size < 0) {
                throw self::bad('size');
            }
            $id = $this->start($holder, self::name($params), isset($params['mime']) && is_string($params['mime']) ? $params['mime'] : '', $size, $gone);
        } else {
            $id = isset($params['file']) && is_string($params['file']) ? $params['file'] : '';
        }
        $key = $holder . '|' . $id;
        $open = $this->open[$key] ?? null;
        if ($open === null || preg_match(self::ID, $id) !== 1) {
            throw new ModelCallError('bad_request', null, null, null, t('peer.models.file_not_given'));
        }
        if ($n !== $open['next']) {
            $this->drop($holder, $id);
            throw self::bad('order');
        }
        $got = $open['got'] + strlen($raw);
        $max = ($this->max)();
        if (($max !== null && $got > $max) || $got > $open['size']) {
            $this->drop($holder, $id);
            throw new ModelCallError('bad_request', 'too_large', null, null, t('peer.models.too_large'));
        }
        try {
            $file = openFile($this->path($holder, $id), 'a');
            try {
                $file->write($raw);
            } finally {
                $file->close();
            }
        } catch (Throwable $e) {
            $this->drop($holder, $id);
            throw new ModelCallError('server', null, null, null, t('peer.models.file_not_given'));
        }
        $this->open[$key] = ['next' => $n + 1, 'got' => $got, 'at' => ($this->clock)()] + $open;
        if ($last) {
            $this->finish($holder, $id);
        }
        return ['file' => $id];
    }

    /**
     * GetFilePart: a part of a finished file of this member from $offset.
     *
     * @param array<array-key, mixed> $params untrusted
     * @return array{raw: string, last: bool}
     * @throws ModelCallError
     */
    public function getPart(int $holder, array $params): array {
        $id = isset($params['file']) && is_string($params['file']) ? $params['file'] : '';
        /** @var mixed $offset */
        $offset = $params['offset'] ?? 0;
        $file = $this->file($holder, $id);
        if ($file === null || !is_int($offset) || $offset < 0 || $offset > $file['size']) {
            throw new ModelCallError('bad_request', 'gone', null, null, t('peer.models.file_not_given'));
        }
        $handle = openFile($file['path'], 'r');
        try {
            $handle->seek($offset);
            $raw = '';
            while (strlen($raw) < A2a::FILE_PART && ($chunk = $handle->read(length: A2a::FILE_PART - strlen($raw))) !== null) {
                $raw .= $chunk;
            }
        } finally {
            $handle->close();
        }
        return ['raw' => base64_encode($raw), 'last' => $offset + strlen($raw) >= $file['size']];
    }

    /**
     * POST /a2a/model-files: the body goes to the disk as it comes. The sender signed the hash of the body: it is
     * checked after, and a file whose signature does not hold is dropped by the caller.
     *
     * @return array{string, string} the number of the file and the sha256 of its body
     * @throws ModelCallError
     */
    public function receive(int $holder, ReadableStream $body, string $name, string $mime, int $size, ?Cancellation $cancellation = null): array {
        if ($size < 0) {
            throw self::bad('size');
        }
        $id = $this->start($holder, self::name(['name' => $name]), $mime, $size, null);
        // a body over HTTP is held by the timeouts of the server: the sweep leaves it
        $this->open[$holder . '|' . $id]['http'] = true;
        $hash = hash_init('sha256');
        $got = 0;
        $max = ($this->max)();
        try {
            $file = openFile($this->path($holder, $id), 'w');
            try {
                while (($chunk = $body->read($cancellation)) !== null) {
                    $got += strlen($chunk);
                    if (($max !== null && $got > $max) || $got > $size) {
                        throw new ModelCallError('bad_request', 'too_large', null, null, t('peer.models.too_large'));
                    }
                    hash_update($hash, $chunk);
                    $file->write($chunk);
                }
            } finally {
                $file->close();
            }
        } catch (Throwable $e) {
            $this->drop($holder, $id);
            throw $e instanceof ModelCallError ? $e : new ModelCallError('network', null, null, null, t('peer.models.file_not_given'));
        }
        if (!isset($this->open[$holder . '|' . $id])) {
            $this->drop($holder, $id);
            throw new ModelCallError('network', null, null, null, t('peer.models.file_not_given'));
        }
        $this->finish($holder, $id);
        return [$id, hash_final($hash)];
    }

    /**
     * A file a call made for the member: it waits an hour for the receiver to take it.
     */
    public function keep(int $holder, string $name, string $mime, string $bytes): string {
        $id = 'm-' . bin2hex(random_bytes(12));
        $this->folder($holder);
        write($this->path($holder, $id), $bytes);
        $this->meta($holder, $id, self::name(['name' => $name]), $mime, strlen($bytes));
        return $id;
    }

    /**
     * A finished file of this member.
     *
     * @return array{path: string, name: string, mime: string, size: int}|null null — no such file, not finished, or another's
     */
    public function file(int $holder, string $id): ?array {
        if (preg_match(self::ID, $id) !== 1 || isset($this->open[$holder . '|' . $id])) {
            return null;
        }
        $path = $this->path($holder, $id);
        try {
            if (!exists($path . '.meta')) {
                return null;
            }
            /** @var mixed $meta */
            $meta = json_decode(read($path . '.meta'), true, 4);
        } catch (Throwable) {
            return null;
        }
        if (!is_array($meta)) {
            return null;
        }
        /** @var mixed $name */
        $name = $meta['name'] ?? null;
        /** @var mixed $mime */
        $mime = $meta['mime'] ?? null;
        /** @var mixed $size */
        $size = $meta['size'] ?? null;
        if (!is_string($name) || !is_string($mime) || !is_int($size)) {
            return null;
        }
        return ['path' => $path, 'name' => $name, 'mime' => $mime, 'size' => $size];
    }

    public function discard(int $holder, string $id): void {
        if (preg_match(self::ID, $id) === 1) {
            $this->drop($holder, $id);
        }
    }

    /**
     * Drops the finished files older than an hour and the unfinished ones silent for OPEN_IDLE seconds.
     *
     * @return int how many were dropped
     */
    public function sweep(): int {
        $dropped = 0;
        $now = ($this->clock)();
        foreach ($this->open as $key => $open) {
            if (!isset($open['http']) && $open['at'] <= $now - self::OPEN_IDLE) {
                $at = strpos($key, '|');
                $this->drop((int) substr($key, 0, (int) $at), substr($key, (int) $at + 1));
                ++$dropped;
            }
        }
        $before = $now - self::KEEP;
        try {
            $agentOwners = exists($this->root) ? listFiles($this->root) : [];
        } catch (Throwable) {
            return 0;
        }
        foreach ($agentOwners as $holder) {
            if (!ctype_digit($holder)) {
                continue;
            }
            foreach (listFiles($this->root . '/' . $holder) as $name) {
                if (preg_match(self::ID, $name) !== 1 || isset($this->open[$holder . '|' . $name])) {
                    continue;
                }
                $path = $this->root . '/' . $holder . '/' . $name;
                try {
                    /** @var mixed $meta */
                    $meta = exists($path . '.meta') ? json_decode(read($path . '.meta'), true, 4) : null;
                    /** @var mixed $at */
                    $at = is_array($meta) ? ($meta['at'] ?? null) : null;
                    $at = is_int($at) ? $at : getModificationTime($path);
                } catch (Throwable) {
                    continue;
                }
                if ($at <= $before) {
                    $this->drop((int) $holder, $name);
                    ++$dropped;
                }
            }
        }
        return $dropped;
    }

    /** @throws ModelCallError */
    private function start(int $holder, string $name, string $mime, int $size, ?Cancellation $gone): string {
        $max = ($this->max)();
        if ($max !== null && $size > $max) {
            throw new ModelCallError('bad_request', 'too_large', null, null, t('peer.models.too_large'));
        }
        $mine = 0;
        $coming = 0;
        foreach ($this->open as $key => $open) {
            $coming += max(0, $open['size'] - $open['got']);
            if (str_starts_with($key, $holder . '|')) {
                ++$mine;
            }
        }
        if ($mine >= self::OPEN_MAX) {
            throw new ModelCallError('rate_limited', 'busy', 1.0, null, t('peer.models.busy'), A2a::ERR_BUSY);
        }
        $free = ($this->free)();
        if ($free !== null && $free < (float) ($size + $coming + self::SPARE)) {
            throw new ModelCallError('bad_request', 'too_large', null, null, t('peer.models.no_space'));
        }
        $id = 'm-' . bin2hex(random_bytes(12));
        $this->folder($holder);
        write($this->path($holder, $id), '');
        $key = $holder . '|' . $id;
        $subscription = $gone?->subscribe(function () use ($holder, $id, $key): void {
            if (isset($this->open[$key])) {
                $this->drop($holder, $id);
            }
        });
        $this->open[$key] = ['next' => 0, 'got' => 0, 'size' => $size, 'gone' => $subscription, 'cancellation' => $gone, 'name' => $name, 'mime' => $mime, 'at' => ($this->clock)()];
        return $id;
    }

    private function finish(int $holder, string $id): void {
        $key = $holder . '|' . $id;
        $open = $this->open[$key] ?? null;
        unset($this->open[$key]);
        if ($open === null) {
            return;
        }
        if ($open['gone'] !== null) {
            $open['cancellation']?->unsubscribe($open['gone']);
        }
        $this->meta($holder, $id, $open['name'], $open['mime'], getSize($this->path($holder, $id)));
    }

    private function meta(int $holder, string $id, string $name, string $mime, int $size): void {
        write($this->path($holder, $id) . '.meta', json_encode(['name' => $name, 'mime' => A2a::mediaType($mime, $name), 'size' => $size, 'at' => ($this->clock)()], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private function drop(int $holder, string $id): void {
        $key = $holder . '|' . $id;
        $open = $this->open[$key] ?? null;
        unset($this->open[$key]);
        if ($open !== null && $open['gone'] !== null) {
            $open['cancellation']?->unsubscribe($open['gone']);
        }
        foreach ([$this->path($holder, $id), $this->path($holder, $id) . '.meta'] as $path) {
            try {
                if (exists($path)) {
                    deleteFile($path);
                }
            } catch (Throwable) {
                // the sweep takes it later
            }
        }
    }

    private function folder(int $holder): void {
        createDirectoryRecursively($this->root . '/' . $holder, 0700);
    }

    private function path(int $holder, string $id): string {
        return $this->root . '/' . $holder . '/' . $id;
    }

    /**
     * The name a neighbour gave a file: its last part only, without controls — a name, never a path.
     *
     * @param array<array-key, mixed> $params
     */
    private static function name(array $params): string {
        $name = isset($params['name']) && is_string($params['name']) ? $params['name'] : '';
        return A2a::fileName(basename(str_replace('\\', '/', $name)));
    }

    private static function bad(string $what): ModelCallError {
        return new ModelCallError('bad_request', null, null, null, sprintf(t('peer.models.bad_request'), $what));
    }
}
