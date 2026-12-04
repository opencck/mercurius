<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

/**
 * The codes that link the accounts of one participant, the attempts to enter them, the links that wait for an owner's
 * card and the journal of links, merges and unlinks.
 *
 * spec: brief/participants.md#связь-учётных-записей
 */
interface AccountLinkRepository {
    /** Keeps the hash of a new code of a participant for $ttl seconds; their former code stops working. */
    public function issue(int $principalId, string $hash, int $ttl): void;

    /** The participant who issued a living code, and the code is gone; null — no such code or it expired. */
    public function take(string $hash): ?int;

    /** How many times an account entered a code since a moment (unix time). */
    public function attempts(string $channel, string $externalId, int $since): int;

    public function attempt(string $channel, string $externalId): void;

    /** Keeps a link that waits for an owner's card; the number of the request. */
    public function pend(int $principalId, string $channel, string $externalId, ?string $name): int;

    /** @return array{principal: int, channel: string, external: string, name: ?string}|null */
    public function pending(int $id): ?array;

    public function dropPending(int $id): void;

    /**
     * One line of the journal.
     *
     * @param 'link'|'merge'|'unlink' $action
     * @param array<string, mixed> $details
     */
    public function log(?int $principalId, string $action, string $channel, string $externalId, ?int $mergedFrom = null, array $details = []): void;
}
