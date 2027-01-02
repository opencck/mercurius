<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Closure;
use OpenCCK\Domain\Group\TalkLine;
use OpenCCK\Domain\Repository\GroupTalkRepository;

/** The talk of groups in the memory of the process: for tests and a run without a database. */
final class InMemoryGroupTalkRepository implements GroupTalkRepository {
    private const KEEP = 100;

    /** @var array<string, list<array{int, TalkLine, ?string}>> chat:thread => [time, line, the thread it is a turn of] */
    private array $talk = [];
    private int $lastId = 0;
    /** @var Closure(): int */
    private readonly Closure $clock;

    /** @param (Closure(): int)|null $clock */
    public function __construct(?Closure $clock = null) {
        $this->clock = $clock ?? static fn(): int => time();
    }

    public function add(string $messenger, string $chatId, string $threadId, string $line, string $userId = '', bool $outsider = false): void {
        $key = (string) new \OpenCCK\Domain\Messenger\Place($messenger, $chatId, $threadId);
        $this->talk[$key][] = [($this->clock)(), new TalkLine(++$this->lastId, $line, $userId, $outsider), null];
        $this->talk[$key] = array_slice($this->talk[$key], -self::KEEP);
    }

    public function turn(string $messenger, string $chatId, string $threadId, string $userId, string $conversationThread): void {
        $key = (string) new \OpenCCK\Domain\Messenger\Place($messenger, $chatId, $threadId);
        $last = null;
        $lines = $this->talk[$key] ?? [];
        foreach ($lines as $i => [, $line]) {
            $last = $line->userId === $userId ? $i : $last;
        }
        $marked = [];
        foreach ($lines as $i => [$at, $line, $turn]) {
            $marked[] = [$at, $line, $i === $last ? $conversationThread : $turn];
        }
        if ($marked !== []) {
            $this->talk[$key] = $marked;
        }
    }

    public function unseen(string $messenger, string $chatId, string $threadId, string $conversationThread, int $afterId, int $seconds, int $limit): array {
        $since = ($this->clock)() - $seconds;
        $lines = [];
        foreach ($this->talk[(string) new \OpenCCK\Domain\Messenger\Place($messenger, $chatId, $threadId)] ?? [] as [$at, $line, $turn]) {
            if ($at >= $since && $line->id > $afterId && $turn !== $conversationThread) {
                $lines[] = $line;
            }
        }
        return [array_slice($lines, -$limit), count($lines)];
    }

    public function outsiderSince(string $messenger, string $chatId, string $threadId, int $seconds): bool {
        $since = ($this->clock)() - $seconds;
        foreach ($this->talk[(string) new \OpenCCK\Domain\Messenger\Place($messenger, $chatId, $threadId)] ?? [] as [$at, $line]) {
            if ($at >= $since && $line->outsider) {
                return true;
            }
        }
        return false;
    }

    public function senders(string $messenger, string $chatId, string $threadId, int $seconds): array {
        $since = ($this->clock)() - $seconds;
        $sender = [];
        foreach ($this->talk[(string) new \OpenCCK\Domain\Messenger\Place($messenger, $chatId, $threadId)] ?? [] as [$at, $line]) {
            if ($at >= $since && $line->userId !== '') {
                $sender[$line->userId] = true;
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
