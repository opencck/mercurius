<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Messenger;

use DateTimeImmutable;

/**
 * A message of the history of a chat of the messenger ws, as the client app shows it: who wrote it (a member or the
 * bot), the text whole, the buttons and the files — their names, types, sizes and ids, never their content.
 *
 * spec: brief/client-app.md#протокол-клиентского-приложения
 */
final readonly class AppMessage {
    public const PERSON = 'person';
    public const BOT = 'bot';
    /** the longest text kept, in characters: a message of the messenger ws */
    public const TEXT_MAX = 65536;
    /** the most files of a message */
    public const FILES_MAX = 10;
    /** the longest name of an author or a file, in characters */
    public const NAME_MAX = 255;

    /**
     * @param list<list<array{text: string, data: string}>> $buttons
     * @param list<array{name: string, mime: ?string, size: int, file: ?string}> $files
     */
    public function __construct(
        /** the number of the row: the cursor of the pages; 0 for a message not stored yet */
        public int $id,
        public string $chatId,
        /** the id of the message in the messenger ws: `c<n>` from a member, `m<n>` from the bot */
        public string $messageId,
        /** self::PERSON or self::BOT */
        public string $author,
        public ?int $memberId,
        public string $name,
        public string $text,
        public ?string $replyTo,
        public array $buttons,
        public array $files,
        public DateTimeImmutable $at,
        public ?DateTimeImmutable $editedAt = null,
    ) {}
}
