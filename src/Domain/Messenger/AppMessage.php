<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Messenger;

use DateTimeImmutable;

/**
 * A message of the history of a chat of the messenger ws, as the client app shows it: who wrote it (a member or the
 * bot), the text whole, the buttons and the files — their names, types, sizes and ids, never their content.
 *
 * spec: brief/client-app.md#устройство-протокола
 */
final readonly class AppMessage {
    public const PERSON = 'person';
    public const BOT = 'bot';
    /** the longest text kept, in characters: a message of the messenger ws */
    public const TEXT_MAX = 65536;
    /** the most files of a message */
    public const FILES_MAX = 10;
    /** what a file of a message is: the values of the kinds of attachments of a messenger */
    public const KINDS = ['voice', 'audio', 'video_note', 'photo', 'video', 'animation', 'document'];
    /** the longest quote of a reply, in characters: the bound of a quote of Telegram */
    public const QUOTE_MAX = 1024;
    /** the longest name of an author or a file, in characters */
    public const NAME_MAX = 255;

    /**
     * @param list<list<array{text: string, data: string}>> $buttons
     * @param list<array{name: string, mime: ?string, size: int, file: ?string, kind: string, duration?: int, transcript?: ?string}> $files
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
        /** the piece of the replied message the member selected; null — the reply is to the whole message, or none */
        public ?string $quote = null,
    ) {}

    /**
     * A file of a message as the history keeps it, from what a store or a frame holds: its name, type, size, id and kind
     * (one of KINDS; by the type when none was kept), how long a sound plays, and what a voice said — null until it is
     * recognised. Null when it is not a file.
     *
     * spec: brief/client-app.md#голос-в-клиентском-приложении
     *
     * @return array{name: string, mime: ?string, size: int, file: ?string, kind: string, duration?: int, transcript?: ?string}|null
     */
    public static function file(mixed $given): ?array {
        if (!is_array($given) || !isset($given['name']) || !is_string($given['name'])) {
            return null;
        }
        $mime = isset($given['mime']) && is_string($given['mime']) ? $given['mime'] : null;
        $kind = isset($given['kind']) && in_array($given['kind'], self::KINDS, true) ? $given['kind'] : null;
        $file = [
            'name' => $given['name'],
            'mime' => $mime,
            'size' => isset($given['size']) && is_int($given['size']) ? $given['size'] : 0,
            // rows kept before files had ids read without one
            'file' => isset($given['file']) && is_string($given['file']) ? $given['file'] : null,
            'kind' => $kind ?? self::kindOfMime($mime),
        ];
        if (isset($given['duration']) && is_int($given['duration'])) {
            $file['duration'] = $given['duration'];
        }
        if (array_key_exists('transcript', $given)) {
            $file['transcript'] = is_string($given['transcript']) ? $given['transcript'] : null;
        }
        return $file;
    }

    /** What a file is by its type, as the messenger ws decides for a file without a kind. */
    public static function kindOfMime(?string $mime): string {
        $mime = strtolower($mime ?? '');
        return match (true) {
            str_starts_with($mime, 'image/') => 'photo',
            str_starts_with($mime, 'audio/') => 'audio',
            str_starts_with($mime, 'video/') => 'video',
            default => 'document',
        };
    }
}
