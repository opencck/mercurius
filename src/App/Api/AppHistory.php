<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use DateTimeImmutable;
use DateTimeInterface;
use Mercurius\Messenger\IncomingMessage;
use OpenCCK\Domain\Messenger\AppChat;
use OpenCCK\Domain\Messenger\AppMessage;
use OpenCCK\Domain\Repository\AppChatRepository;
use OpenCCK\Domain\Repository\AppMessageRepository;

/**
 * The history of the chats of the messenger ws for the client app. The bot side comes from the recorder of the
 * adapter — every chat event once: a message, an edit, a deletion, a file and the end of a stream, which became the
 * bot's message; the rest of a stream and the states are live only. The member side comes from the messages the
 * protocol accepted. The text is kept whole up to a message of the channel; of a file only its name, type, size and the id
 * a client downloads it by (spec: brief/client-app.md#файлы-клиентского-приложения).
 * A message of an app chat moves the chat up the list of chats.
 *
 * spec: brief/client-app.md#устройство-протокола
 * ref: references/hermes-agent/tui_gateway/contracts/canonical_stored_reads.py@e96221f:L15-L81 (session.transcript)
 *      — a page of a stored conversation by a cursor, the newest page first and each next one older, rows oldest first
 *      within a page; here the cursor is the number of the row, and the steps come with the messages they stand above
 */
final class AppHistory {
    /** the largest page */
    public const PAGE_MAX = 100;
    /**
     * bytes of one page as JSON: it travels in one text of the device protocol (1 MiB) with the envelope around it
     */
    public const PAGE_BYTES = \Mercurius\Device\LinkParams::MAX_TEXT - 8192;
    /** rows and buttons of a row kept from a frame: a frame of the bot, still bounded */
    private const BUTTON_ROWS = 20;
    private const BUTTONS_IN_ROW = 20;
    private const BUTTON_TEXT = 256;
    private const BUTTON_DATA = 256;
    /** the longest text of what a voice said, in characters: as the messenger ws sends it */
    private const TRANSCRIPT_MAX = \Mercurius\Messenger\Websocket\WebsocketMessenger::TRANSCRIPT_MAX;

    public function __construct(
        private readonly AppMessageRepository $messages,
        /** the name the bot's messages carry */
        private readonly string $agentName,
        /** the app chats, to keep the time of their last message; null — not kept */
        private readonly ?AppChatRepository $chats = null,
        /** where a failure of the store is told: the history must not break delivery or the queue of a message */
        private readonly ?\Psr\Log\LoggerInterface $logger = null,
    ) {}

    private ?AppSteps $steps = null;

    /** @var (\Closure(string): list<string>)|null */
    private ?\Closure $waiting = null;

    /**
     * Which messages of a chat wait for the model: they stand under the work, so no step stands above them.
     *
     * spec: brief/client-app.md#порядок-ленты
     *
     * @param \Closure(string): list<string> $waiting
     */
    public function useWaiting(\Closure $waiting): void {
        $this->waiting = $waiting;
    }

    /**
     * The model has got messages sent while it worked: they move under all it has done by now, in this order.
     *
     * spec: brief/client-app.md#порядок-ленты
     *
     * @param list<string> $messageIds
     */
    public function taken(string $chatId, array $messageIds): void {
        foreach ($messageIds as $id) {
            $this->messages->toEnd($chatId, $id);
        }
    }

    /** spec: brief/client-app.md#подробности-шага — the steps come with the message they stand above */
    public function useSteps(AppSteps $steps): void {
        $this->steps = $steps;
    }

    /** @param \Closure(AppSteps): void $do the history goes on when the steps cannot be reached */
    private function withSteps(string $chatId, \Closure $do): void {
        if ($this->steps !== null) {
            try {
                $do($this->steps);
            } catch (\Throwable $e) {
                $this->logger?->error('Steps of the app history not kept', ['chat' => $chatId, 'error' => $e::class]);
            }
        }
    }

    /** A message of a member the protocol accepted. */
    public function heard(IncomingMessage $message): void {
        $files = [];
        foreach (array_slice($message->attachments, 0, AppMessage::FILES_MAX) as $file) {
            $kept = ['name' => self::name($file->fileName), 'mime' => $file->mimeType === null ? null : mb_substr($file->mimeType, 0, 128), 'size' => max(0, $file->size ?? 0), 'file' => $file->fileId, 'kind' => $file->kind->value];
            if ($file->duration !== null) {
                $kept['duration'] = $file->duration;
            }
            if ($file->kind === \Mercurius\Messenger\AttachmentKind::Voice) {
                // spec: brief/client-app.md#голос-в-клиентском-приложении — what it said comes later (transcript)
                $kept['transcript'] = null;
            }
            $files[] = $kept;
        }
        $member = preg_match('/^p([1-9][0-9]{0,17})$/D', $message->userId, $m) === 1 ? (int) $m[1] : null;
        $this->add(new AppMessage(
            0,
            $message->chatId,
            $message->messageId,
            AppMessage::PERSON,
            $member,
            self::name($message->displayName ?? $message->userName ?? $message->userId),
            self::text($message->text),
            $message->replyToMessageId,
            [],
            $files,
            new DateTimeImmutable(),
            quote: $message->quote,
        ));
    }

    /**
     * A chat event of the adapter, as the recorder passes it.
     *
     * @param array<string, mixed> $frame
     */
    public function sent(string $chatId, array $frame): void {
        $id = self::str($frame, 'id');
        switch ($frame['type'] ?? null) {
            case 'message':
                // a member's message the adapter published is kept by heard(), with its member
                if ($id !== null && !array_key_exists('from', $frame)) {
                    $this->bot($chatId, $id, self::str($frame, 'text') ?? '', self::str($frame, 'reply_to'), self::buttons($frame['buttons'] ?? null), []);
                }
                return;
            case 'file':
                if ($id !== null) {
                    $kind = self::str($frame, 'kind');
                    /** @var mixed $size */
                    $size = $frame['size'] ?? null;
                    $this->bot($chatId, $id, self::str($frame, 'caption') ?? '', null, [], [[
                        'name' => self::name(self::str($frame, 'name') ?? 'file'),
                        'mime' => null,
                        'size' => is_int($size) ? max(0, $size) : self::decodedSize(self::str($frame, 'content_base64') ?? ''),
                        // the client asks files.get by it
                        'file' => $id,
                        // spec: brief/client-app.md#голос-в-клиентском-приложении — a voice of the agent shows as a voice
                        'kind' => $kind !== null && in_array($kind, AppMessage::KINDS, true) ? $kind : 'document',
                    ]]);
                }
                return;
            case 'transcript':
                // spec: brief/client-app.md#голос-в-клиентском-приложении — what a voice of a member's message said
                $message = self::str($frame, 'message');
                $file = self::str($frame, 'file');
                $text = self::str($frame, 'text');
                if ($message !== null && $file !== null && $text !== null) {
                    try {
                        $this->messages->transcribed($chatId, $message, $file, mb_substr($text, 0, self::TRANSCRIPT_MAX));
                    } catch (\Throwable $e) {
                        $this->logger?->error('App history not kept', ['chat' => $chatId, 'message' => $message, 'error' => $e->getMessage()]);
                    }
                }
                return;
            case 'stream.stop':
                // a stream that did not become a message (its answer comes as messages) leaves nothing
                $message = self::str($frame, 'message');
                $text = self::str($frame, 'text') ?? '';
                if ($message !== null && $text !== '') {
                    $this->bot($chatId, $message, $text, null, [], []);
                }
                return;
            case 'edit':
                if ($id !== null) {
                    $this->edited($chatId, $id, self::str($frame, 'text') ?? '', self::buttons($frame['buttons'] ?? null));
                }
                return;
            case 'delete':
                if ($id !== null) {
                    $this->deleted($chatId, $id);
                }
                return;
        }
    }

    /** @param list<list<array{text: string, data: string}>> $buttons */
    public function edited(string $chatId, string $messageId, string $text, array $buttons = []): void {
        try {
            $this->messages->edit($chatId, $messageId, self::text($text), $buttons, new DateTimeImmutable());
        } catch (\Throwable $e) {
            $this->logger?->error('App history not kept', ['chat' => $chatId, 'message' => $messageId, 'error' => $e->getMessage()]);
        }
    }

    public function deleted(string $chatId, string $messageId): void {
        try {
            $message = $this->messages->message($chatId, $messageId);
            if ($message?->author === AppMessage::BOT) {
                // what led to an answer goes with it; the steps above a message of a person are not about it and stay
                $after = $this->messages->rowBefore($chatId, $message->id, $this->waitingIn($chatId));
                $this->withSteps($chatId, static fn(AppSteps $s) => $s->forgetBetween($chatId, $after, $message->id));
            }
            $this->messages->delete($chatId, $messageId);
        } catch (\Throwable $e) {
            $this->logger?->error('App history not kept', ['chat' => $chatId, 'message' => $messageId, 'error' => $e->getMessage()]);
        }
    }

    /** A message of the member in the chat; null — there is none, or someone else wrote it. */
    public function writtenBy(string $chatId, string $messageId, int $memberId): ?AppMessage {
        $message = $this->messages->message($chatId, $messageId);
        return $message !== null && $message->author === AppMessage::PERSON && $message->memberId === $memberId ? $message : null;
    }

    /** The chat is deleted: its history goes with it. */
    public function forget(string $chatId): void {
        $this->messages->forget($chatId);
        $this->withSteps($chatId, static fn(AppSteps $s) => $s->forget($chatId));
    }

    /**
     * The page that ends with a message of the chat, oldest first; `prev` — the row of that message when newer ones
     * follow it, null when it is the last. No such message in the chat — an empty page.
     *
     * spec: brief/client-app.md#окно-ленты
     *
     * @return array{items: list<array<string, mixed>>, next: ?int, prev: ?int, tail?: list<array<string, mixed>>}
     */
    public function pageAt(string $chatId, string $messageId, int $limit): array {
        $message = $this->messages->message($chatId, $messageId);
        if ($message === null) {
            return ['items' => [], 'next' => null, 'prev' => null];
        }
        $page = $this->page($chatId, $message->id + 1, $limit);
        $last = $this->messages->pageAfter($chatId, $message->id, 1) === [];
        return ['items' => $page['items'], 'next' => $page['next'], 'prev' => $last ? null : $message->id] + ($last ? $this->tail($chatId, $this->waitingIn($chatId))[0] : []);
    }

    /**
     * A page of the history: the newest messages older than the row `$before`, oldest first; `next` — the cursor of
     * the page before it, null when there is none. With `$after` — the oldest messages newer than that row instead;
     * `prev` — the cursor of the page after it, null when the page reaches the end. `steps` of a message — what the agent
     * did before it; `tail` of a page that reaches the end — what it did after the last message.
     *
     * spec: brief/client-app.md#окно-ленты
     *
     * @return array{items: list<array{id: string, row: int, author: string, member: ?int, name: string, text: string, replyTo: ?string, buttons: list<list<array{text: string, data: string}>>, files: list<array{name: string, mime: ?string, size: int, file: ?string, kind: string, duration?: int, transcript?: ?string}>, at: string, editedAt: ?string, quote?: string, steps?: list<array<string, mixed>>, turn?: array{began: string, ended: string}}>, next: ?int, prev?: ?int, tail?: list<array<string, mixed>>}
     */
    public function page(string $chatId, ?int $before, int $limit, ?int $after = null): array {
        $limit = max(1, min(self::PAGE_MAX, $limit));
        // a newer page is read oldest first: what does not fit is the newest of it
        $rows = $after !== null ? $this->messages->pageAfter($chatId, $after, $limit + 1) : $this->messages->page($chatId, $before, $limit + 1);
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $waiting = $this->waitingIn($chatId);
        [$tail, $bytes] = $before === null && ($after === null || !$more) ? $this->tail($chatId, $waiting) : [[], 0];
        $steps = $this->above($chatId, $after !== null ? $rows : array_reverse($rows), $waiting);
        // spec: brief/channels.md#сводка-хода — how long the work above an answer went and when it ended
        $turns = $this->steps?->turns($steps) ?? [];
        // in the order read while the page fits one text of the protocol; then oldest first for the client
        $items = [];
        $bytes += 64;
        $kept = 0;
        foreach ($rows as $m) {
            $item = [
                'id' => $m->messageId,
                'row' => $m->id,
                'author' => $m->author,
                'member' => $m->memberId,
                'name' => $m->name,
                'text' => $m->text,
                'replyTo' => $m->replyTo,
                'buttons' => $m->buttons,
                'files' => $m->files,
                'at' => $m->at->format(DateTimeInterface::ATOM),
                'editedAt' => $m->editedAt?->format(DateTimeInterface::ATOM),
            ];
            if ($m->quote !== null) {
                $item['quote'] = $m->quote;
            }
            if (isset($steps[$m->id])) {
                $item['steps'] = $steps[$m->id];
                if (isset($turns[$m->id])) {
                    $item['turn'] = $turns[$m->id];
                }
            }
            $size = strlen((string) json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)) + 1;
            if ($items !== [] && $bytes + $size > self::PAGE_BYTES) {
                $more = true;
                break;
            }
            $items[] = $item;
            $bytes += $size;
            $kept++;
        }
        if ($after !== null) {
            return ['items' => $items, 'next' => $kept === 0 ? null : $rows[0]->id, 'prev' => $more && $kept > 0 ? $rows[$kept - 1]->id : null] + ($more ? [] : $tail);
        }
        $oldest = $kept === 0 ? null : $rows[$kept - 1];
        return ['items' => array_reverse($items), 'next' => $more && $oldest !== null ? $oldest->id : null] + $tail;
    }

    /** @return list<string> */
    private function waitingIn(string $chatId): array {
        return $this->waiting === null ? [] : ($this->waiting)($chatId);
    }

    /**
     * @param list<AppMessage> $rows oldest first
     * @param list<string> $waiting
     * @return array<int, list<array<string, mixed>>> row => the steps above it
     */
    private function above(string $chatId, array $rows, array $waiting): array {
        $settled = array_values(array_filter($rows, static fn(AppMessage $m): bool => !in_array($m->messageId, $waiting, true)));
        if ($this->steps === null || $settled === []) {
            return [];
        }
        return $this->steps->above($chatId, $this->messages->rowBefore($chatId, $settled[0]->id, $waiting), array_map(static fn(AppMessage $m): int => $m->id, $settled), intdiv(self::PAGE_BYTES, 4));
    }

    /**
     * @param list<string> $waiting
     * @return array{array{tail?: list<array<string, mixed>>}, int} the field of a page and its bytes
     */
    private function tail(string $chatId, array $waiting): array {
        if ($this->steps === null) {
            return [[], 0];
        }
        [$tail, $bytes] = $this->steps->tail($chatId, $this->messages->rowBefore($chatId, null, $waiting), intdiv(self::PAGE_BYTES, 2));
        return [['tail' => $tail], $bytes];
    }

    /**
     * Whether the quote of a reply is a piece of the message replied to, as the member saw it: the client selects in the
     * drawn Markdown, the history keeps the source, so both are compared without the marks of Markdown and with the
     * spaces made one. A quote that is not there is no quote: it would put words into the mouth of another.
     *
     * spec: brief/client-app.md#вид-чат — ответ с цитатой
     */
    public function quotes(string $chatId, string $messageId, string $quote): bool {
        $text = $this->messages->message($chatId, $messageId)?->text;
        $piece = self::plain($quote);
        return $text !== null && $piece !== '' && str_contains(self::plain($text), $piece);
    }

    /** The text without the marks of Markdown (emphasis, code, headings, quotes, lists, tables), the spaces one. */
    private static function plain(string $text): string {
        $text = (string) preg_replace('/^\s*(?:[-*+]|\d+[.)])\s+/mu', '', $text);
        $text = str_replace(['*', '_', '~', '`', '#', '>', '|'], ' ', $text);
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * @param list<list<array{text: string, data: string}>> $buttons
     * @param list<array{name: string, mime: ?string, size: int, file: ?string, kind: string, duration?: int, transcript?: ?string}> $files
     */
    private function bot(string $chatId, string $messageId, string $text, ?string $replyTo, array $buttons, array $files): void {
        $this->add(new AppMessage(0, $chatId, $messageId, AppMessage::BOT, null, self::name($this->agentName), self::text($text), $replyTo, $buttons, $files, new DateTimeImmutable()));
    }

    private function add(AppMessage $message): void {
        try {
            $this->messages->add($message);
            $chat = AppChat::idOf($message->chatId);
            if ($chat !== null) {
                $this->chats?->touch($chat, $message->at);
            }
        } catch (\Throwable $e) {
            $this->logger?->error('App history not kept', ['chat' => $message->chatId, 'message' => $message->messageId, 'error' => $e->getMessage()]);
        }
    }

    private static function text(string $text): string {
        return mb_substr($text, 0, AppMessage::TEXT_MAX);
    }

    private static function name(string $name): string {
        return mb_substr($name, 0, AppMessage::NAME_MAX);
    }

    /** The size of the bytes a base64 text holds, without decoding it. */
    private static function decodedSize(string $base64): int {
        $length = strlen($base64);
        $padding = $length > 0 && $base64[$length - 1] === '=' ? ($length > 1 && $base64[$length - 2] === '=' ? 2 : 1) : 0;
        return max(0, intdiv($length, 4) * 3 - $padding);
    }

    /** @return list<list<array{text: string, data: string}>> */
    private static function buttons(mixed $rows): array {
        if (!is_array($rows)) {
            return [];
        }
        $out = [];
        foreach (array_slice(array_values($rows), 0, self::BUTTON_ROWS) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $kept = [];
            /** @var mixed $button */
            foreach (array_slice(array_values($row), 0, self::BUTTONS_IN_ROW) as $button) {
                /** @var mixed $text */
                $text = is_array($button) ? ($button['text'] ?? null) : null;
                /** @var mixed $data */
                $data = is_array($button) ? ($button['data'] ?? null) : null;
                if (is_string($text) && is_string($data)) {
                    $kept[] = ['text' => mb_substr($text, 0, self::BUTTON_TEXT), 'data' => substr($data, 0, self::BUTTON_DATA)];
                }
            }
            if ($kept !== []) {
                $out[] = $kept;
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $frame */
    private static function str(array $frame, string $key): ?string {
        return isset($frame[$key]) && is_string($frame[$key]) ? $frame[$key] : null;
    }
}
