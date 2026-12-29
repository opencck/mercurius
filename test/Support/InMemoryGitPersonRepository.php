<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Git\CommitAuthor;
use OpenCCK\Domain\Git\GitAccess;
use OpenCCK\Domain\Repository\GitPersonRepository;

final class InMemoryGitPersonRepository implements GitPersonRepository {
    /** @var array<int, CommitAuthor> */
    private array $authors = [];
    /** @var array<string, array<string, GitAccess>> */
    private array $accesses = [];

    public function author(int $memberId): ?CommitAuthor {
        return $this->authors[$memberId] ?? null;
    }

    public function saveAuthor(int $memberId, ?CommitAuthor $author): void {
        unset($this->authors[$memberId]);
        if ($author !== null) {
            $this->authors[$memberId] = $author;
        }
    }

    public function accesses(int $memberId, string $context): array {
        $found = $this->accesses[$memberId . ' ' . $context] ?? [];
        ksort($found);
        return array_values($found);
    }

    public function saveAccess(int $memberId, string $context, GitAccess $access): void {
        $this->accesses[$memberId . ' ' . $context][$access->origin] = $access;
    }

    public function dropAccess(int $memberId, string $context, string $origin): void {
        unset($this->accesses[$memberId . ' ' . $context][$origin]);
    }
}
