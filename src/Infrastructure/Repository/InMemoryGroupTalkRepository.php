<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Closure;
use OpenCCK\Domain\Repository\GroupTalkRepository;

/** The talk of groups in the memory of the process: for tests and a run without a database. */
final class InMemoryGroupTalkRepository implements GroupTalkRepository {
    private const KEEP = 100;

    /** @var array<string, list<array{int, string, string, bool}>> chat:thread => [time, line, author, reached the agent] */
    private array $talk = [];
    /** @var Closure(): int */
    private readonly Closure $clock;

    /** @param (Closure(): int)|null $clock */
    public function __construct(?Closure $clock = null) {
        $this->clock = $clock ?? static fn(): int => time();
    }

    public function add(string $messenger, string $chatId, string $threadId, string $line, string $userId = ''): void {
        $key = (string) new \OpenCCK\Domain\Messenger\Place($messenger, $chatId, $threadId);
        $this->talk[$key][] = [($this->clock)(), $line, $userId, false];
        $this->talk[$key] = array_slice($this->talk[$key], -self::KEEP);
    }

    public function delivered(string $messenger, string $chatId, string $threadId, string $userId): void {
        $key = (string) new \OpenCCK\Domain\Messenger\Place($messenger, $chatId, $threadId);
        $lines = $this->talk[$key] ?? [];
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            if ($lines[$i][2] === $userId) {
                $marked = [];
                foreach ($lines as $j => $line) {
                    $marked[] = $j === $i ? [$line[0], $line[1], $line[2], true] : $line;
                }
                $this->talk[$key] = $marked;
                return;
            }
        }
    }

    public function recent(string $messenger, string $chatId, string $threadId, int $limit, int $seconds, string $reader = ''): array {
        $since = ($this->clock)() - $seconds;
        $lines = [];
        foreach ($this->talk[(string) new \OpenCCK\Domain\Messenger\Place($messenger, $chatId, $threadId)] ?? [] as [$at, $line, $author, $delivered]) {
            if ($at >= $since && !($delivered && $reader !== '' && $author === $reader)) {
                $lines[] = $line;
            }
        }
        return array_slice($lines, -$limit);
    }

    public function senders(string $messenger, string $chatId, string $threadId, int $seconds): array {
        $since = ($this->clock)() - $seconds;
        $sender = [];
        foreach ($this->talk[(string) new \OpenCCK\Domain\Messenger\Place($messenger, $chatId, $threadId)] ?? [] as [$at, , $userId]) {
            if ($at >= $since && $userId !== '') {
                $sender[$userId] = true;
            }
        }
        return array_map(strval(...), array_keys($sender));
    }

    public function forget(string $messenger, string $chatId): void {
        foreach (array_keys($this->talk) as $key) {
            if (\OpenCCK\Domain\Messenger\Place::parse($key)->chat()->equals(new \OpenCCK\Domain\Messenger\Place($messenger, $chatId))) {
                unset($this->talk[$key]);
            }
        }
    }
}
