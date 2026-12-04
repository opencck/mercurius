<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberKind;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Repository\MemberRepository;
use OpenCCK\Domain\Repository\PrincipalMerge;

/**
 * The owner's accounts from the configuration (`TELEGRAM_ADMIN_ID`, later `SLACK_ADMIN_ID`): they belong to the owner
 * at once, without a code. The first one makes the owner; the others join that participant, and whoever wrote from
 * such an account before is merged into the owner.
 *
 * spec: brief/participants.md#связь-учётных-записей — the accounts from .env are the owner's
 */
final class OwnerAccounts {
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

    public function owns(string $channel, string $externalId): bool {
        return ($this->accounts[$channel] ?? null) === $externalId;
    }

    /** The configured account in a channel; null — none there. */
    public function in(string $channel): ?string {
        return $this->accounts[$channel] ?? null;
    }

    /** @return array{0: string, 1: string}|null the first account: channel and id */
    public function first(): ?array {
        foreach ($this->accounts as $channel => $id) {
            return [$channel, $id];
        }
        return null;
    }

    /** The participant of the configured accounts, made at the first start; null — no account is configured. */
    public function ensure(MemberRepository $principals, PrincipalMerge $merge): ?Member {
        $owner = null;
        foreach ($this->accounts as $channel => $id) {
            if ($owner === null) {
                $owner = $principals->ensureOwner($channel, $id, null);
                continue;
            }
            $holder = $principals->findByIdentity($channel, $id);
            if ($holder === null) {
                $principals->moveIdentity($channel, $id, $owner->id);
            } elseif ($holder->id !== $owner->id && $holder->kind === MemberKind::Human) {
                $merge->merge($holder->id, $owner->id, AccountLinks::higher($owner->role, $holder->role), MemberStatus::Active);
                $owner = $principals->find($owner->id) ?? $owner;
            }
        }
        return $owner;
    }
}
