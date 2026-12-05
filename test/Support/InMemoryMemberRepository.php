<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberKind;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Repository\MemberRepository;

final class InMemoryMemberRepository implements MemberRepository {
    /** @var array<string, int> channel:external id => principal id */
    public array $identities = [];
    /** @var array<positive-int, Member> */
    private array $principals = [];
    private ?int $ownerId = null;

    public function find(int $id): ?Member {
        return $this->principals[$id] ?? null;
    }

    public function owner(): ?Member {
        ksort($this->principals);
        foreach ($this->principals as $principal) {
            if ($principal->isOwner() && $principal->status === MemberStatus::Active) {
                return $principal;
            }
        }
        return null;
    }

    public function owners(): array {
        ksort($this->principals);
        return array_values(array_filter($this->principals, static fn(Member $p): bool => $p->isOwner() && $p->status === MemberStatus::Active));
    }

    public function countActivePeople(array $roles): int {
        return count(array_filter($this->principals, static fn(Member $p): bool => $p->kind === MemberKind::Human
            && $p->status === MemberStatus::Active && in_array($p->role->value, $roles, true)));
    }

    /** @var array<int, int> */
    private array $former = [];

    public function addOwner(int $to): bool {
        $new = $this->principals[$to] ?? null;
        if ($new === null || $new->kind !== MemberKind::Human || $new->status !== MemberStatus::Active || $new->isOwner()) {
            return false;
        }
        $role = Role::ownerRoles()[0] ?? null;
        if ($role === null) {
            return false;
        }
        $this->principals[$new->id] = new Member($new->id, $new->kind, Role::of($role), $new->displayName, $new->status);
        return true;
    }

    public function formerOwners(): array {
        return $this->former;
    }

    public function findByIdentity(string $channel, string $externalId): ?Member {
        $id = $this->identities[$channel . ':' . $externalId] ?? null;
        return $id === null ? null : $this->find($id);
    }

    public function bindIdentity(int $principalId, string $channel, string $externalId): void {
        $this->identities[$channel . ':' . $externalId] ??= $principalId;
    }

    public function externalId(int $principalId, string $channel): ?string {
        foreach ($this->identities as $key => $id) {
            if ($id === $principalId && str_starts_with($key, $channel . ':')) {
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

    public function lastSeen(int $principalId): array {
        $at = [];
        foreach ($this->seen as $key => $when) {
            [$channel] = explode(':', $key, 2);
            if (($this->identities[$key] ?? null) === $principalId && (!isset($at[$channel]) || $at[$channel] < $when)) {
                $at[$channel] = $when;
            }
        }
        uksort($at, static fn(string $a, string $b): int => [$at[$b], $a] <=> [$at[$a], $b]);
        return array_keys($at);
    }

    public function identities(int $principalId): array {
        $found = [];
        ksort($this->identities);
        foreach ($this->identities as $key => $id) {
            [$channel, $external] = explode(':', $key, 2) + ['', ''];
            if ($id === $principalId && !isset($found[$channel])) {
                $found[$channel] = $external;
            }
        }
        return $found;
    }

    public function moveIdentity(string $channel, string $externalId, int $to): void {
        $this->identities[$channel . ':' . $externalId] = $to;
    }

    public function unbindIdentity(int $principalId, string $channel): bool {
        $mine = array_keys(array_filter($this->identities, static fn(int $id): bool => $id === $principalId));
        $there = array_values(array_filter($mine, static fn(string $key): bool => str_starts_with($key, $channel . ':')));
        if ($there === [] || count($mine) === count($there)) {
            return false;
        }
        foreach ($there as $key) {
            unset($this->identities[$key]);
        }
        return true;
    }

    /** spec: brief/participants.md#связь-учётных-записей — a merged participant is gone, their accounts pass on */
    public function absorb(int $from, int $into, Role $role, MemberStatus $status): void {
        foreach ($this->identities as $key => $id) {
            if ($id === $from) {
                $this->identities[$key] = $into;
            }
        }
        $kept = $this->principals[$into] ?? null;
        if ($kept === null) {
            return;
        }
        $this->principals[$kept->id] = new Member($kept->id, $kept->kind, $role, $kept->displayName, $status);
        unset($this->principals[$from]);
    }

    public function ensureOwner(string $channel, string $externalId, ?string $displayName): Member {
        // as in Postgres: an account of nobody is a new owner
        $owner = $this->findByIdentity($channel, $externalId) ?? $this->add(Role::admin(), $displayName, MemberStatus::Active);
        $this->ownerId ??= $owner->id;
        $this->identities[$channel . ':' . $externalId] ??= $owner->id;
        return $owner;
    }

    public function createVisitor(string $channel, string $externalId, ?string $displayName): Member {
        $existing = $this->findByIdentity($channel, $externalId);
        if ($existing !== null) {
            return $existing;
        }
        $visitor = $this->add(Role::reader(), $displayName, MemberStatus::Pending);
        $this->identities[$channel . ':' . $externalId] = $visitor->id;
        return $visitor;
    }

    public function decideVisitor(int $id, Role $role, MemberStatus $status): ?Member {
        $current = $this->principals[$id] ?? null;
        if ($current === null || $current->status !== MemberStatus::Pending) {
            return null;
        }
        return $this->principals[$current->id] = new Member($current->id, $current->kind, $role, $current->displayName, $status);
    }

    public function setRole(int $id, Role $role, MemberStatus $status): ?Member {
        $current = $this->principals[$id] ?? null;
        if ($current === null || ($role->isOwner() && $current->kind !== MemberKind::Human)) {
            return null;
        }
        $keeps = $role->isOwner() && $status === MemberStatus::Active;
        $others = array_filter($this->principals, static fn(Member $p): bool => $p->id !== $id && $p->isOwner() && $p->status === MemberStatus::Active);
        if ($current->isOwner() && $current->status === MemberStatus::Active && !$keeps && $others === []) {
            return null;
        }
        return $this->principals[$current->id] = new Member($current->id, $current->kind, $role, $current->displayName, $status);
    }

    /** Puts a ready participant in the store, bound to a channel identity. */
    public function put(Member $principal, string $channel, string $externalId): void {
        $this->principals[$principal->id] = $principal;
        $this->identities[$channel . ':' . $externalId] = $principal->id;
    }

    public function all(): array {
        ksort($this->principals);
        return array_values($this->principals);
    }

    public function createAgent(string $name, Role $role): Member {
        if ($role->isOwner()) {
            throw new \InvalidArgumentException('An agent gets no owner role');
        }
        $existing = $this->findByIdentity('a2a', $name);
        $id = $existing !== null ? $existing->id : ($this->principals === [] ? 1 : max(array_keys($this->principals)) + 1);
        $this->identities['a2a:' . $name] = $id;
        return $this->principals[$id] = new Member($id, MemberKind::Agent, $role, $name, MemberStatus::Active);
    }

    private function add(Role $role, ?string $displayName, MemberStatus $status): Member {
        $id = $this->principals === [] ? 1 : max(array_keys($this->principals)) + 1;
        return $this->principals[$id] = new Member($id, MemberKind::Human, $role, $displayName, $status);
    }
}
