<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use InvalidArgumentException;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Repository\PrincipalMerge;

final class InMemoryPrincipalMerge implements PrincipalMerge {
    /** @var list<array{int, int}> */
    public array $merged = [];
    public bool $fail = false;

    public function __construct(private readonly InMemoryMemberRepository $members) {}

    public function merge(int $from, int $into, Role $role, MemberStatus $status): array {
        $a = $this->members->find($from);
        $b = $this->members->find($into);
        if ($this->fail || $from === $into || $a === null || $b === null || $a->type !== MemberType::Human || $b->type !== MemberType::Human) {
            throw new InvalidArgumentException('not merged');
        }
        $this->members->absorb($from, $into, $role, $status);
        $this->merged[] = [$from, $into];
        return ['renamed' => []];
    }
}
