<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use DateTimeImmutable;
use DateTimeZone;
use OpenCCK\Domain\Group\PublicChannelPost;
use OpenCCK\Domain\Group\PublicChannel;
use OpenCCK\Domain\Repository\PublicChannelRepository;

final class PostgresPublicChannelRepository implements PublicChannelRepository {
    private const PUBLIC_CHANNEL = 'messenger, chat_id, title, can_post, can_edit, can_delete, available';
    private const POST = "message_id, text, to_char(posted_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS') AS posted, to_char(edited_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS') AS edited";

    public function __construct(private readonly PostgresLink $db) {}

    public function find(string $messenger, string $chatId): ?PublicChannel {
        $row = $this->db->execute('SELECT ' . self::PUBLIC_CHANNEL . ' FROM public_channels WHERE messenger = ? AND chat_id = ?', [$messenger, $chatId])->fetchRow();
        return $row === null ? null : self::publicChannel($row);
    }

    public function all(): array {
        $found = [];
        foreach ($this->db->query('SELECT ' . self::PUBLIC_CHANNEL . ' FROM public_channels ORDER BY NOT available, title') as $row) {
            $found[] = self::publicChannel($row);
        }
        return $found;
    }

    public function save(PublicChannel $publicChannel): ?PublicChannel {
        $before = $this->find($publicChannel->messenger, $publicChannel->chatId);
        $this->db->execute(
            'INSERT INTO public_channels (messenger, chat_id, title, can_post, can_edit, can_delete, available) VALUES (?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (messenger, chat_id) DO UPDATE SET title = excluded.title, can_post = excluded.can_post, can_edit = excluded.can_edit,
                can_delete = excluded.can_delete, available = excluded.available, updated_at = now()',
            [$publicChannel->messenger, $publicChannel->chatId, $publicChannel->title, $publicChannel->canPost, $publicChannel->canEdit, $publicChannel->canDelete, $publicChannel->available],
        );
        return $before;
    }

    public function savePost(string $messenger, string $chatId, string $messageId, string $text, DateTimeImmutable $at, bool $edited): void {
        $time = $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
        $this->db->execute(
            'INSERT INTO public_channel_posts (messenger, chat_id, message_id, text, posted_at, edited_at)
             SELECT ?, ?, ?, ?, ?::timestamptz, CASE WHEN ? THEN ?::timestamptz END
             WHERE EXISTS (SELECT 1 FROM public_channels WHERE messenger = ? AND chat_id = ?)
             ON CONFLICT (messenger, chat_id, message_id) DO UPDATE SET text = excluded.text,
                edited_at = CASE WHEN ? THEN excluded.edited_at ELSE public_channel_posts.edited_at END',
            [$messenger, $chatId, $messageId, $text, $time, $edited, $time, $messenger, $chatId, $edited],
        );
    }

    public function deletePost(string $messenger, string $chatId, string $messageId): void {
        $this->db->execute('DELETE FROM public_channel_posts WHERE messenger = ? AND chat_id = ? AND message_id = ?', [$messenger, $chatId, $messageId]);
    }

    public function post(string $messenger, string $chatId, string $messageId): ?PublicChannelPost {
        $row = $this->db->execute('SELECT ' . self::POST . ' FROM public_channel_posts WHERE messenger = ? AND chat_id = ? AND message_id = ?', [$messenger, $chatId, $messageId])->fetchRow();
        return $row === null ? null : self::post_($row);
    }

    public function posts(string $messenger, string $chatId, int $limit): array {
        $found = [];
        foreach ($this->db->execute('SELECT ' . self::POST . ' FROM public_channel_posts WHERE messenger = ? AND chat_id = ? ORDER BY posted_at DESC, message_id DESC LIMIT ?', [$messenger, $chatId, $limit]) as $row) {
            $found[] = self::post_($row);
        }
        return $found;
    }

    /** @param array<string, mixed> $row */
    private static function publicChannel(array $row): PublicChannel {
        $s = static fn(string $k): string => isset($row[$k]) && is_string($row[$k]) ? $row[$k] : '';
        $b = static fn(string $k): bool => ($row[$k] ?? false) === true;
        return new PublicChannel($s('messenger'), $s('chat_id'), $s('title'), $b('can_post'), $b('can_edit'), $b('can_delete'), $b('available'));
    }

    /** @param array<string, mixed> $row */
    private static function post_(array $row): PublicChannelPost {
        $s = static fn(string $k): string => isset($row[$k]) && is_string($row[$k]) ? $row[$k] : '';
        $utc = new DateTimeZone('UTC');
        $edited = $s('edited');
        return new PublicChannelPost($s('message_id'), $s('text'), new DateTimeImmutable($s('posted') === '' ? 'now' : $s('posted'), $utc), $edited === '' ? null : new DateTimeImmutable($edited, $utc));
    }
}
