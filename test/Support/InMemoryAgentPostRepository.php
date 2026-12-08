<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Repository\AgentPostRepository;

final class InMemoryAgentPostRepository implements AgentPostRepository {
    /** @var array<string, array{kind: string, place: string, taskId: ?string}> */
    public array $posts = [];

    public function claim(int $memberId, string $messageId, string $kind): bool {
        $key = $memberId . ':' . $messageId;
        if (isset($this->posts[$key])) {
            return false;
        }
        $this->posts[$key] = ['kind' => $kind, 'place' => '', 'taskId' => null];
        return true;
    }

    public function settle(int $memberId, string $messageId, string $place, ?string $taskId = null): void {
        $key = $memberId . ':' . $messageId;
        if (isset($this->posts[$key])) {
            $this->posts[$key] = ['kind' => $this->posts[$key]['kind'], 'place' => $place, 'taskId' => $taskId];
        }
    }

    public function release(int $memberId, string $messageId): void {
        unset($this->posts[$memberId . ':' . $messageId]);
    }

    public function find(int $memberId, string $messageId): ?array {
        return $this->posts[$memberId . ':' . $messageId] ?? null;
    }

    public function asks(int $memberId, int $limit): array {
        $found = [];
        foreach (array_reverse($this->posts, true) as $key => $post) {
            if (str_starts_with($key, $memberId . ':') && $post['kind'] === 'ask' && $post['taskId'] !== null && count($found) < $limit) {
                $found[] = $post['taskId'];
            }
        }
        return $found;
    }
}
