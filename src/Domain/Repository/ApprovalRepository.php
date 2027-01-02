<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use DateTimeImmutable;
use OpenCCK\Domain\Agent\Approval;
use OpenCCK\Domain\Agent\ApprovalStatus;
use OpenCCK\Domain\Agent\Grant;
use OpenCCK\Domain\Agent\GrantRequest;

/**
 * Approvals and saved grants.
 *
 * spec: brief/agent-loop.md#приостановленный-вызов-и-исход
 */
interface ApprovalRepository {
    public function create(int $runId, string $callId, int $memberId, string $tool, string $summary, ?string $grantKey, DateTimeImmutable $expiresAt): Approval;

    public function find(int $id): ?Approval;

    public function forCall(int $runId, string $callId): ?Approval;

    /** Decides a pending approval atomically; null when it was already decided, or its time is up and the decision is not Expired. */
    public function decide(int $id, ApprovalStatus $status, ?string $reason, ?int $decidedBy): ?Approval;

    /** @return list<Approval> pending approvals whose time is up */
    public function due(DateTimeImmutable $now): array;

    /** The approval a run waits for, if any. */
    public function pendingForRun(int $runId): ?Approval;

    /** The last request of a run, decided or not. */
    public function lastOfRun(int $runId): ?Approval;

    /** The status message the run waits in. */
    public function setStatusMessage(int $id, string $messageId): void;

    public function setChoice(int $id, string $choice): void;

    /** spec: brief/agent-loop.md#все-в-проекте */
    public function setScopeKey(int $id, string $key): void;

    /** How many times a run asked about a tool. */
    public function askedInRun(int $runId, string $tool): int;

    public function setCard(int $id, string $chatId, string $messageId): void;

    /**
     * When to repeat the card in a messenger, and what it says there.
     *
     * spec: brief/agent-loop.md#напоминание-о-карточке
     *
     * @param list<list<array{string, string}>> $buttons rows of text and data
     */
    public function remindAt(int $id, DateTimeImmutable $at, string $text, array $buttons): void;

    /**
     * The cards to repeat now, each given once: only those still waiting for a decision.
     *
     * @return list<array{Approval, string, list<list<array{string, string}>>}>
     */
    public function takeReminders(DateTimeImmutable $now): array;

    public function addReminder(int $id, string $chatId, string $messageId): void;

    /** @return list<array{string, string}> the chat and the message of every reminder sent */
    public function reminders(int $id): array;

    /**
     * How many of the latest decisions on exactly this action, asked by this member since $since, were refusals
     * in a row (an approval ends the streak).
     */
    public function deniedInARow(int $memberId, string $summary, DateTimeImmutable $since): int;

    /** A wider key the card of the approval offers. */
    public function setWideKey(int $id, string $wideKey): void;

    /** Whether the member has this grant for good (of any kind). */
    public function hasGrant(int $memberId, string $key): bool;

    /**
     * Saves a grant: for good, or for one conversation; $outside — it applies after outside data too. Saving again
     * widens an existing grant (adds $outside), never narrows it.
     *
     * spec: brief/agent-loop.md#разрешения-навсегда
     */
    public function addGrant(int $memberId, string $key, ?int $conversationId = null, bool $outside = false, ?string $label = null): void;

    /**
     * The grant that lets one of the keys run: for good or for this conversation; in a run that read outside data
     * ($outside) only a grant given for that.
     *
     * @param list<string> $keys
     */
    public function grantFor(int $memberId, array $keys, ?int $conversationId, bool $outside): ?Grant;

    /** A call ran by the grant. */
    public function useGrant(int $id): void;

    /** @return list<Grant> active grants, oldest first; of one member or of everyone */
    public function grants(?int $memberId = null): array;

    public function revokeGrant(int $id): ?Grant;

    /**
     * spec: brief/agent-loop.md#запреты — a ban in a scope; setting the same again keeps one
     */
    public function addBan(?int $memberId, string $scope, string $key, ?string $label, ?int $createdBy): \OpenCCK\Domain\Agent\Ban;

    /** @return list<\OpenCCK\Domain\Agent\Ban> active bans, oldest first */
    public function bans(): array;

    public function removeBan(int $id): ?\OpenCCK\Domain\Agent\Ban;

    /** Revokes the grants whose key starts with the prefix; how many. */
    public function revokeGrants(string $prefix): int;

    /**
     * A run with nobody to ask lacked a grant: it joins the pending list of its scope (one list per scope).
     *
     * spec: brief/scheduler.md#разрешения-задания
     */
    public function noteNeed(string $scope, int $memberId, string $key, string $label): void;

    /** The pending list of a scope; null — nothing is lacking. */
    public function needs(string $scope): ?GrantRequest;

    public function findNeeds(int $id): ?GrantRequest;

    /** The card of a list and how many of its first items the card showed. */
    public function setNeedsCard(int $id, string $chatId, string $messageId, int $shown): void;

    /** Decides a pending list once; null when it was decided already. */
    public function closeNeeds(int $id, string $status): ?GrantRequest;
}
