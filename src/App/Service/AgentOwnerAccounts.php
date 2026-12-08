<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Repository\MemberRepository;
use OpenCCK\Domain\Repository\MemberMerge;

/**
 * The owner's accounts from the configuration (`TELEGRAM_AGENT_OWNER_ID`, later `SLACK_AGENT_OWNER_ID`): they belong to the owner
 * at once, without a code. The first one makes the owner; the others join that member, and whoever wrote from
 * such an account before is merged into the owner.
 *
 * spec: brief/participants.md#связь-аккаунтов — the accounts from .env are the owner's
 */
final class AgentOwnerAccounts {
    /** @var array<string, string> channel => external id */
    private readonly array $accounts;

    /** @param array<string, string> $accounts channel => external id; empty ids are not accounts */
    public function __construct(array $accounts) {
        $this->accounts = array_filter($accounts, static fn(string $id): bool => trim($id) !== '');
    }

    /** @return array<string, string> */
    public function all(): array {
        return $this->accounts;
    }

    public function owns(string $messenger, string $externalId): bool {
        return ($this->accounts[$messenger] ?? null) === $externalId;
    }

    /** The configured account in a channel; null — none there. */
    public function in(string $messenger): ?string {
        return $this->accounts[$messenger] ?? null;
    }

    /** @return array{0: string, 1: string}|null the first account: channel and id */
    public function first(): ?array {
        foreach ($this->accounts as $messenger => $id) {
            return [$messenger, $id];
        }
        return null;
    }

    /**
     * Each configured account is an owner: a member of its own until the person joins them with /link, so a card
     * reaches each in its own messenger. Whoever wrote from such an account before becomes that owner.
     *
     * spec: brief/participants.md#связь-аккаунтов — the accounts from .env are owners; /link joins them
     *
     * @return Member|null the owner of the first account; null — no account is configured
     */
    public function ensure(MemberRepository $members, MemberMerge $merge): ?Member {
        $first = null;
        foreach ($this->accounts as $messenger => $id) {
            $holder = $members->findByMessengerAccount($messenger, $id);
            if ($holder === null || $holder->type !== MemberType::Human) {
                $agentOwner = $members->ensureAgentOwner($messenger, $id, null);
            } elseif (!$holder->isAgentOwner() || $holder->status !== MemberStatus::Active) {
                $agentOwner = $members->setRole($holder->id, $holder->isAgentOwner() ? $holder->role : Role::admin(), MemberStatus::Active) ?? $holder;
            } else {
                $agentOwner = $holder;
            }
            $first ??= $agentOwner;
        }
        return $first;
    }
}
