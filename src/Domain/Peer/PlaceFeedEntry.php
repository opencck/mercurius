<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Peer;

use DateTimeImmutable;

/**
 * One message of a place as agents of the network read it: who wrote it, its words with secrets masked and its files.
 * A file of a person is named by the messenger (fileId); a file of the bot is kept as a copy (kept).
 *
 * spec: brief/network.md#чтение-мест-агентами
 *
 * @psalm-type FeedFile = array{kind: string, name: string, mime: ?string, size: ?int, fileId: string, duration: ?int, width: ?int, height: ?int, kept: bool}
 */
final readonly class PlaceFeedEntry {
    public const PERSON = 'person';
    public const BOT = 'bot';
    public const TEXT_MAX = 4000;

    /**
     * @param list<FeedFile> $files
     */
    public function __construct(
        public int $id,
        public string $messenger,
        public string $chatId,
        public string $threadId,
        public string $messageId,
        public string $author,
        public string $name,
        public string $text,
        public ?string $replyTo,
        public array $files,
        public DateTimeImmutable $at,
        /** who wrote it: the id of the messenger, agent-<number> for an agent of the network, '' for the bot;
         *  ws:p<number> of an entry of the bot — it sent the words of this member of the client app */
        public string $userId = '',
    ) {}

    public function withId(int $id): self {
        return new self($id, $this->messenger, $this->chatId, $this->threadId, $this->messageId, $this->author, $this->name, $this->text, $this->replyTo, $this->files, $this->at, $this->userId);
    }

    public function withText(string $text): self {
        return new self($this->id, $this->messenger, $this->chatId, $this->threadId, $this->messageId, $this->author, $this->name, $text, $this->replyTo, $this->files, $this->at, $this->userId);
    }
}
