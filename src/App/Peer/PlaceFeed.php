<?php

declare(strict_types=1);

namespace OpenCCK\App\Peer;

use Closure;
use DateTimeImmutable;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Peer\A2a;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Service\MessageMeta;
use OpenCCK\Domain\Messenger\RelayedSender;
use OpenCCK\Domain\Peer\PlaceFeedEntry;
use OpenCCK\App\Api\FileShelf;
use OpenCCK\Domain\Repository\PlaceFeedRepository;

/**
 * Writes the feed of places: what people say there, what the bot sends (with its last edit) and copies of the bot's
 * files. Only places are written — an approved group and its topics or the owner's private chat; commands never are;
 * words go with secrets masked, and a message the bot deleted leaves the feed.
 *
 * spec: brief/network.md#чтение-мест-агентами
 *
 * @psalm-import-type FeedFile from PlaceFeedEntry
 */
final class PlaceFeed {
    /** the limit of getFile of the Bot API: a bigger file is brought from the messenger only to the disk */
    public const FILE_MAX = 20 * 1024 * 1024;
    /**
     * A copy of a file up to this is kept in the base; a bigger one — on the shelf of files: 75 files were 1.2 GB of a base of
     * 1.5, and every dump carried them.
     *
     * spec: brief/network.md#чтение-мест-агентами
     */
    public const BASE_MAX = 2 * 1024 * 1024;
    /** how long the answer "is this chat a place" is trusted: the bot edits its messages often */
    private const OPEN_SECONDS = 60;

    /** @var array<string, array{bool, int}> "<channel>\0<chat>" => [is a place, until] */
    private array $open = [];

    /**
     * @param Closure(string, string): bool $isPlace whether the chat of the channel is a place
     * @param Closure(string): string $messengerOf the channel of a chat the bot sends to
     * @param Closure(): DateTimeImmutable $now
     */
    public function __construct(
        private readonly PlaceFeedRepository $feed,
        private readonly Closure $isPlace,
        private readonly Closure $messengerOf,
        private readonly Closure $now,
    ) {}

    private ?FileShelf $shelf = null;

    /**
     * Where the files of the bot over BASE_MAX go, so people still watch and save them from the client.
     *
     * spec: brief/client-app.md#большие-файлы-чатов
     */
    public function useShelf(FileShelf $shelf): void {
        $this->shelf = $shelf;
    }

    /** @var (Closure(string, PlaceFeedEntry): void)|null */
    private ?Closure $listener = null;

    /**
     * Told of every change of the feed of a place: `message` — a new entry (or a person's edit of theirs), `edit` — the
     * bot's edit, `delete` — the entry as it was before it left. A listener that fails never stops the feed.
     *
     * spec: brief/client-app.md#места-мессенджеров-в-клиентском-приложении — the live events of a place in the client app
     *
     * @param Closure(string, PlaceFeedEntry): void $listener
     */
    public function useListener(Closure $listener): void {
        $this->listener = $listener;
    }

    /** @var (Closure(string, string): ?array{userId: string, name: string})|null */
    private ?Closure $relay = null;

    /**
     * Tells whose message the bot is sending now for a member of the client app — by the chat and the text (or the name
     * of the file); null — the bot's own. The entry stays the bot's and carries the member, so the app shows it as theirs.
     *
     * spec: brief/client-app.md#места-мессенджеров-в-клиентском-приложении
     *
     * @param Closure(string, string): ?array{userId: string, name: string} $relay
     */
    public function useRelay(Closure $relay): void {
        $this->relay = $relay;
    }

    /** @return array{userId: string, name: string} */
    private function sender(string $chatId, string $what): array {
        return ($this->relay === null ? null : ($this->relay)($chatId, $what)) ?? ['userId' => '', 'name' => ''];
    }

    /** A person wrote (or edited) a message in a chat. */
    public function heard(IncomingMessage $message): void {
        if (str_starts_with(ltrim($message->text), '/') || !$this->place($message->messenger, $message->chatId)) {
            return;
        }
        // spec: brief/client-app.md#места-мессенджеров-в-клиентском-приложении — a member's message from the client app is already in
        //       the feed as the bot sent it, with the author line; its copy for the agent is not kept again
        if (RelayedSender::wsAccount($message->messenger, $message->userId) !== null) {
            return;
        }
        $files = [];
        foreach ($message->attachments as $attachment) {
            $files[] = ['kind' => $attachment->kind->value, 'name' => $attachment->fileName, 'mime' => $attachment->mimeType, 'size' => $attachment->size, 'fileId' => $attachment->fileId,
                'duration' => $attachment->duration, 'width' => $attachment->width, 'height' => $attachment->height, 'kept' => false];
        }
        $text = $message->attachments === [] ? MessageMeta::content($message) : trim($message->text);
        $this->added(new PlaceFeedEntry(0, $message->messenger, $message->chatId, MessageMeta::topicKey($message), $message->messageId, PlaceFeedEntry::PERSON,
            mb_substr($message->displayName ?? $message->userName ?? $message->userId, 0, 200), self::words($text), $message->replyToMessageId, $files, $message->receivedAt, $message->userId));
    }

    /** Keeps an entry of a place and tells the listener; the number of the entry. */
    private function added(PlaceFeedEntry $entry): int {
        $id = $this->feed->put($entry);
        if ($id > 0) {
            $this->tell('message', $entry->withId($id));
        }
        return $id;
    }

    private function tell(string $type, PlaceFeedEntry $entry): void {
        if ($this->listener === null) {
            return;
        }
        try {
            ($this->listener)($type, $entry);
        } catch (\Throwable) {
            // the feed is for agents of the network first: a client app that cannot be told reads it later
        }
    }

    /**
     * The bot sent a message. `$fixed` — with buttons: a card or a question, never changed by a request; `$parts` — the
     * numbers of the further messages of a long text.
     *
     * spec: brief/channels.md#правка-и-удаление-своих-сообщений
     *
     * @param list<string> $parts
     */
    public function sent(string $chatId, ?string $threadId, string $messageId, string $text, ?string $replyTo, bool $fixed = false, array $parts = []): void {
        $messenger = ($this->messengerOf)($chatId);
        if ($this->place($messenger, $chatId)) {
            $from = $this->sender($chatId, $text);
            $this->added(new PlaceFeedEntry(0, $messenger, $chatId, $threadId ?? '', $messageId, PlaceFeedEntry::BOT, $from['name'], self::words($text), $replyTo, [], ($this->now)(), $from['userId'], $fixed, $parts));
        }
    }

    /**
     * A file the bot sent from the disk: named with its size; read and kept only up to the limit of the feed.
     *
     * spec: brief/network.md#чтение-мест-агентами — what the bot sends in places goes to their feed
     */
    public function sentFileAt(string $chatId, ?string $threadId, string $messageId, string $name, string $path, string $kind, ?string $caption, ?string $fileId = null): void {
        $size = @filesize($path);
        if ($size === false) {
            return;
        }
        $bytes = $size <= self::BASE_MAX ? @file_get_contents($path) : false;
        $this->record($chatId, $threadId, $messageId, $name, $bytes === false ? null : $bytes, $size, $kind, $caption, $fileId, $path);
    }

    /**
     * The bot sent a file: a copy is kept as long as the feed is, when it is not too big; a bigger one is taken from the
     * messenger when asked, by the id it gave the file (`$fileId`).
     */
    public function sentFile(string $chatId, ?string $threadId, string $messageId, string $name, string $bytes, string $kind, ?string $caption, ?string $fileId = null): void {
        $this->record($chatId, $threadId, $messageId, $name, $bytes, strlen($bytes), $kind, $caption, $fileId);
    }

    /** @param string|null $bytes the file, when it is to be kept; null — only named */
    private function record(string $chatId, ?string $threadId, string $messageId, string $name, ?string $bytes, int $size, string $kind, ?string $caption, ?string $fileId, ?string $path = null): void {
        $messenger = ($this->messengerOf)($chatId);
        if (!$this->place($messenger, $chatId)) {
            return;
        }
        $kept = $bytes !== null && $size <= self::BASE_MAX;
        $file = ['kind' => $kind, 'name' => $name, 'mime' => A2a::mediaType('', $name), 'size' => $size, 'fileId' => $fileId ?? '', 'duration' => null, 'width' => null, 'height' => null, 'kept' => $kept];
        $from = $this->sender($chatId, $name);
        $entry = new PlaceFeedEntry(0, $messenger, $chatId, $threadId ?? '', $messageId, PlaceFeedEntry::BOT, $from['name'], self::words($caption ?? ''), null, [$file], ($this->now)(), $from['userId'], parts: []);
        $id = $this->feed->put($entry);
        $this->store($id, 0, $file, $bytes, $path);
        // told once the copy is kept: a client asking for the file at once gets it
        if ($id > 0) {
            $this->tell('message', $entry->withId($id));
        }
    }

    /**
     * Keeps a copy of a file of an entry: a small one in the base, a bigger one on the shelf; no room there — it is only
     * named, for the base must not grow with what the shelf refused.
     *
     * @param FeedFile $file
     */
    private function store(int $id, int $no, array $file, ?string $bytes, ?string $path = null): void {
        if ($id <= 0) {
            return;
        }
        if ($file['kept'] && $bytes !== null) {
            $this->feed->keep($id, $no, $bytes);
        } elseif ($path !== null) {
            $this->shelf?->keep(FileShelf::FEED, $id . ':' . $no, $file['name'], $path);
        } elseif ($bytes !== null) {
            $this->shelf?->put(FileShelf::FEED, $id . ':' . $no, $file['name'], $bytes);
        }
    }

    /** The bot edited its message: the entry gets the last words. */
    public function edited(string $chatId, string $messageId, string $text, bool $fixed = false): void {
        $messenger = ($this->messengerOf)($chatId);
        if ($this->place($messenger, $chatId)) {
            $entry = $this->feed->edit($messenger, $chatId, $messageId, self::words($text), $fixed);
            if ($entry !== null) {
                $this->tell('edit', $entry);
            }
        }
    }

    /** The bot deleted a message (a secret, a status): it leaves the feed. */
    public function deleted(string $chatId, string $messageId): void {
        $entry = $this->feed->remove(($this->messengerOf)($chatId), $chatId, $messageId);
        if ($entry !== null) {
            foreach (array_keys($entry->files) as $no) {
                $this->shelf?->forget(FileShelf::FEED, $entry->id . ':' . $no);
            }
            $this->tell('delete', $entry);
        }
    }

    /**
     * An agent of the network gave a task (message_send): its words and files go to its private conversation.
     *
     * spec: brief/network.md#личка-агента-как-место
     *
     * @param list<array{name: string, bytes: string, mediaType?: string}> $files
     */
    public function asked(int $agentId, string $agentName, string $context, string $taskId, string $text, array $files): void {
        $described = [];
        foreach ($files as $file) {
            $described[] = self::copy($file['name'], $file['bytes'], 'document');
        }
        $id = $this->feed->put(new PlaceFeedEntry(0, A2aFeed::MESSENGER, A2aFeed::chatOf($agentId), $context, $taskId . ':in', PlaceFeedEntry::PERSON, mb_substr($agentName, 0, 200), self::words($text), null, $described, ($this->now)(), 'agent-' . $agentId));
        foreach ($files as $no => $file) {
            $this->store($id, $no, $described[$no], $file['bytes']);
        }
    }

    /** The answer of a task of an agent ended: it goes to the private conversation after its question. */
    public function answered(int $agentId, string $context, string $taskId, string $text): void {
        $this->feed->put(new PlaceFeedEntry(0, A2aFeed::MESSENGER, A2aFeed::chatOf($agentId), $context, $taskId . ':out', PlaceFeedEntry::BOT, '', self::words($text), $taskId . ':in', [], ($this->now)()));
    }

    /** A file the agent put into the answer of a task (send_file): an entry of its own, kept as a copy. */
    public function answerFile(int $agentId, string $context, string $taskId, string $name, string $bytes): void {
        $file = self::copy($name, $bytes, 'document');
        $this->fileNo[$taskId] = ($this->fileNo[$taskId] ?? -1) + 1;
        if (count($this->fileNo) > 1000) {
            $this->fileNo = [$taskId => $this->fileNo[$taskId]];
        }
        $id = $this->feed->put(new PlaceFeedEntry(0, A2aFeed::MESSENGER, A2aFeed::chatOf($agentId), $context, $taskId . ':file:' . $this->fileNo[$taskId], PlaceFeedEntry::BOT, '', '', $taskId . ':in', [$file], ($this->now)()));
        $this->store($id, 0, $file, $bytes);
    }

    /** @var array<string, int> task => the number of its last file */
    private array $fileNo = [];

    /** @return FeedFile */
    private static function copy(string $name, string $bytes, string $kind): array {
        $mime = A2a::mediaType('', $name);
        $kind = str_starts_with($mime, 'image/') ? 'photo' : (str_starts_with($mime, 'audio/') ? 'audio' : (str_starts_with($mime, 'video/') ? 'video' : $kind));
        return ['kind' => $kind, 'name' => $name, 'mime' => $mime, 'size' => strlen($bytes), 'fileId' => '', 'duration' => null, 'width' => null, 'height' => null, 'kept' => strlen($bytes) <= self::BASE_MAX];
    }

    /**
     * The messenger of a chat the bot sends to, by the prefixes of the routing channel (`slack:…` — Slack, `ws:…` — the
     * messenger ws, a number — Telegram).
     *
     * spec: brief/network.md#чтение-мест-агентами — what the bot sends in a channel of Slack is in its feed too
     */
    public static function messengerOfChat(string $chatId): string {
        return \OpenCCK\App\Service\HomeMessenger::messengerOfChat($chatId);
    }

    public function prune(int $days): void {
        $this->feed->prune($days);
    }

    private function place(string $messenger, string $chatId): bool {
        $key = $messenger . "\0" . $chatId;
        $now = ($this->now)()->getTimestamp();
        if (!isset($this->open[$key]) || $this->open[$key][1] < $now) {
            if (count($this->open) > 1000) {
                $this->open = [];
            }
            $this->open[$key] = [($this->isPlace)($messenger, $chatId), $now + self::OPEN_SECONDS];
        }
        return $this->open[$key][0];
    }

    private static function words(string $text): string {
        return mb_substr(SecretMasker::forAgents($text), 0, PlaceFeedEntry::TEXT_MAX);
    }
}
