<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use OpenCCK\Domain\Git\CommitAuthor;
use OpenCCK\Domain\Git\GitAccess;

/**
 * What git knows of a member: whose name stands in their commits and by what they get into remote repositories.
 *
 * spec: brief/client-app.md#действия-git-и-удалённые-репозитории
 */
interface GitPersonRepository {
    public function author(int $memberId): ?CommitAuthor;

    /** null — none any more */
    public function saveAuthor(int $memberId, ?CommitAuthor $author): void;

    /** @return list<GitAccess> */
    public function accesses(int $memberId, string $context): array;

    public function saveAccess(int $memberId, string $context, GitAccess $access): void;

    public function dropAccess(int $memberId, string $context, string $origin): void;
}
