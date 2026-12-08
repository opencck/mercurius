<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Repository\GroupIgnoreRepository;

final class InMemoryGroupIgnoreRepository implements GroupIgnoreRepository {
    /** @var array<string, array<string, true>> */
    private array $senders = [];

    public function add(string $messenger, string $chatId, string $sender, ?int $by): void {
        $this->senders[$messenger . "\0" . $chatId][$sender] = true;
    }

    public function remove(string $messenger, string $chatId, string $sender): bool {
        $found = isset($this->senders[$messenger . "\0" . $chatId][$sender]);
        unset($this->senders[$messenger . "\0" . $chatId][$sender]);
        return $found;
    }

    public function list(string $messenger, string $chatId): array {
        $list = array_map('strval', array_keys($this->senders[$messenger . "\0" . $chatId] ?? []));
        sort($list);
        return $list;
    }

    public function ignored(string $messenger, string $chatId, string $userId, ?string $userName): bool {
        $set = $this->senders[$messenger . "\0" . $chatId] ?? [];
        return isset($set[$userId]) || ($userName !== null && isset($set[mb_strtolower(ltrim($userName, '@'))]));
    }
}
