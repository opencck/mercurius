<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Messenger;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * An app chat: a place of the messenger `ws` with its own number, `ws:c<number>`, beside the private chat of a member
 * `ws:p<number>`. A private one has one member, its creator, and may lie in a project; a shared one lies in a project
 * and has its members. Each has its own conversation.
 *
 * spec: brief/client-app.md#чаты-клиентского-приложения
 */
final readonly class AppChat {
    public const PRIVATE = 'private';
    public const SHARED = 'shared';
    /** the chat id of an app chat in the messenger ws: the prefix and the number */
    public const PREFIX = 'ws:c';

    /** the longest title, in characters */
    public const MAX_TITLE = 120;
    /** the most members of a shared chat */
    public const MAX_MEMBERS = 100;
    /** the most chats a member creates */
    public const MAX_OF_MEMBER = 500;
    /** the most chats of a project */
    public const MAX_OF_PROJECT = 200;

    /** a number of up to 18 digits always fits a bigint */
    private const ID = '/^ws:c([1-9][0-9]{0,17})$/D';

    public function __construct(
        public int $id,
        /** self::PRIVATE or self::SHARED */
        public string $kind,
        public ?int $projectId,
        public int $creatorId,
        public string $title,
        /** in a shared chat the agent answers only when mentioned */
        public bool $mentionOnly = false,
        public ?DateTimeImmutable $archivedAt = null,
        public ?DateTimeImmutable $lastMessageAt = null,
    ) {}

    /** The chat id of this chat in the messenger ws. */
    public function place(): string {
        return self::PREFIX . $this->id;
    }

    /**
     * The number of an app chat from its chat id; null for anything else: another kind of chat, a thread, a number with
     * a leading zero, zero or a sign, or anything after the number.
     */
    public static function idOf(string $chatId): ?int {
        return preg_match(self::ID, $chatId, $m) === 1 ? (int) $m[1] : null;
    }

    /**
     * A title as it is kept: trimmed, not empty, not longer than MAX_TITLE characters.
     *
     * @throws InvalidArgumentException
     */
    public static function title(string $title): string {
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > self::MAX_TITLE) {
            throw new InvalidArgumentException(sprintf('The title of a chat takes 1 to %d characters', self::MAX_TITLE));
        }
        return $title;
    }

    /**
     * Checks the kind and its project: a shared chat lies in a project.
     *
     * @throws InvalidArgumentException
     */
    public static function check(string $kind, ?int $projectId): void {
        if ($kind !== self::PRIVATE && $kind !== self::SHARED) {
            throw new InvalidArgumentException(sprintf('Unknown kind of chat: %s', $kind));
        }
        if ($kind === self::SHARED && $projectId === null) {
            throw new InvalidArgumentException('A shared chat lies in a project');
        }
    }
}
