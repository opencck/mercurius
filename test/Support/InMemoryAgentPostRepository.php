<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Repository\AgentPostRepository;

final class InMemoryAgentPostRepository implements AgentPostRepository {
    /** @var array<string, array{kind: string, place: string, taskId: ?string}> */
    public array $posts = [];

    public function claim(int $principalId, string $messageId, string $kind): bool {
        $key = $principalId . ':' . $messageId;
        if (isset($this->posts[$key])) {
            return false;
        }
        $this->posts[$key] = ['kind' => $kind, 'place' => '', 'taskId' => null];
        return true;
    }

    public function settle(int $principalId, string $messageId, string $place, ?string $taskId = null): void {
        $key = $principalId . ':' . $messageId;
        if (isset($this->posts[$key])) {
            $this->posts[$key] = ['kind' => $this->posts[$key]['kind'], 'place' => $place, 'taskId' => $taskId];
        }
    }

    public function release(int $principalId, string $messageId): void {
        unset($this->posts[$principalId . ':' . $messageId]);
    }

    public function find(int $principalId, string $messageId): ?array {
        return $this->posts[$principalId . ':' . $messageId] ?? null;
    }

    public function asks(int $principalId, int $limit): array {
        $found = [];
        foreach (array_reverse($this->posts, true) as $key => $post) {
            if (str_starts_with($key, $principalId . ':') && $post['kind'] === 'ask' && $post['taskId'] !== null && count($found) < $limit) {
                $found[] = $post['taskId'];
            }
        }
        return $found;
    }
}
