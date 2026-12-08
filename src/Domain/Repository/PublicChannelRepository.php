<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use DateTimeImmutable;
use OpenCCK\Domain\Group\PublicChannelPost;
use OpenCCK\Domain\Group\PublicChannel;

/**
 * Channels where the bot is an admin, and their posts.
 */
interface PublicChannelRepository {
    public function find(string $messenger, string $chatId): ?PublicChannel;

    /** @return list<PublicChannel> available ones first */
    public function all(): array;

    /** Records the channel as Telegram reported it; returns what was there before, null for a new one. */
    public function save(PublicChannel $publicChannel): ?PublicChannel;

    /** A new post or a new text of a known one; a post of an unknown channel is not kept. */
    public function savePost(string $messenger, string $chatId, string $messageId, string $text, DateTimeImmutable $at, bool $edited): void;

    public function deletePost(string $messenger, string $chatId, string $messageId): void;

    public function post(string $messenger, string $chatId, string $messageId): ?PublicChannelPost;

    /** @return list<PublicChannelPost> the latest first */
    public function posts(string $messenger, string $chatId, int $limit): array;
}
