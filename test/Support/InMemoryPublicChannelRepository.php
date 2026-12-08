<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use DateTimeImmutable;
use OpenCCK\Domain\Group\PublicChannelPost;
use OpenCCK\Domain\Group\PublicChannel;
use OpenCCK\Domain\Repository\PublicChannelRepository;

final class InMemoryPublicChannelRepository implements PublicChannelRepository {
    /** @var array<string, PublicChannel> */
    private array $publicChannels = [];
    /** @var array<string, array<string, PublicChannelPost>> */
    private array $posts = [];

    public function find(string $messenger, string $chatId): ?PublicChannel {
        return $this->publicChannels[$messenger . ':' . $chatId] ?? null;
    }

    public function all(): array {
        $all = array_values($this->publicChannels);
        usort($all, static fn(PublicChannel $a, PublicChannel $b): int => [!$a->available, $a->title] <=> [!$b->available, $b->title]);
        return $all;
    }

    public function save(PublicChannel $publicChannel): ?PublicChannel {
        $before = $this->find($publicChannel->messenger, $publicChannel->chatId);
        $this->publicChannels[$publicChannel->messenger . ':' . $publicChannel->chatId] = $publicChannel;
        return $before;
    }

    public function savePost(string $messenger, string $chatId, string $messageId, string $text, DateTimeImmutable $at, bool $edited): void {
        if ($this->find($messenger, $chatId) === null) {
            return;
        }
        $old = $this->posts[$messenger . ':' . $chatId][$messageId] ?? null;
        $this->posts[$messenger . ':' . $chatId][$messageId] = $edited && $old !== null
            ? new PublicChannelPost($messageId, $text, $old->postedAt, $at)
            : new PublicChannelPost($messageId, $text, $old->postedAt ?? $at, $edited ? $at : null);
    }

    public function deletePost(string $messenger, string $chatId, string $messageId): void {
        unset($this->posts[$messenger . ':' . $chatId][$messageId]);
    }

    public function post(string $messenger, string $chatId, string $messageId): ?PublicChannelPost {
        return $this->posts[$messenger . ':' . $chatId][$messageId] ?? null;
    }

    public function posts(string $messenger, string $chatId, int $limit): array {
        $posts = array_values($this->posts[$messenger . ':' . $chatId] ?? []);
        usort($posts, static fn(PublicChannelPost $a, PublicChannelPost $b): int => $b->postedAt <=> $a->postedAt);
        return array_slice($posts, 0, $limit);
    }
}
