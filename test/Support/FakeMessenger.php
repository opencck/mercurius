<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use Mercurius\Messenger\Capabilities;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\OutgoingMessage;
use Mercurius\Messenger\ParseMode;
use Mercurius\Messenger\SendResult;

final class FakeMessenger implements Messenger, \Mercurius\Messenger\ForumMessenger, \Mercurius\Messenger\PollMessenger, \Mercurius\Messenger\ContactMessenger, \Mercurius\Messenger\LocationMessenger, \Mercurius\Messenger\RightsMessenger, \Mercurius\Messenger\FileUploads, \Mercurius\Messenger\FileDownloads, \Mercurius\Messenger\AnswerStreamMessenger, \Mercurius\Messenger\SessionStatusMessenger {
    /** @var list<array{string, string, string}> [action, chatId or messageId, text] */
    public array $log = [];
    /** @var list<array{string, string, ParseMode}> [action, text, parse mode] */
    public array $modes = [];
    private int $nextId = 100;

    /** @param positive-int $maxLength */
    public function __construct(private readonly int $maxLength = 4096, private readonly bool $sendFails = false, private readonly bool $canEdit = true) {}

    public function name(): string {
        return 'telegram';
    }

    /** seconds every send waits, to imitate Telegram rate limits */
    public float $sendDelay = 0.0;
    /** @var list<SendResult> results the next edits return before the default success */
    public array $editResults = [];
    public bool $sendFileFails = false;
    /** @var list<SendResult> results the next sends return before the default success */
    public array $sendResults = [];
    /** @var array<array-key, list<list<\Mercurius\Messenger\Button>>> buttons each message got last, by message id */
    public array $buttons = [];
    /** @var list<array{string, ?string, bool}> answered callbacks: id, text, alert */
    public array $answers = [];
    /** @var list<array{string, string, string}> sent files: chat, name, content */
    public array $files = [];
    /** @var list<?string> the topic of every file sent */
    public array $fileThreads = [];

    /** @var list<?string> the forum topic of every sent message */
    public array $threads = [];
    /** @var list<bool> whether the link preview was off, for every sent message */
    public array $previewsOff = [];
    /** @var array<string, string> incoming files by their id */
    public array $downloads = [];

    public function download(string $fileId, int $maxBytes): ?string {
        $bytes = $this->downloads[$fileId] ?? null;
        return $bytes === null || strlen($bytes) > $maxBytes ? null : $bytes;
    }

    public function send(OutgoingMessage $message): SendResult {
        $this->threads[] = $message->threadId;
        $this->previewsOff[] = $message->disableLinkPreview;
        if ($this->sendDelay > 0) {
            \Amp\delay($this->sendDelay);
        }
        $id = (string) $this->nextId++;
        $this->buttons[$id] = $message->buttons;
        $scripted = array_shift($this->sendResults);
        if ($scripted !== null && !$scripted->success) {
            $this->log[] = ['send-failed', $message->chatId, $message->text];
            return $scripted;
        }
        $this->log[] = ['send', $message->chatId, $message->text];
        $this->modes[] = ['send', $message->text, $message->parseMode];
        return $this->sendFails
            ? SendResult::failed(\Mercurius\Messenger\SendErrorKind::Transient, 'down')
            : SendResult::ok($id);
    }

    public function edit(string $chatId, string $messageId, string $text, ParseMode $parseMode = ParseMode::Plain, array $buttons = []): SendResult {
        $scripted = array_shift($this->editResults);
        if ($scripted !== null && !$scripted->success) {
            $this->log[] = ['edit-failed', $messageId, $text];
            return $scripted;
        }
        $this->log[] = ['edit', $messageId, $text];
        $this->modes[] = ['edit', $text, $parseMode];
        $this->buttons[$messageId] = $buttons;
        return SendResult::ok($messageId);
    }

    /** a native stream and the status of a session, as Slack has them; off by default */
    public bool $streaming = false;
    /** whether the final text fits the stream */
    public bool $streamFits = true;
    /** @var list<list<string|null>> what the stream and the status got */
    public array $stream = [];

    public function startStream(string $chatId, ?string $threadId, string $text): ?string {
        if (!$this->streaming || $threadId === null) {
            return null;
        }
        $this->stream[] = ['start', $chatId, $threadId, $text];
        return 's1';
    }

    public function appendStream(string $chatId, string $streamId, string $delta): bool {
        $this->stream[] = ['append', $delta];
        return true;
    }

    public function streamStep(string $chatId, string $streamId, string $stepId, string $title, \Mercurius\Messenger\StepState $state): bool {
        $this->stream[] = ['step', $stepId, $title, $state->value];
        return true;
    }

    public function stopStream(string $chatId, string $streamId, ?string $finalText = null, ?string $feedback = null): bool {
        $this->stream[] = ['stop', $finalText, $feedback];
        return $this->streamFits;
    }

    /** @var list<string> every state told, whatever the messenger shows */
    public array $statuses = [];

    public function setStatus(string $chatId, ?string $threadId, \Mercurius\Messenger\SessionStatus $status): bool {
        $this->statuses[] = $status->value;
        if (!$this->streaming || $threadId === null) {
            return false;
        }
        $this->stream[] = ['status', $status->value];
        return true;
    }

    public function typing(string $chatId): void {
        $this->log[] = ['typing', $chatId, ''];
    }

    /** capabilities a test sets; null — the ones from the constructor */
    public ?Capabilities $caps = null;

    public function capabilities(): Capabilities {
        return $this->caps ?? new Capabilities($this->canEdit, $this->maxLength, true);
    }

    /** Whether the link preview was off for the first sent message that contains $needle. */
    public function previewOff(string $needle): ?bool {
        $sends = array_values(array_filter($this->log, static fn(array $entry): bool => $entry[0] === 'send' || $entry[0] === 'send-failed'));
        foreach ($sends as $i => $entry) {
            if (str_contains($entry[2], $needle)) {
                return $this->previewsOff[$i] ?? null;
            }
        }
        return null;
    }

    /** @return list<string> texts of the given action */
    public function texts(string $action): array {
        return array_values(array_map(
            static fn(array $entry): string => $entry[2],
            array_filter($this->log, static fn(array $entry): bool => $entry[0] === $action),
        ));
    }

    /** @var list<array{string, string}> deleted messages: chat, message */
    public array $deleted = [];
    public bool $deleteFails = false;

    /** @var list<string> */
    public array $left = [];

    /** @var list<array{string, string, string, string}> topic changes: action, chat, thread, name */
    public array $topics = [];
    /** createTopic answers null: the chat is not a forum or the bot may not manage topics */
    public bool $topicsFail = false;
    private int $nextTopic = 500;

    public function createTopic(string $chatId, string $name): ?string {
        if ($this->topicsFail) {
            return null;
        }
        $thread = (string) $this->nextTopic++;
        $this->topics[] = ['create', $chatId, $thread, $name];
        return $thread;
    }

    public function editTopic(string $chatId, string $threadId, string $name): bool {
        $this->topics[] = ['edit', $chatId, $threadId, $name];
        return !$this->topicsFail;
    }

    public function closeTopic(string $chatId, string $threadId): bool {
        $this->topics[] = ['close', $chatId, $threadId, ''];
        return !$this->topicsFail;
    }

    public function reopenTopic(string $chatId, string $threadId): bool {
        $this->topics[] = ['reopen', $chatId, $threadId, ''];
        return !$this->topicsFail;
    }

    public function deleteTopic(string $chatId, string $threadId): bool {
        $this->topics[] = ['delete', $chatId, $threadId, ''];
        return !$this->topicsFail;
    }

    /** what rights() answers; null — they could not be learned */
    public ?\Mercurius\Messenger\BotRights $rights = null;

    public function rights(string $chatId): ?\Mercurius\Messenger\BotRights {
        return $this->rights;
    }

    public function leave(string $chatId): bool {
        $this->left[] = $chatId;
        return true;
    }

    public function delete(string $chatId, string $messageId): bool {
        if ($this->deleteFails) {
            return false;
        }
        $this->deleted[] = [$chatId, $messageId];
        return true;
    }

    public function answerCallback(string $callbackId, ?string $text = null, bool $alert = false): void {
        $this->answers[] = [$callbackId, $text, $alert];
    }

    /** @var list<array{string, string, array<string, mixed>, ?string}> sent content: chat, kind, details, topic */
    public array $content = [];

    /** the largest file the fake server takes from the disk */
    public int $uploadLimit = 50_000_000;
    /** @var list<\Mercurius\Messenger\ParseMode> the markup of the captions of the files, in turn */
    public array $captionModes = [];
    /** the answer to every media while set */
    public ?SendResult $mediaError = null;
    /** @var list<string> names of the files sent from the disk */
    public array $streamed = [];

    public function sendMediaFrom(string $chatId, \Mercurius\Messenger\MediaKind $kind, string $fileName, string $path, ?string $caption = null, ?string $threadId = null, \Mercurius\Messenger\ParseMode $captionMode = \Mercurius\Messenger\ParseMode::Plain): SendResult {
        $this->streamed[] = $fileName;
        return $this->sendMedia($chatId, $kind, $fileName, (string) file_get_contents($path), $caption, $threadId, $captionMode);
    }

    public function downloadTo(string $fileId, string $path, int $maxBytes): bool {
        $bytes = $this->downloads[$fileId] ?? null;
        return $bytes !== null && file_put_contents($path, $bytes) !== false;
    }

    public function uploadLimit(): int {
        return $this->uploadLimit;
    }

    public function sendMedia(string $chatId, \Mercurius\Messenger\MediaKind $kind, string $fileName, string $content, ?string $caption = null, ?string $threadId = null, \Mercurius\Messenger\ParseMode $captionMode = \Mercurius\Messenger\ParseMode::Plain): SendResult {
        if ($kind === \Mercurius\Messenger\MediaKind::Document) {
            return $this->sendFile($chatId, $fileName, $content, $caption, $threadId, $captionMode);
        }
        if ($this->mediaError !== null) {
            return $this->mediaError;
        }
        $this->captionModes[] = $captionMode;
        $this->content[] = [$chatId, $kind->value, ['name' => $fileName, 'bytes' => $content, 'caption' => $caption], $threadId];
        return SendResult::ok((string) $this->nextId++);
    }

    public function sendLocation(string $chatId, float $latitude, float $longitude, ?string $threadId = null): SendResult {
        $this->content[] = [$chatId, 'location', ['latitude' => $latitude, 'longitude' => $longitude], $threadId];
        return SendResult::ok((string) $this->nextId++);
    }

    public function sendContact(string $chatId, string $phone, string $firstName, ?string $lastName = null, ?string $threadId = null): SendResult {
        $this->content[] = [$chatId, 'contact', ['phone' => $phone, 'first_name' => $firstName, 'last_name' => $lastName], $threadId];
        return SendResult::ok((string) $this->nextId++);
    }

    public function sendPoll(string $chatId, string $question, array $options, bool $anonymous = true, bool $multiple = false, ?string $threadId = null): SendResult {
        $this->content[] = [$chatId, 'poll', ['question' => $question, 'options' => $options, 'anonymous' => $anonymous, 'multiple' => $multiple], $threadId];
        return SendResult::ok((string) $this->nextId++);
    }

    public function sendFile(string $chatId, string $fileName, string $content, ?string $caption = null, ?string $threadId = null, \Mercurius\Messenger\ParseMode $captionMode = \Mercurius\Messenger\ParseMode::Plain): SendResult {
        if ($this->sendFileFails) {
            return SendResult::failed(\Mercurius\Messenger\SendErrorKind::Transient, 'down');
        }
        $this->captionModes[] = $captionMode;
        $this->files[] = [$chatId, $fileName, $content];
        $this->fileThreads[] = $threadId;
        return SendResult::ok((string) $this->nextId++);
    }
}
