<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Repository\ChatCompactionPointRepository;

final class InMemoryChatCompactionPointRepository implements ChatCompactionPointRepository {
    /** @var array<string, array{point: ?string, moved: ?int, run: ?int}> */
    public array $points = [];

    public function find(string $messenger, string $chatId, string $threadId = ''): ?array {
        return $this->points[self::key($messenger, $chatId, $threadId)] ?? null;
    }

    public function set(string $messenger, string $chatId, string $threadId, string $point, int $by): void {
        $this->points[self::key($messenger, $chatId, $threadId)] = ['point' => $point, 'moved' => null, 'run' => null];
    }

    public function reset(string $messenger, string $chatId, string $threadId = ''): bool {
        $key = self::key($messenger, $chatId, $threadId);
        $found = isset($this->points[$key]);
        unset($this->points[$key]);
        return $found;
    }

    public function move(string $messenger, string $chatId, string $threadId, int $percent, string $reason, int $runId): void {
        $key = self::key($messenger, $chatId, $threadId);
        $this->points[$key] = ['point' => $this->points[$key]['point'] ?? null, 'moved' => $percent, 'run' => $runId];
    }

    public function forgetMove(string $messenger, string $chatId, string $threadId = ''): void {
        $key = self::key($messenger, $chatId, $threadId);
        $point = $this->points[$key]['point'] ?? null;
        unset($this->points[$key]);
        if ($point !== null) {
            $this->points[$key] = ['point' => $point, 'moved' => null, 'run' => null];
        }
    }

    private static function key(string $messenger, string $chatId, string $threadId): string {
        return $messenger . "\0" . $chatId . "\0" . $threadId;
    }
}
