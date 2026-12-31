<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Mercurius\Device\RpcError;
use Mercurius\Messenger\ChatType;
use Mercurius\Messenger\FileDownloads;
use Mercurius\Messenger\FileUploads;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\MediaKind;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\OutgoingMessage;
use Mercurius\Messenger\SessionStatus;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use OpenCCK\App\Peer\PlaceFeed;
use OpenCCK\App\Service\MessengerLimits;
use OpenCCK\App\Service\PlaceKind;
use OpenCCK\App\Service\RunLinks;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Messenger\AppMessage;
use OpenCCK\Domain\Messenger\Place;
use OpenCCK\Domain\Messenger\RelayedSender;
use OpenCCK\Domain\Peer\PlaceFeedEntry;
use OpenCCK\Domain\Repository\GroupRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use OpenCCK\Domain\Repository\PlaceFeedRepository;
use Psr\Log\LoggerInterface;

use function Amp\async;
use function Mercurius\I18n\t;

/**
 * The places of Telegram and Slack in the client app: their address in the protocol, a page of their feed in the shape
 * of the app history, the new entries of the feed as live events of the place, their files, and a message of a member
 * sent into a place. Whether the member may read or write a place is AppChats' to say; this class is called only after.
 *
 * A message from the app goes into the place from the bot under the author line `👤 <name>:` — the path the bot takes
 * for the messages of peers — and then reaches the agent as the member's own message of that place, from
 * `ws:p<number>` (RelayedSender), so the gate of groups, the rights of a run, the mention rule and the mirror of the
 * project apply as to any message there. The feed keeps it once, as the bot sent it, with the member it is of: the app
 * shows it as the member's own, without the author line.
 *
 * spec: brief/client-app.md#места-мессенджеров-в-клиентском-приложении
 * ref: references/hermes-agent/gateway/mirror.py@e96221f:L36-L72 (mirror_to_session) — text delivered to another
 *      platform is added to that place's session as a user turn when it is not the agent speaking; here the
 *      message is not a note in a transcript but a message of the member, taken by the place as any other
 */
final class AppPlaces {
    /** the longest author name in the line before the text */
    public const NAME_MAX = 64;
    /** a file of a person the messenger gives, as PlaceFiles takes it */
    public const FILE_MAX = AppFiles::FILE_MAX;
    /** the messenger refused the message (the bot was removed, the chat is gone) */
    public const REFUSED = -32010;
    /** messages from the app a place takes a minute, from all members together: the bot's own limits are per chat */
    public const PER_MINUTE = 20;
    /** the places whose messages are counted at once; the oldest is forgotten past it */
    private const PLACES_COUNTED = 10_000;
    /** the mark of the author line: a line of the text starting with it gets a dot before it */
    private const MARK = '👤';
    /** the author line before the words of a member, as `app.place.header` writes it */
    private const HEADER = '/^👤 [^\n]*:\n\n/u';
    /** a chat id and a thread of a place as the protocol takes them: plain tokens of Telegram and Slack */
    private const CHAT = '/^(?:[a-z]{1,16}:)?[A-Za-z0-9_.-]{1,64}$/D';
    private const THREAD = '/^[A-Za-z0-9_.-]{1,64}$/D';
    /** what an author name drops: format characters and the marks of markup of Telegram and Slack */
    private const DROPPED = '/[\p{Cf}\x{FFFC}\x{E0000}-\x{E007F}*_~`<>|\[\]]/u';
    private const SPACES = '/[\p{Cc}\p{Z}\s]+/u';

    /** @var array<string, array{ack: ?string, at: int}> receipts by place, member and client id, the oldest first */
    private array $repeats = [];
    /** @var array<string, array{userId: string, name: string}> whose message goes now, by chat and text (or the name of a file) */
    private array $relaying = [];
    /** @var array<string, list<int>> times of the messages sent into a place, the oldest first */
    private array $sends = [];
    /** @var Closure(): int */
    private readonly Closure $clock;

    /**
     * @param Messenger $messenger the messengers of the server: the bot sends into a place through it
     * @param Closure(string, int): ?string $download a file of a messenger by its id, at most so many bytes
     * @param (Closure(): int)|null $clock seconds, for forgetting old client ids
     */
    public function __construct(
        private readonly PlaceFeedRepository $feed,
        private readonly Messenger $messenger,
        private readonly WebsocketMessenger $ws,
        private readonly MemberRepository $members,
        private readonly GroupRepository $groups,
        private readonly Closure $download,
        private readonly LoggerInterface $logger,
        /** the name the bot's messages carry */
        private readonly string $agentName = 'Mercurius',
        ?Closure $clock = null,
        private readonly ?FileShelf $shelf = null,
    ) {
        $this->clock = $clock ?? static fn(): int => time();
    }

    /**
     * A place of another messenger from its address in the protocol, `<messenger>:<chat>[#<thread>]`; null — not such an
     * address: a messenger other than Telegram and Slack (the messenger ws, an agent of the network), a private chat —
     * never a place of the app, whatever project its conversation works in —, or anything malformed.
     */
    public static function parse(string $chat): ?Place {
        try {
            $place = Place::parse($chat);
        } catch (\InvalidArgumentException) {
            return null;
        }
        if (!in_array($place->messenger, RelayedSender::MESSENGERS, true)
            || preg_match(self::CHAT, $place->chatId) !== 1 || ($place->threadId !== '' && preg_match(self::THREAD, $place->threadId) !== 1)
            || !PlaceKind::shared($place->chatId)) {
            return null;
        }
        return (string) $place === $chat ? $place : null;
    }

    /** The title of a place in the list of chats: the name of its group and the topic, else the chat id. */
    public function title(Place $place): string {
        $group = $this->groups->find($place->messenger, $place->chatId);
        $title = $group === null || $group->title === '' ? $place->chatId : $group->title;
        return $place->threadId === '' ? $title : $title . ' #' . $place->threadId;
    }

    /**
     * The page that ends with a message of the place; `prev` — the entry of that message when newer ones follow it.
     * No such message in the place — an empty page.
     *
     * spec: brief/client-app.md#окно-ленты
     *
     * @return array{items: list<array<string, mixed>>, next: ?int, prev: ?int}
     */
    public function pageAt(Place $place, string $messageId, int $limit): array {
        $entry = $this->feed->byMessage($place->messenger, $place->chatId, self::feedThread($place), $messageId);
        if ($entry === null) {
            return ['items' => [], 'next' => null, 'prev' => null];
        }
        $page = $this->page($place, $entry->id + 1, $limit);
        $newer = $this->feed->pageAfter($place->messenger, $place->chatId, self::feedThread($place), $entry->id, 1) !== [];
        return ['items' => $page['items'], 'next' => $page['next'], 'prev' => $newer ? $entry->id : null];
    }

    /**
     * A page of the feed of a place in the shape of the app history: the newest entries before the entry `$before`, oldest
     * first; `next` — the cursor of the older page, null when there is none. Bounded like a page of the app history.
     * With `$after` — the oldest entries newer than that entry; `prev` — the cursor of the newer page, null at the end.
     *
     * spec: brief/client-app.md#окно-ленты
     *
     * @return array{items: list<array<string, mixed>>, next: ?int, prev?: ?int}
     */
    public function page(Place $place, ?int $before, int $limit, ?int $after = null): array {
        $limit = max(1, min(AppHistory::PAGE_MAX, $limit));
        if ($after !== null) {
            $entries = $this->feed->pageAfter($place->messenger, $place->chatId, self::feedThread($place), $after, $limit + 1);
            $more = count($entries) > $limit;
            $members = [];
            $items = [];
            $bytes = 64;
            $newest = null;
            foreach (array_slice($entries, 0, $limit) as $entry) {
                $item = $this->item($entry, $members);
                $size = strlen((string) json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)) + 1;
                if ($items !== [] && $bytes + $size > AppHistory::PAGE_BYTES) {
                    $more = true;
                    break;
                }
                $items[] = $item;
                $bytes += $size;
                $newest = $entry->id;
            }
            return ['items' => $items, 'next' => $entries === [] ? null : $entries[0]->id, 'prev' => $more ? $newest : null];
        }
        $entries = $this->feed->page($place->messenger, $place->chatId, self::feedThread($place), null, null, $before, $limit + 1);
        $more = count($entries) > $limit;
        $entries = array_reverse(array_slice($entries, -$limit));
        $members = [];
        $items = [];
        $bytes = 64;
        $oldest = null;
        foreach ($entries as $entry) {
            $item = $this->item($entry, $members);
            $size = strlen((string) json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)) + 1;
            if ($items !== [] && $bytes + $size > AppHistory::PAGE_BYTES) {
                $more = true;
                break;
            }
            $items[] = $item;
            $bytes += $size;
            $oldest = $entry->id;
        }
        return ['items' => array_reverse($items), 'next' => $more ? $oldest : null];
    }

    /**
     * A change of the feed as a live event of its place, for the members on line who read it: `message` with the item of
     * the history, `edit` with the new text, `delete`. Chats of the messenger ws and of agents of the network are not
     * places of the app.
     */
    public function fed(string $type, PlaceFeedEntry $entry): void {
        $chat = (string) self::placeOf($entry);
        if (self::parse($chat) === null) {
            return;
        }
        $members = [];
        $frame = match ($type) {
            'message' => ['type' => 'message'] + $this->item($entry, $members),
            'edit' => ['type' => 'edit', 'id' => $entry->messageId, 'text' => $entry->text],
            'delete' => ['type' => 'delete', 'id' => $entry->messageId],
            default => null,
        };
        if ($frame === null) {
            return;
        }
        try {
            $this->ws->publish($chat, $frame);
        } catch (\Throwable $e) {
            $this->logger->warning('A change of a place was not told to the client app', ['messenger' => $entry->messenger, 'error' => $e->getMessage()]);
        }
    }

    /**
     * The member whose message the bot is sending into a chat right now; null — the bot's own words.
     *
     * @return array{userId: string, name: string}|null
     */
    public function relayed(string $chatId, string $what): ?array {
        return $this->relaying[$chatId . "\0" . $what] ?? null;
    }

    /** @var array<string, array{runs: int, since: string}> chats and places where the agent works now */
    private array $working = [];
    /** @var array<string, true> the places whose last news was a turn waiting for a card */
    private array $asking = [];

    /** @var (\Closure(string): ?string)|null */
    private ?\Closure $began = null;

    /**
     * When the run of a chat or a place began (ISO 8601): the agent tells of its work anew after a card or a restart.
     * Null of the closure — it begins now.
     *
     * @param \Closure(string): ?string $began
     */
    public function useBeginning(\Closure $began): void {
        $this->began = $began;
    }

    /** Since when the agent works in a chat of the app or a place; null — it does not. */
    public function workingSince(string $chat): ?string {
        return $this->working[$chat]['since'] ?? null;
    }

    /**
     * The agent began or ended its work in a place: a live event for the members who read it, whoever started the run and
     * from where. Steps and the answer being written are not told: a place shows what its messenger does.
     *
     * spec: brief/client-app.md#состояние-хода-в-месте
     */
    public function status(string $chatId, ?string $threadId, SessionStatus $status): void {
        $chat = RunLinks::chatOfSteps($chatId, $threadId);
        // asked before the count is read: another run of the place may tell its own meanwhile
        $began = $status === SessionStatus::Working && !isset($this->working[$chat]) && $this->began !== null ? ($this->began)($chat) : null;
        $before = $this->working[$chat] ?? null;
        // spec: brief/client-app.md#ход-ждёт-решения — the run goes on, so the count of them stays
        if ($status === SessionStatus::Waiting) {
            $this->asking[$chat] = true;
            $this->tell($chat, ['status' => SessionStatus::Waiting->value]);
            return;
        }
        $asked = isset($this->asking[$chat]);
        unset($this->asking[$chat]);
        // several runs may work in one place (the threads of a Slack channel are one): it works until the last of them ends
        $runs = max(0, ($before['runs'] ?? 0) + ($status === SessionStatus::Working ? 1 : -1));
        if ($runs === 0) {
            unset($this->working[$chat]);
        } else {
            $this->working[$chat] = ['runs' => $runs, 'since' => $before['since'] ?? $began ?? gmdate('c')];
        }
        if ($runs > 0 && $before !== null && !$asked) {
            return;
        }
        $since = $this->workingSince($chat);
        $this->tell($chat, $since === null ? ['status' => SessionStatus::Idle->value] : ['status' => SessionStatus::Working->value, 'since' => $since]);
    }

    /** @param array<string, string> $state */
    private function tell(string $chat, array $state): void {
        if (self::parse($chat) === null) {
            return;
        }
        try {
            $this->ws->publish($chat, ['type' => 'status'] + $state);
        } catch (\Throwable $e) {
            $this->logger->warning('The state of a run in a place was not told to the client app', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Whether a file of the place is on the shelf of big files.
     *
     * spec: brief/client-app.md#большие-файлы-чатов
     */
    public function shelved(Place $place, string $fileId): bool {
        if ($this->shelf === null || preg_match('/^([1-9][0-9]{0,17}):([0-9])$/D', $fileId, $m) !== 1 || !$this->shelf->has(FileShelf::FEED, $fileId)) {
            return false;
        }
        $entry = $this->feed->find((int) $m[1]);
        return $entry !== null && self::placeOf($entry)->equals($place);
    }

    /**
     * A file of an entry of a place, by the id the history gives it (`<entry>:<number>`): the copy the feed keeps, or the
     * file of a person from the messenger; null — not of this place, or the messenger cannot give it.
     *
     * @return array{name: string, mime: ?string, bytes: string}|null
     */
    public function file(Place $place, string $fileId): ?array {
        if (preg_match('/^([1-9][0-9]{0,17}):([0-9])$/D', $fileId, $m) !== 1) {
            return null;
        }
        $entry = $this->feed->find((int) $m[1]);
        if ($entry === null || !self::placeOf($entry)->equals($place)) {
            return null;
        }
        $file = $entry->files[(int) $m[2]] ?? null;
        if ($file === null) {
            return null;
        }
        // ref: src/App/Peer/PlaceFiles.php (bytes) — a copy of the bot's file, else the person's file from the messenger
        $bytes = $file['kept'] ? $this->feed->kept($entry->id, (int) $m[2]) : ($file['fileId'] === '' ? null : ($this->download)($file['fileId'], self::FILE_MAX));
        return $bytes === null ? null : ['name' => $file['name'], 'mime' => $file['mime'], 'bytes' => $bytes];
    }

    /**
     * The receipt a member already got for this client id in this place: null — none, '' — the message is being sent.
     *
     * spec: brief/client-app.md#досылка-и-квитанции — the key is the place, the member and the client's number
     */
    public function receipt(Place $place, int $memberId, string $clientId): ?string {
        $seen = $this->repeats[self::key($place, $memberId, $clientId)] ?? null;
        if ($seen === null || ($this->clock)() - $seen['at'] > WebsocketMessenger::REPEAT_TTL) {
            return null;
        }
        return $seen['ack'] ?? '';
    }

    /**
     * Sends a message of a member into a place from the bot under the author line, then its files — taken only once the
     * text went, so a refused message leaves them usable; the message the agent gets as the member's message of that
     * place. Whether the member may write there is the caller's check; the place takes PER_MINUTE messages a minute.
     *
     * @param Closure(): list<array{name: string, mime: ?string, bytes: string, big?: bool, id?: string, attachment?: \Mercurius\Messenger\Attachment}> $files `big` — on the
     *        shelf under `id`: it goes after the receipt, it may take minutes
     * @throws RpcError the messenger refused the message, or the place took enough this minute
     */
    public function submit(Member $m, Place $place, string $clientId, string $text, Closure $files): IncomingMessage {
        $this->bound($place);
        $key = self::key($place, $m->id, $clientId);
        $this->remember($key, null);
        $thread = $place->threadId === '' ? null : $place->threadId;
        $name = self::authorName($m);
        $words = sprintf(t('app.place.header'), $name) . self::unmarked($text);
        $this->relaying[$place->chatId . "\0" . $words] = ['userId' => RelayedSender::of($m->id), 'name' => $name];
        try {
            $sent = $this->messenger->send(new OutgoingMessage($place->chatId, $words, threadId: $thread));
        } catch (\Throwable $e) {
            $sent = \Mercurius\Messenger\SendResult::failed(\Mercurius\Messenger\SendErrorKind::Unknown, $e->getMessage());
        } finally {
            unset($this->relaying[$place->chatId . "\0" . $words]);
        }
        if (!$sent->success || $sent->messageId === null) {
            unset($this->repeats[$key]);
            $this->logger->notice('A message of the client app was not delivered to a place', ['member' => $m->id, 'messenger' => $place->messenger, 'error' => $sent->error]);
            throw new RpcError(mb_substr($sent->error ?? 'the messenger refused it', 0, 500), self::REFUSED);
        }
        $attachments = [];
        foreach ($files() as $file) {
            // the agent reads the upload itself: not every messenger gives back what the bot sent
            if (isset($file['attachment'])) {
                $attachments[] = $file['attachment'];
            }
            if (($file['big'] ?? false) && isset($file['id'])) {
                $this->sendBig($m, $place, $file['id'], $file['name'], $name);
                continue;
            }
            $this->relaying[$place->chatId . "\0" . $file['name']] = ['userId' => RelayedSender::of($m->id), 'name' => $name];
            try {
                $attached = $this->messenger->sendFile($place->chatId, $file['name'], $file['bytes'], null, $thread);
            } finally {
                unset($this->relaying[$place->chatId . "\0" . $file['name']]);
            }
            if (!$attached->success) {
                $this->logger->notice('A file of the client app was not delivered to a place', ['member' => $m->id, 'messenger' => $place->messenger, 'error' => $attached->error]);
            }
        }
        $this->remember($key, $sent->messageId);
        $group = $this->groups->find($place->messenger, $place->chatId);
        // a root message of a Slack channel opens its own thread, as the adapter makes it
        $slackRoot = $thread === null && $place->messenger === 'slack';
        return new IncomingMessage(
            $place->messenger,
            $place->chatId,
            RelayedSender::of($m->id),
            null,
            $name,
            $text,
            $sent->messageId,
            null,
            false,
            new DateTimeImmutable(),
            'app:' . $sent->messageId . ':' . bin2hex(random_bytes(4)),
            $slackRoot ? $sent->messageId : $thread,
            attachments: $attachments,
            chatKind: ChatType::Group,
            chatTitle: $group?->title,
            isForum: $group !== null && $group->forum,
            threadIsConversation: $thread !== null || $slackRoot,
        );
    }

    /**
     * A big upload goes from the disk into the place while the member works on: its receipt is the message's.
     *
     * spec: brief/client-app.md#большие-файлы-чатов
     */
    private function sendBig(Member $m, Place $place, string $id, string $fileName, string $name): void {
        async(function () use ($m, $place, $id, $fileName, $name): void {
            $shelf = $this->shelf;
            $file = $shelf?->find(FileShelf::UPLOAD, $id);
            if ($shelf === null || $file === null || !$this->messenger instanceof FileUploads) {
                return;
            }
            $key = $place->chatId . "\0" . $fileName;
            $this->relaying[$key] = ['userId' => RelayedSender::of($m->id), 'name' => $name];
            try {
                $sent = $this->messenger->sendMediaFrom($place->chatId, MediaKind::Document, $fileName, $file['path'], null, $place->threadId === '' ? null : $place->threadId);
                if (!$sent->success) {
                    $this->logger->notice('A file of the client app was not delivered to a place', ['member' => $m->id, 'messenger' => $place->messenger, 'error' => $sent->error]);
                }
            } catch (\Throwable $e) {
                $this->logger->warning('A file of the client app was not delivered to a place', ['member' => $m->id, 'messenger' => $place->messenger, 'error' => $e->getMessage()]);
            } finally {
                // the upload stays for the agent, which reads it at its own pace; the shelf drops old uploads itself
                unset($this->relaying[$key]);
            }
        })->ignore();
    }

    /** The largest file the messenger of the place takes from the bot. */
    public function uploadLimit(Place $place): int {
        return MessengerLimits::of($this->messenger, $place->chatId)->uploadLimitBytes;
    }

    /**
     * Brings a file of the place too big for the memory from its messenger onto the shelf; false — it is small, gone, or
     * the messenger does not give it.
     *
     * spec: brief/client-app.md#большие-файлы-чатов
     */
    public function bring(Place $place, string $fileId): bool {
        $shelf = $this->shelf;
        if ($shelf === null || !$this->messenger instanceof FileDownloads || preg_match('/^([1-9][0-9]{0,17}):([0-9])$/D', $fileId, $m) !== 1) {
            return false;
        }
        $entry = $this->feed->find((int) $m[1]);
        $file = $entry !== null && self::placeOf($entry)->equals($place) ? $entry->files[(int) $m[2]] ?? null : null;
        $size = $file['size'] ?? 0;
        if ($file === null || $file['kept'] || $file['fileId'] === '' || $size <= PlaceFeed::FILE_MAX
            || $size > MessengerLimits::of($this->messenger, $place->chatId)->downloadLimitBytes) {
            return false;
        }
        $part = $shelf->begin($size);
        if ($part === null) {
            return false;
        }
        if (!$this->messenger->downloadTo($file['fileId'], $part, $size)) {
            $shelf->abandon($part);
            return false;
        }
        return $shelf->adopt($part, FileShelf::FEED, $fileId, $file['name']);
    }

    /**
     * A line of the text that starts with the mark of the author line gets a dot before the mark: only the line the bot
     * puts first names the author.
     */
    public static function unmarked(string $text): string {
        return preg_replace('/^([^\S\n]*)' . self::MARK . '/mu', '$1·' . self::MARK, $text) ?? $text;
    }

    /**
     * Counts a message into a place; past PER_MINUTE in a minute from all members — `-32005 too often`.
     *
     * @throws RpcError
     */
    private function bound(Place $place): void {
        $key = (string) $place;
        $now = ($this->clock)();
        $recent = array_values(array_filter($this->sends[$key] ?? [], static fn(int $at): bool => $now - $at < 60));
        if (count($recent) >= self::PER_MINUTE) {
            $this->sends[$key] = $recent;
            $this->logger->notice('A place took enough messages of the client app this minute', ['messenger' => $place->messenger]);
            throw new RpcError('too often', RpcError::BUSY);
        }
        unset($this->sends[$key]);
        $recent[] = $now;
        $this->sends[$key] = $recent;
        if (count($this->sends) > self::PLACES_COUNTED) {
            unset($this->sends[array_key_first($this->sends)]);
        }
    }

    /**
     * The name of a member in the author line: one line of at most NAME_MAX characters, without control or format
     * characters and without the marks of markup, so it can neither fake another line nor format the message.
     */
    public static function authorName(Member $m): string {
        $name = preg_replace(self::DROPPED, '', $m->displayName ?? '');
        $name = $name === null ? '' : (preg_replace(self::SPACES, ' ', $name) ?? '');
        $name = trim(mb_substr(trim($name), 0, self::NAME_MAX));
        return $name === '' ? '#' . $m->id : $name;
    }

    /**
     * @param array<string, ?int> $members members already looked up by the id of the messenger
     * @return array<string, mixed>
     */
    private function item(PlaceFeedEntry $entry, array &$members): array {
        $member = null;
        // the bot sent the words of a member: only this server writes such a sender, never the text of the message
        $relayed = $entry->author === PlaceFeedEntry::BOT && RelayedSender::wsAccount($entry->messenger, $entry->userId) !== null;
        $person = $relayed || $entry->author === PlaceFeedEntry::PERSON;
        if ($person && $entry->userId !== '') {
            if (!array_key_exists($entry->userId, $members)) {
                $found = $this->members->findByMessengerAccount($entry->messenger, $entry->userId);
                $members[$entry->userId] = $found !== null && $found->status === MemberStatus::Active ? $found->id : null;
            }
            $member = $members[$entry->userId];
        }
        $files = [];
        foreach ($entry->files as $no => $file) {
            // spec: brief/client-app.md#видео-в-чате — a file nobody can give any more is named without an id
            $files[] = ['name' => $file['name'], 'mime' => $file['mime'], 'size' => max(0, $file['size'] ?? 0), 'file' => $file['kept'] || $file['fileId'] !== '' || $this->shelf?->has(FileShelf::FEED, $entry->id . ':' . $no) === true ? $entry->id . ':' . $no : null];
        }
        return [
            'id' => $entry->messageId,
            'entry' => $entry->id,
            // spec: brief/client-app.md#окно-ленты — the number the cursors of a page are made of
            'row' => $entry->id,
            'author' => $person ? AppMessage::PERSON : AppMessage::BOT,
            'member' => $member,
            'name' => $person ? $entry->name : $this->agentName,
            'text' => $relayed ? (preg_replace(self::HEADER, '', $entry->text) ?? $entry->text) : $entry->text,
            'replyTo' => $entry->replyTo,
            'buttons' => [],
            'files' => $files,
            'at' => $entry->at->format(DateTimeInterface::ATOM),
            'editedAt' => null,
        ];
    }

    /**
     * The place an entry of the feed belongs to: its thread when threads of its chat are places of their own (a forum
     * topic), else the chat — a thread of a Slack channel or a reply chain is the channel.
     *
     * spec: brief/channels.md#slack-каналы-и-треды — a project is bound to a channel of Slack as a whole
     */
    private static function placeOf(PlaceFeedEntry $entry): Place {
        return new Place($entry->messenger, $entry->chatId, PlaceKind::placeThread($entry->chatId, $entry->threadId));
    }

    /** The thread of the feed a place reads: its own, or every thread of a chat whose threads are not places. */
    public static function feedThread(Place $place): string {
        if ($place->threadId !== '' || PlaceKind::placeThread($place->chatId, '1') !== '') {
            return $place->threadId;
        }
        return '*';
    }

    private static function key(Place $place, int $memberId, string $clientId): string {
        return (string) $place . "\0" . $memberId . "\0" . $clientId;
    }

    /** Remembers a receipt (null — being sent); entries older than a day and those over the limit are forgotten. */
    private function remember(string $key, ?string $ack): void {
        $now = ($this->clock)();
        while (($old = array_key_first($this->repeats)) !== null && $now - $this->repeats[$old]['at'] > WebsocketMessenger::REPEAT_TTL) {
            unset($this->repeats[$old]);
        }
        unset($this->repeats[$key]);
        $this->repeats[$key] = ['ack' => $ack, 'at' => $now];
        if (count($this->repeats) > WebsocketMessenger::REPEATS_MAX) {
            unset($this->repeats[array_key_first($this->repeats)]);
        }
    }
}
