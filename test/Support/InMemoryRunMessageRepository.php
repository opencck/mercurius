<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Repository\RunMessageRepository;

final class InMemoryRunMessageRepository implements RunMessageRepository {
    /** @var array<string, int> */
    public array $runs = [];

    public function record(int $runId, string $messenger, string $chatId, string $messageId): void {
        $this->runs[$messenger . ':' . $chatId . ':' . $messageId] = $runId;
    }

    public function runOf(string $messenger, string $chatId, string $messageId): ?int {
        return $this->runs[$messenger . ':' . $chatId . ':' . $messageId] ?? null;
    }
}
