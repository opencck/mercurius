<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

/**
 * The codes that link the accounts of one member, the attempts to enter them, the links that wait for an owner's
 * card and the journal of links, merges and unlinks.
 *
 * spec: brief/participants.md#связь-аккаунтов
 */
interface AccountLinkRepository {
    /** Keeps the hash of a new code of a member for $ttl seconds; their former code stops working. */
    public function issue(int $memberId, string $hash, int $ttl): void;

    /** The member who issued a living code, and the code is gone; null — no such code or it expired. */
    public function take(string $hash): ?int;

    /** How many times an account entered a code since a moment (unix time). */
    public function attempts(string $messenger, string $externalId, int $since): int;

    public function attempt(string $messenger, string $externalId): void;

    /** Keeps a link that waits for an owner's card; the number of the request. */
    public function pend(int $memberId, string $messenger, string $externalId, ?string $name): int;

    /** @return array{member: int, messenger: string, external: string, name: ?string}|null */
    public function pending(int $id): ?array;

    public function dropPending(int $id): void;

    /**
     * One line of the journal.
     *
     * @param 'link'|'merge'|'unlink' $action
     * @param array<string, mixed> $details
     */
    public function log(?int $memberId, string $action, string $messenger, string $externalId, ?int $mergedFrom = null, array $details = []): void;
}
