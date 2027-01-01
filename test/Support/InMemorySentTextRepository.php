<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Repository\SentTextRepository;

final class InMemorySentTextRepository implements SentTextRepository {
    /** @var array<string, string> */
    public array $texts = [];

    public function put(string $messenger, string $chatId, string $messageId, string $text): void {
        $this->texts[$messenger . "\0" . $chatId . "\0" . $messageId] = $text;
    }

    public function find(string $messenger, string $chatId, string $messageId): ?string {
        return $this->texts[$messenger . "\0" . $chatId . "\0" . $messageId] ?? null;
    }

    public function prune(int $days): void {
    }
}
