<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use DateTimeImmutable;
use DomainException;
use OpenCCK\Domain\Messenger\AppChat;
use OpenCCK\Domain\Repository\AppChatRepository;

final class InMemoryAppChatRepository implements AppChatRepository {
    /** @var array<int, AppChat> */
    public array $chats = [];
    /** @var array<int, list<int>> chat => members, by the time they joined */
    public array $members = [];
    private int $next = 0;

    public function create(string $kind, ?int $projectId, int $creatorId, string $title): AppChat {
        AppChat::check($kind, $projectId);
        $chat = new AppChat(++$this->next, $kind, $projectId, $creatorId, AppChat::title($title));
        $this->members[$chat->id] = [$creatorId];
        return $this->chats[$chat->id] = $chat;
    }

    public function find(int $id): ?AppChat {
        return $this->chats[$id] ?? null;
    }

    public function ofMember(int $memberId, bool $archived = false): array {
        return self::sorted(array_filter(
            $this->chats,
            fn(AppChat $c): bool => ($c->archivedAt !== null) === $archived
                && ($c->kind === AppChat::PRIVATE ? $c->creatorId === $memberId : in_array($memberId, $this->members[$c->id] ?? [], true)),
        ));
    }

    public function ofProject(int $projectId): array {
        return self::sorted(array_filter($this->chats, static fn(AppChat $c): bool => $c->projectId === $projectId));
    }

    public function members(int $chatId): array {
        return $this->members[$chatId] ?? [];
    }

    public function join(int $chatId, int $memberId): void {
        $chat = $this->chats[$chatId] ?? null;
        if ($chat === null || in_array($memberId, $this->members[$chatId] ?? [], true)) {
            return;
        }
        if ($chat->kind === AppChat::PRIVATE || count($this->members[$chatId] ?? []) >= AppChat::MAX_MEMBERS) {
            throw new DomainException('The chat takes no more members');
        }
        $this->members[$chatId][] = $memberId;
    }

    public function leave(int $chatId, int $memberId): void {
        if (isset($this->members[$chatId])) {
            $this->members[$chatId] = array_values(array_filter($this->members[$chatId], static fn(int $m): bool => $m !== $memberId));
        }
    }

    public function rename(int $id, string $title): void {
        $title = AppChat::title($title);
        $this->change($id, ['title' => $title]);
    }

    public function archive(int $id, bool $archived): void {
        $this->change($id, ['archivedAt' => $archived ? new DateTimeImmutable() : null]);
    }

    public function delete(int $id): void {
        unset($this->chats[$id], $this->members[$id]);
    }

    public function share(int $id): bool {
        $chat = $this->chats[$id] ?? null;
        if ($chat === null || $chat->kind !== AppChat::PRIVATE || $chat->projectId === null) {
            return false;
        }
        $this->change($id, ['kind' => AppChat::SHARED]);
        return true;
    }

    public function touch(int $id, DateTimeImmutable $at): void {
        $last = $this->chats[$id]->lastMessageAt ?? null;
        if ($last === null || $at > $last) {
            $this->change($id, ['lastMessageAt' => $at]);
        }
    }

    public function setMentionOnly(int $id, bool $on): void {
        $this->change($id, ['mentionOnly' => $on]);
    }

    public function countOfMember(int $memberId): int {
        return count(array_filter($this->chats, static fn(AppChat $c): bool => $c->creatorId === $memberId));
    }

    public function countOfProject(int $projectId): int {
        return count(array_filter($this->chats, static fn(AppChat $c): bool => $c->projectId === $projectId));
    }

    public function countByKind(): array {
        $out = [];
        foreach ($this->chats as $chat) {
            $out[$chat->kind] = ($out[$chat->kind] ?? 0) + 1;
        }
        return $out;
    }

    /** @param array{kind?: string, title?: string, archivedAt?: ?DateTimeImmutable, lastMessageAt?: DateTimeImmutable, mentionOnly?: bool} $with */
    private function change(int $id, array $with): void {
        $c = $this->chats[$id] ?? null;
        if ($c === null) {
            return;
        }
        $this->chats[$id] = new AppChat(
            $c->id,
            $with['kind'] ?? $c->kind,
            $c->projectId,
            $c->creatorId,
            $with['title'] ?? $c->title,
            $with['mentionOnly'] ?? $c->mentionOnly,
            array_key_exists('archivedAt', $with) ? $with['archivedAt'] : $c->archivedAt,
            $with['lastMessageAt'] ?? $c->lastMessageAt,
        );
    }

    /**
     * @param array<int, AppChat> $chats
     * @return list<AppChat>
     */
    private static function sorted(array $chats): array {
        usort($chats, static fn(AppChat $a, AppChat $b): int => [$b->lastMessageAt !== null, $b->lastMessageAt?->getTimestamp(), $b->id]
            <=> [$a->lastMessageAt !== null, $a->lastMessageAt?->getTimestamp(), $a->id]);
        return array_slice($chats, 0, self::LIST_LIMIT);
    }
}
