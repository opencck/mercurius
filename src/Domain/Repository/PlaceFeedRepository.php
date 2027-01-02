<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use DateTimeImmutable;
use OpenCCK\Domain\Peer\PlaceFeedEntry;

/**
 * The feed of places: every message of a chat or topic, kept for agents of the network to read.
 *
 * spec: brief/network.md#чтение-мест-агентами
 */
interface PlaceFeedRepository {
    /** Keeps a message; the same message of the same chat again replaces it. Returns the number of its entry. */
    public function put(PlaceFeedEntry $entry): int;

    /**
     * The message was edited: its entry gets the new words; the entry as it is now, null — not in the feed. `$fixed` — it
     * has buttons now; an entry once fixed stays so.
     */
    public function edit(string $messenger, string $chatId, string $messageId, string $text, bool $fixed = false): ?PlaceFeedEntry;

    /** The message was deleted: its entry and its kept files go; the entry that left, null — not in the feed. */
    public function remove(string $messenger, string $chatId, string $messageId): ?PlaceFeedEntry;

    /** Keeps a copy of the file number $fileNo of an entry. */
    public function keep(int $entryId, int $fileNo, string $bytes): void;

    public function kept(int $entryId, int $fileNo): ?string;

    /** Lets go of the copy of that one file: the entry stays and says it is not kept here. False — there was no copy. */
    public function release(int $entryId, int $fileNo): bool;

    /**
     * Copies bigger than `$over` bytes after that one, by entry and number, without their bytes.
     *
     * @param positive-int $limit
     * @return list<array{entry: int, no: int, size: int, at: int, name: string}>
     */
    public function bulky(int $over, int $afterEntry, int $afterNo, int $limit): array;

    /** @return array{files: int, bytes: int, over: int, overBytes: int} all copies, and those bigger than `$over` */
    public function weight(int $over): array;

    public function find(int $id): ?PlaceFeedEntry;

    /** The entry of a message of a place; the thread '*' looks in every thread of the chat. */
    public function byMessage(string $messenger, string $chatId, string $threadId, string $messageId): ?PlaceFeedEntry;

    /**
     * The newest $limit entries of a place within the period (and before the entry $beforeId), oldest first; the thread
     * '*' reads every thread of the chat.
     *
     * @return list<PlaceFeedEntry>
     */
    public function page(string $messenger, string $chatId, string $threadId, ?DateTimeImmutable $since, ?DateTimeImmutable $until, ?int $beforeId, int $limit): array;

    /**
     * The oldest entries of a place newer than the entry `$afterId`, the oldest first. The thread '*' reads every
     * thread of the chat.
     *
     * @param positive-int $limit
     * @return list<PlaceFeedEntry>
     */
    public function pageAfter(string $messenger, string $chatId, string $threadId, int $afterId, int $limit): array;

    /**
     * For each place: the time of its newest entry and how many entries came after the read mark (every entry when
     * there is none), at most `$max` — one query for the whole list. The thread '*' reads every thread of the chat.
     *
     * spec: brief/client-app.md#отметки-чатов
     *
     * @param array<string, array{messenger: string, chatId: string, threadId: string, since: ?DateTimeImmutable}> $places by key
     * @param positive-int $max
     * @return array<string, array{last: ?DateTimeImmutable, unread: int}> by key, every key of `$places`
     */
    public function activity(array $places, int $max): array;

    /** Removes entries older than $days days; 0 keeps all. */
    public function prune(int $days): void;
}
