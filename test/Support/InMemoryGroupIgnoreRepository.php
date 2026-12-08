<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Repository\GroupIgnoreRepository;

final class InMemoryGroupIgnoreRepository implements GroupIgnoreRepository {
    /** @var array<string, array<string, true>> */
    private array $senders = [];

    public function add(string $channel, string $chatId, string $sender, ?int $by): void {
        $this->senders[$channel . "\0" . $chatId][$sender] = true;
    }

    public function remove(string $channel, string $chatId, string $sender): bool {
        $found = isset($this->senders[$channel . "\0" . $chatId][$sender]);
        unset($this->senders[$channel . "\0" . $chatId][$sender]);
        return $found;
    }

    public function list(string $channel, string $chatId): array {
        $list = array_map('strval', array_keys($this->senders[$channel . "\0" . $chatId] ?? []));
        sort($list);
        return $list;
    }

    public function ignored(string $channel, string $chatId, string $userId, ?string $userName): bool {
        $set = $this->senders[$channel . "\0" . $chatId] ?? [];
        return isset($set[$userId]) || ($userName !== null && isset($set[mb_strtolower(ltrim($userName, '@'))]));
    }
}
