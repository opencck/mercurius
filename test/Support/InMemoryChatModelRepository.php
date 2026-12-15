<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Repository\ChatModelRepository;

final class InMemoryChatModelRepository implements ChatModelRepository {
    /** @var array<string, string> */
    public array $models = [];

    public function find(string $messenger, string $chatId, string $threadId = ''): ?string {
        return $this->models[self::key($messenger, $chatId, $threadId)] ?? null;
    }

    public function set(string $messenger, string $chatId, string $threadId, string $model, ?int $by): void {
        $this->models[self::key($messenger, $chatId, $threadId)] = $model;
    }

    public function delete(string $messenger, string $chatId, string $threadId = ''): bool {
        $key = self::key($messenger, $chatId, $threadId);
        $found = isset($this->models[$key]);
        unset($this->models[$key]);
        return $found;
    }

    private static function key(string $messenger, string $chatId, string $threadId): string {
        return $messenger . "\0" . $chatId . "\0" . $threadId;
    }
}
