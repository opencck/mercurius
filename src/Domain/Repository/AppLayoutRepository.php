<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

/**
 * The layouts of the console panes of members, one per member and project (0 — chats without a project). The caller
 * checks and bounds what it stores (AppLayouts); the store keeps the last one and counts its versions.
 *
 * spec: brief/client-app.md#раскладка-панелей
 */
interface AppLayoutRepository {
    /** @return array{layout: string, schema: int, version: int}|null */
    public function get(int $memberId, int $projectKey): ?array;

    /** Replaces the layout (the last one wins) and returns its new version. */
    public function put(int $memberId, int $projectKey, string $layout, int $schema): int;
}
