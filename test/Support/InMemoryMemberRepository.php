<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Repository\MemberRepository;

final class InMemoryMemberRepository implements MemberRepository {
    /** @var array<string, int> channel:external id => member id */
    public array $identities = [];
    /** @var array<positive-int, Member> */
    private array $members = [];
    private ?int $ownerId = null;

    public function find(int $id): ?Member {
        return $this->members[$id] ?? null;
    }

    public function agentOwner(): ?Member {
        ksort($this->members);
        foreach ($this->members as $member) {
            if ($member->isAgentOwner() && $member->status === MemberStatus::Active) {
                return $member;
            }
        }
        return null;
    }

    public function agentOwners(): array {
        ksort($this->members);
        return array_values(array_filter($this->members, static fn(Member $p): bool => $p->isAgentOwner() && $p->status === MemberStatus::Active));
    }

    public function countActivePeople(array $roles): int {
        return count(array_filter($this->members, static fn(Member $p): bool => $p->type === MemberType::Human
            && $p->status === MemberStatus::Active && in_array($p->role->value, $roles, true)));
    }

    /** @var array<int, int> */
    private array $former = [];

    public function addAgentOwner(int $to): bool {
        $new = $this->members[$to] ?? null;
        if ($new === null || $new->type !== MemberType::Human || $new->status !== MemberStatus::Active || $new->isAgentOwner()) {
            return false;
        }
        $role = Role::agentOwnerRoles()[0] ?? null;
        if ($role === null) {
            return false;
        }
        $this->members[$new->id] = new Member($new->id, $new->type, Role::of($role), $new->displayName, $new->status);
        return true;
    }

    public function formerAgentOwners(): array {
        return $this->former;
    }

    public function findByMessengerAccount(string $channel, string $externalId): ?Member {
        $id = $this->identities[$channel . ':' . $externalId] ?? null;
        return $id === null ? null : $this->find($id);
    }

    public function bindMessengerAccount(int $memberId, string $channel, string $externalId): void {
        $this->identities[$channel . ':' . $externalId] ??= $memberId;
    }

    public function externalId(int $memberId, string $channel): ?string {
        foreach ($this->identities as $key => $id) {
            if ($id === $memberId && str_starts_with($key, $channel . ':')) {
                return substr($key, strlen($channel) + 1);
            }
        }
        return null;
    }

    /** @var array<string, \DateTimeImmutable> channel:external id => when written from */
    private array $seen = [];

    public function seen(string $channel, string $externalId, \DateTimeImmutable $at): void {
        if (isset($this->identities[$channel . ':' . $externalId])) {
            $this->seen[$channel . ':' . $externalId] = $at;
        }
    }

    public function lastSeen(int $memberId): array {
        $at = [];
        foreach ($this->seen as $key => $when) {
            [$channel] = explode(':', $key, 2);
            if (($this->identities[$key] ?? null) === $memberId && (!isset($at[$channel]) || $at[$channel] < $when)) {
                $at[$channel] = $when;
            }
        }
        uksort($at, static fn(string $a, string $b): int => [$at[$b], $a] <=> [$at[$a], $b]);
        return array_keys($at);
    }

    public function messengerAccounts(int $memberId): array {
        $found = [];
        ksort($this->identities);
        foreach ($this->identities as $key => $id) {
            [$channel, $external] = explode(':', $key, 2) + ['', ''];
            if ($id === $memberId && !isset($found[$channel])) {
                $found[$channel] = $external;
            }
        }
        return $found;
    }

    public function moveMessengerAccount(string $channel, string $externalId, int $to): void {
        $this->identities[$channel . ':' . $externalId] = $to;
    }

    public function unbindMessengerAccount(int $memberId, string $channel): bool {
        $mine = array_keys(array_filter($this->identities, static fn(int $id): bool => $id === $memberId));
        $there = array_values(array_filter($mine, static fn(string $key): bool => str_starts_with($key, $channel . ':')));
        if ($there === [] || count($mine) === count($there)) {
            return false;
        }
        foreach ($there as $key) {
            unset($this->identities[$key]);
        }
        return true;
    }

    /** spec: brief/participants.md#связь-аккаунтов — a merged member is gone, their accounts pass on */
    public function absorb(int $from, int $into, Role $role, MemberStatus $status): void {
        foreach ($this->identities as $key => $id) {
            if ($id === $from) {
                $this->identities[$key] = $into;
            }
        }
        $kept = $this->members[$into] ?? null;
        if ($kept === null) {
            return;
        }
        $this->members[$kept->id] = new Member($kept->id, $kept->type, $role, $kept->displayName, $status);
        unset($this->members[$from]);
    }

    public function ensureAgentOwner(string $channel, string $externalId, ?string $displayName): Member {
        // as in Postgres: an account of nobody is a new owner
        $agentOwner = $this->findByMessengerAccount($channel, $externalId) ?? $this->add(Role::admin(), $displayName, MemberStatus::Active);
        $this->ownerId ??= $agentOwner->id;
        $this->identities[$channel . ':' . $externalId] ??= $agentOwner->id;
        return $agentOwner;
    }

    public function createVisitor(string $channel, string $externalId, ?string $displayName): Member {
        $existing = $this->findByMessengerAccount($channel, $externalId);
        if ($existing !== null) {
            return $existing;
        }
        $visitor = $this->add(Role::reader(), $displayName, MemberStatus::Pending);
        $this->identities[$channel . ':' . $externalId] = $visitor->id;
        return $visitor;
    }

    public function decideVisitor(int $id, Role $role, MemberStatus $status): ?Member {
        $current = $this->members[$id] ?? null;
        if ($current === null || $current->status !== MemberStatus::Pending) {
            return null;
        }
        return $this->members[$current->id] = new Member($current->id, $current->type, $role, $current->displayName, $status);
    }

    public function setRole(int $id, Role $role, MemberStatus $status): ?Member {
        $current = $this->members[$id] ?? null;
        if ($current === null || ($role->isAgentOwner() && $current->type !== MemberType::Human)) {
            return null;
        }
        $keeps = $role->isAgentOwner() && $status === MemberStatus::Active;
        $others = array_filter($this->members, static fn(Member $p): bool => $p->id !== $id && $p->isAgentOwner() && $p->status === MemberStatus::Active);
        if ($current->isAgentOwner() && $current->status === MemberStatus::Active && !$keeps && $others === []) {
            return null;
        }
        return $this->members[$current->id] = new Member($current->id, $current->type, $role, $current->displayName, $status);
    }

    /** Puts a ready member in the store, bound to a channel identity. */
    public function put(Member $member, string $channel, string $externalId): void {
        $this->members[$member->id] = $member;
        $this->identities[$channel . ':' . $externalId] = $member->id;
    }

    public function all(): array {
        ksort($this->members);
        return array_values($this->members);
    }

    public function createAgent(string $name, Role $role): Member {
        if ($role->isAgentOwner()) {
            throw new \InvalidArgumentException('An agent gets no owner role');
        }
        $existing = $this->findByMessengerAccount('a2a', $name);
        $id = $existing !== null ? $existing->id : ($this->members === [] ? 1 : max(array_keys($this->members)) + 1);
        $this->identities['a2a:' . $name] = $id;
        return $this->members[$id] = new Member($id, MemberType::Agent, $role, $name, MemberStatus::Active);
    }

    private function add(Role $role, ?string $displayName, MemberStatus $status): Member {
        $id = $this->members === [] ? 1 : max(array_keys($this->members)) + 1;
        return $this->members[$id] = new Member($id, MemberType::Human, $role, $displayName, $status);
    }
}
