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

    /** The message was edited: its entry gets the new words. */
    public function edit(string $messenger, string $chatId, string $messageId, string $text): void;

    /** The message was deleted: its entry and its kept files go. */
    public function remove(string $messenger, string $chatId, string $messageId): void;

    /** Keeps a copy of the file number $fileNo of an entry. */
    public function keep(int $entryId, int $fileNo, string $bytes): void;

    public function kept(int $entryId, int $fileNo): ?string;

    public function find(int $id): ?PlaceFeedEntry;

    /** The entry of a message of a chat; null — not in the feed. */
    public function message(string $messenger, string $chatId, string $messageId): ?PlaceFeedEntry;

    /**
     * The newest $limit entries of a place within the period (and before the entry $beforeId), oldest first; the thread
     * '*' reads every thread of the chat.
     *
     * @return list<PlaceFeedEntry>
     */
    public function page(string $messenger, string $chatId, string $threadId, ?DateTimeImmutable $since, ?DateTimeImmutable $until, ?int $beforeId, int $limit): array;

    /** Removes entries older than $days days; 0 keeps all. */
    public function prune(int $days): void;
}
