<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Repository\ChatModelRepository;

final class InMemoryChatModelRepository implements ChatModelRepository {
    /** @var array<string, string> */
    public array $models = [];

    public function find(string $messenger, string $chatId, string $threadId = '', string $category = self::TEXT): ?string {
        return $this->models[self::key($messenger, $chatId, $threadId, $category)] ?? null;
    }

    public function set(string $messenger, string $chatId, string $threadId, string $model, ?int $by, string $category = self::TEXT): void {
        $this->models[self::key($messenger, $chatId, $threadId, $category)] = $model;
    }

    public function delete(string $messenger, string $chatId, string $threadId = '', string $category = self::TEXT): bool {
        $key = self::key($messenger, $chatId, $threadId, $category);
        $found = isset($this->models[$key]);
        unset($this->models[$key]);
        return $found;
    }

    private static function key(string $messenger, string $chatId, string $threadId, string $category = self::TEXT): string {
        // the text choice keeps the key it had before the categories
        return $messenger . "\0" . $chatId . "\0" . $threadId . ($category === self::TEXT ? '' : "\0" . $category);
    }
}
