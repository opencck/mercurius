<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

/**
 * What is known of the files of results, by the member whose folder holds them and the hash of the text.
 *
 * spec: brief/agent-loop.md#файлы-результатов
 */
interface ResultFileRepository {
    /** The same text again renews its time; a source of outside data once noted is never taken off. */
    public function save(int $holder, string $sha256, int $bytes, ?string $frame, ?string $outside): void;

    /** @return array{frame: ?string, outside: ?string}|null null — nobody kept such a text for this member */
    public function find(int $holder, string $sha256): ?array;

    /**
     * The oldest files of a member above the limits, taken off the list.
     *
     * @return list<string> their hashes
     */
    public function evict(int $holder, int $maxBytes, int $maxFiles): array;

    /** Forgets what was kept longer than $days days ago; returns how many. */
    public function expire(int $days): int;
}
