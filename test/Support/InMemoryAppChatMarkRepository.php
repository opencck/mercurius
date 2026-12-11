<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use DateTimeImmutable;
use OpenCCK\Domain\Repository\AppChatMarkRepository;

final class InMemoryAppChatMarkRepository implements AppChatMarkRepository {
    /** @var array<int, array<string, array{readAt: ?DateTimeImmutable, pinned: bool, changed: int}>> */
    private array $rows = [];
    private int $tick = 0;

    public function of(int $memberId): array {
        $out = [];
        foreach ($this->rows[$memberId] ?? [] as $chat => $row) {
            $out[$chat] = ['readAt' => $row['readAt'], 'pinned' => $row['pinned']];
        }
        return $out;
    }

    public function read(int $memberId, string $chat, DateTimeImmutable $at): void {
        $row = $this->rows[$memberId][$chat] ?? ['readAt' => null, 'pinned' => false, 'changed' => 0];
        $this->rows[$memberId][$chat] = ['readAt' => $at, 'pinned' => $row['pinned'], 'changed' => ++$this->tick];
        $this->evict($memberId, $chat);
    }

    public function seed(int $memberId, array $chats, DateTimeImmutable $at): void {
        foreach ($chats as $chat) {
            if (count($this->rows[$memberId] ?? []) >= self::MARKS_MAX) {
                return;
            }
            if (!isset($this->rows[$memberId][$chat])) {
                $this->rows[$memberId][$chat] = ['readAt' => $at, 'pinned' => false, 'changed' => ++$this->tick];
            }
        }
    }

    public function pin(int $memberId, string $chat, bool $pinned): bool {
        $row = $this->rows[$memberId][$chat] ?? ['readAt' => null, 'pinned' => false, 'changed' => 0];
        if ($pinned && !$row['pinned'] && count(array_filter($this->rows[$memberId] ?? [], static fn(array $r): bool => $r['pinned'])) >= self::PINNED_MAX) {
            return false;
        }
        $this->rows[$memberId][$chat] = ['readAt' => $row['readAt'], 'pinned' => $pinned, 'changed' => ++$this->tick];
        $this->evict($memberId, $chat);
        return true;
    }

    public function forgetChat(string $chat): void {
        foreach (array_keys($this->rows) as $memberId) {
            unset($this->rows[$memberId][$chat]);
        }
    }

    public function forget(int $memberId, string $chat): void {
        unset($this->rows[$memberId][$chat]);
    }

    private function evict(int $memberId, string $kept): void {
        while (count($this->rows[$memberId] ?? []) > self::MARKS_MAX) {
            $oldest = null;
            foreach ($this->rows[$memberId] as $chat => $row) {
                if ($chat !== $kept && !$row['pinned'] && ($oldest === null || $row['changed'] < $this->rows[$memberId][$oldest]['changed'])) {
                    $oldest = $chat;
                }
            }
            if ($oldest === null) {
                return;
            }
            unset($this->rows[$memberId][$oldest]);
        }
    }
}
