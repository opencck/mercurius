<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Group\Group;
use OpenCCK\Domain\Repository\GroupRepository;

final class InMemoryGroupRepository implements GroupRepository {
    /** @var array<string, Group> */
    public array $groups = [];
    /** @var array<string, string> channel:former number => channel:number */
    private array $former = [];

    public function find(string $messenger, string $chatId): ?Group {
        return $this->groups[$messenger . ':' . $chatId] ?? null;
    }

    public function setForum(string $messenger, string $chatId, bool $forum): void {
        $this->with($messenger, $chatId, static fn(Group $g): Group => new Group($g->messenger, $g->chatId, $g->title, $g->status, $g->mode, $forum, $g->dailyTokens, $g->card));
    }

    public function setTitle(string $messenger, string $chatId, string $title): void {
        $this->with($messenger, $chatId, static fn(Group $g): Group => new Group($g->messenger, $g->chatId, $title, $g->status, $g->mode, $g->forum, $g->dailyTokens, $g->card));
    }

    public function create(string $messenger, string $chatId, string $title): bool {
        if (isset($this->groups[$messenger . ':' . $chatId])) {
            return false;
        }
        $this->groups[$messenger . ':' . $chatId] = new Group($messenger, $chatId, $title, Group::PENDING, Group::MENTION);
        return true;
    }

    public function decide(string $messenger, string $chatId, string $status, string $mode): ?Group {
        return $this->with($messenger, $chatId, static fn(Group $g): Group => new Group($g->messenger, $g->chatId, $g->title, $status, $mode, $g->forum, $g->dailyTokens, $g->card));
    }

    public function setMode(string $messenger, string $chatId, string $mode): ?Group {
        return $this->find($messenger, $chatId)?->status === Group::APPROVED ? $this->decide($messenger, $chatId, Group::APPROVED, $mode) : null;
    }

    public function setDailyTokens(string $messenger, string $chatId, ?int $tokens): ?Group {
        return $this->with($messenger, $chatId, static fn(Group $g): Group => new Group($g->messenger, $g->chatId, $g->title, $g->status, $g->mode, $g->forum, $tokens, $g->card));
    }

    public function setCard(string $messenger, string $chatId, ?string $card): void {
        $this->with($messenger, $chatId, static fn(Group $g): Group => new Group($g->messenger, $g->chatId, $g->title, $g->status, $g->mode, $g->forum, $g->dailyTokens, $card));
    }

    public function reset(string $messenger, string $chatId): ?Group {
        return $this->with($messenger, $chatId, static fn(Group $g): Group => new Group($g->messenger, $g->chatId, $g->title, Group::PENDING, Group::MENTION, $g->forum, $g->dailyTokens, $g->card));
    }

    public function move(string $messenger, string $fromChatId, string $toChatId): ?Group {
        $g = $this->groups[$messenger . ':' . $fromChatId] ?? null;
        if ($g === null) {
            return null;
        }
        unset($this->groups[$messenger . ':' . $fromChatId]);
        $this->former[$messenger . ':' . $fromChatId] = $messenger . ':' . $toChatId;
        $now = $this->groups[$messenger . ':' . $toChatId] ?? null;
        $decided = $now !== null && $now->status !== Group::PENDING;
        return $this->groups[$messenger . ':' . $toChatId] = new Group(
            $messenger,
            $toChatId,
            $now->title ?? $g->title,
            $decided ? $now->status : $g->status,
            $decided ? $now->mode : $g->mode,
            $now->forum ?? false,
            $now->dailyTokens ?? $g->dailyTokens,
            $now?->card,
        );
    }

    public function formerly(string $messenger, string $chatId): ?Group {
        $key = $this->former[$messenger . ':' . $chatId] ?? null;
        return $key === null ? null : ($this->groups[$key] ?? null);
    }

    public function all(): array {
        return array_values($this->groups);
    }

    /** @param \Closure(Group): Group $change */
    private function with(string $messenger, string $chatId, \Closure $change): ?Group {
        $g = $this->groups[$messenger . ':' . $chatId] ?? null;
        return $g === null ? null : $this->groups[$messenger . ':' . $chatId] = $change($g);
    }
}
