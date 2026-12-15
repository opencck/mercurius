<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

/**
 * The open nodes of the list of chats of members (sidebar nodes), one record per member. The caller checks and bounds
 * what it stores (AppSidebarNodes); the store keeps the last one and counts its versions.
 *
 * spec: brief/client-app.md#вид-чат
 */
interface AppSidebarNodeRepository {
    /** @return array{nodes: string, version: int}|null */
    public function get(int $memberId): ?array;

    /** Replaces the nodes (the last one wins) and returns the new version. */
    public function put(int $memberId, string $nodes): int;
}
