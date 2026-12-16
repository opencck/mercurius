<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Repository\ChatEffortRepository;

final class InMemoryChatEffortRepository implements ChatEffortRepository {
    /** @var array<string, string> */
    public array $efforts = [];

    public function find(string $messenger, string $chatId, string $threadId = ''): ?string {
        return $this->efforts[self::key($messenger, $chatId, $threadId)] ?? null;
    }

    public function set(string $messenger, string $chatId, string $threadId, string $effort, ?int $by): void {
        $this->efforts[self::key($messenger, $chatId, $threadId)] = $effort;
    }

    public function delete(string $messenger, string $chatId, string $threadId = ''): bool {
        $key = self::key($messenger, $chatId, $threadId);
        $found = isset($this->efforts[$key]);
        unset($this->efforts[$key]);
        return $found;
    }

    private static function key(string $messenger, string $chatId, string $threadId): string {
        return $messenger . "\0" . $chatId . "\0" . $threadId;
    }
}
