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
        /** a card or a question with buttons of the bot: it is not edited or deleted by a request */
        public bool $fixed = false,
        /** @var list<string>|null the numbers of the further messages of a long text; null — not known */
        public ?array $parts = null,
    ) {}

    public function withId(int $id): self {
        return new self($id, $this->messenger, $this->chatId, $this->threadId, $this->messageId, $this->author, $this->name, $this->text, $this->replyTo, $this->files, $this->at, $this->userId, $this->fixed, $this->parts);
    }

    public function withText(string $text, bool $fixed = false): self {
        return new self($this->id, $this->messenger, $this->chatId, $this->threadId, $this->messageId, $this->author, $this->name, $text, $this->replyTo, $this->files, $this->at, $this->userId, $this->fixed || $fixed, $this->parts);
    }

    /** @param list<FeedFile> $files */
    public function withFiles(array $files): self {
        return new self($this->id, $this->messenger, $this->chatId, $this->threadId, $this->messageId, $this->author, $this->name, $this->text, $this->replyTo, $files, $this->at, $this->userId, $this->fixed, $this->parts);
    }
}
