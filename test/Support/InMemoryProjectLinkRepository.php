<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Repository\ProjectLinkRepository;

final class InMemoryProjectLinkRepository implements ProjectLinkRepository {
    /** @var array<string, true> "project:member" */
    public array $subscriptions = [];

    public function subscribe(int $projectId, int $memberId): void {
        $this->subscriptions[$projectId . ':' . $memberId] = true;
    }

    public function subscribers(int $projectId): array {
        $ids = [];
        foreach (array_keys($this->subscriptions) as $key) {
            [$project, $member] = array_map('intval', explode(':', $key));
            if ($project === $projectId) {
                $ids[] = $member;
            }
        }
        sort($ids);
        return $ids;
    }

    public function unsubscribe(int $projectId, int $memberId): bool {
        $had = isset($this->subscriptions[$projectId . ':' . $memberId]);
        unset($this->subscriptions[$projectId . ':' . $memberId]);
        return $had;
    }

    public function subscribed(int $projectId, int $memberId): bool {
        return isset($this->subscriptions[$projectId . ':' . $memberId]);
    }

    public function subscriptionsOf(int $memberId): array {
        $found = [];
        foreach (array_keys($this->subscriptions) as $key) {
            [$project, $member] = array_map('intval', explode(':', $key));
            if ($member === $memberId) {
                $found[] = $project;
            }
        }
        sort($found);
        return $found;
    }
}
