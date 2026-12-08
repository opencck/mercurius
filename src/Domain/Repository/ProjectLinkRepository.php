<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

/**
 * What hangs on a project besides its members: who listens to it.
 *
 * spec: brief/network.md#проект-как-канал-для-агентов
 */
interface ProjectLinkRepository {
    public function subscribe(int $projectId, int $memberId): void;

    public function unsubscribe(int $projectId, int $memberId): bool;

    public function subscribed(int $projectId, int $memberId): bool;

    /** @return list<int> the projects the participant listens to */
    public function subscriptionsOf(int $memberId): array;

    /** @return list<int> the participants that listen to the project */
    public function subscribers(int $projectId): array;
}
