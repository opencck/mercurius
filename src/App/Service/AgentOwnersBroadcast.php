<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Closure;
use Fiber;
use Mercurius\Messenger\Capabilities;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\ChatCapabilities;
use Mercurius\Messenger\ChatType;
use Mercurius\Messenger\ChatTypes;
use Mercurius\Messenger\ContactMessenger;
use Mercurius\Messenger\EphemeralMessenger;
use Mercurius\Messenger\FileUploads;
use Mercurius\Messenger\ForumMessenger;
use Mercurius\Messenger\LocationMessenger;
use Mercurius\Messenger\MediaKind;
use Mercurius\Messenger\OutgoingMessage;
use Mercurius\Messenger\ParseMode;
use Mercurius\Messenger\PollMessenger;
use Mercurius\Messenger\ReactionMessenger;
use Mercurius\Messenger\RoutingMessenger;
use Mercurius\Messenger\SendErrorKind;
use Mercurius\Messenger\SendResult;
use Mercurius\Messenger\SessionStatus;
use Mercurius\Messenger\SessionStatusMessenger;
use Mercurius\Messenger\AnswerStreamMessenger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use OpenCCK\Domain\Repository\AgentOwnerCardRepository;

use function Mercurius\I18n\t;

/**
 * The channel with the chat of the owners: a message to OWNERS goes to the private chat of every owner, and its copies
 * are kept; editing any copy (or the card by its id) edits every copy and adds who decided, when the edit comes from
 * an owner's press. Everything else passes to the channel as it is.
 *
 * Every optional feature of the channel passes through: what the chat's own channel lacks gets the same failure as
 * from `RoutingMessenger` (null, false or a failed result).
 *
 * spec: brief/members.md#свои-роли — cards and notices go to every owner, any presses, every copy shows the decision
 * spec: brief/channels.md#возможности-мессенджера — the capabilities and features of the chat's own channel
 */
final class AgentOwnersBroadcast implements
    Messenger,
    ForumMessenger,
    PollMessenger,
    ContactMessenger,
    LocationMessenger,
    \Mercurius\Messenger\RightsMessenger,
    FileUploads,
    \Mercurius\Messenger\FileDownloads,
    ChatCapabilities,
    ChatTypes,
    AnswerStreamMessenger,
    \Mercurius\Messenger\StepDetailMessenger,
    ReactionMessenger,
    EphemeralMessenger,
    SessionStatusMessenger {
    /** the chat id that means "every owner"; never a chat of Telegram or of the WebSocket API */
    public const AGENT_OWNERS = 'owners';

    /** @var array<int, string> fiber object id => the owner whose press is being handled in that fiber */
    private array $pressers = [];
    private ?string $mainPresser = null;
    private ?\OpenCCK\App\Peer\PlaceFeed $feed = null;

    public function __construct(
        private readonly Messenger $inner,
        private readonly AgentOwnerDirectory $agentOwners,
        private readonly AgentOwnerCardRepository $cards,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {}

    /**
     * A message the channel refused for its form (button data over the channel's limit) is lost with its card;
     * the log says so where it happened.
     *
     * spec: brief/channels.md#кнопки-в-мессенджерах
     */
    private function refused(SendResult $result, string $chatId): SendResult {
        if (!$result->success && $result->errorKind === SendErrorKind::BadFormat) {
            $this->logger->warning('The channel refused a message', ['chat_id' => $chatId, 'error' => $result->error]);
        }
        return $result;
    }

    /** spec: brief/network.md#чтение-мест-агентами — what the bot sends, edits and deletes in places goes to their feed */
    public function useFeed(\OpenCCK\App\Peer\PlaceFeed $feed): void {
        $this->feed = $feed;
    }

    private ?SentTexts $sentTexts = null;

    /** spec: brief/channels.md#ответ-на-сообщение-агента — what the bot sent is kept for the replies to it */
    public function useSentTexts(SentTexts $texts): void {
        $this->sentTexts = $texts;
    }

    /** @var (\Closure(string, ?string, SessionStatus): void)|null */
    private ?\Closure $statusListener = null;

    /**
     * Told that the agent works in a chat, whatever its messenger shows of it.
     *
     * spec: brief/client-app.md#состояние-хода-в-месте
     *
     * @param \Closure(string, ?string, SessionStatus): void $listener
     */
    public function useStatusListener(\Closure $listener): void {
        $this->statusListener = $listener;
    }

    /**
     * Runs the handling of an owner's press: an edit of a card in it says who decided.
     *
     * @template T
     * @param Closure(): T $handle
     * @return T
     */
    public function pressedBy(?string $name, Closure $handle): mixed {
        $fiber = Fiber::getCurrent();
        if ($fiber === null) {
            $this->mainPresser = $name;
        } elseif ($name !== null) {
            $this->pressers[spl_object_id($fiber)] = $name;
        }
        try {
            return $handle();
        } finally {
            if ($fiber === null) {
                $this->mainPresser = null;
            } else {
                unset($this->pressers[spl_object_id($fiber)]);
            }
        }
    }

    private function presser(): ?string {
        $fiber = Fiber::getCurrent();
        return $fiber === null ? $this->mainPresser : ($this->pressers[spl_object_id($fiber)] ?? null);
    }

    public function name(): string {
        return $this->inner->name();
    }

    public function send(OutgoingMessage $message): SendResult {
        if ($message->chatId !== self::AGENT_OWNERS) {
            $sent = $this->refused($this->inner->send($message), $message->chatId);
            if ($sent->success && $sent->messageId !== null) {
                $this->feed?->sent($message->chatId, $message->threadId, $sent->messageId, $message->text, $message->replyToMessageId, $message->buttons !== [], $sent->continuationMessageIds);
                $this->sentTexts?->sent($message->chatId, $sent->messageId, $message->text, $sent->continuationMessageIds);
            }
            return $sent;
        }
        $copies = [];
        $last = null;
        foreach ($this->agentOwners->chatIds() as $chat) {
            $last = $this->refused($this->inner->send(new OutgoingMessage($chat, $message->text, null, $message->parseMode, null, $message->disableLinkPreview, $message->buttons)), $chat);
            if ($last->success && $last->messageId !== null) {
                $copies[] = [$chat, $last->messageId];
            }
        }
        if ($copies === []) {
            return $last ?? SendResult::failed(SendErrorKind::NotFound, 'no owner to reach');
        }
        return SendResult::ok((string) $this->cards->create($copies));
    }

    public function edit(string $chatId, string $messageId, string $text, ParseMode $parseMode = ParseMode::Plain, array $buttons = []): SendResult {
        $card = $chatId === self::AGENT_OWNERS ? (ctype_digit($messageId) ? (int) $messageId : null) : $this->cards->cardOf($chatId, $messageId);
        if ($card === null) {
            $edited = $this->refused($this->inner->edit($chatId, $messageId, $text, $parseMode, $buttons), $chatId);
            if ($edited->success) {
                $this->feed?->edited($chatId, $messageId, $text, $buttons !== []);
                $this->sentTexts?->sent($chatId, $messageId, $text);
            }
            return $edited;
        }
        $presser = $this->presser();
        $shown = $presser === null ? $text : $text . "\n\n" . sprintf(t('agent_owners.decided_by'), $presser);
        $result = SendResult::failed(SendErrorKind::NotFound, 'no copy of the card');
        foreach ($this->cards->copies($card) as [$chat, $message]) {
            $edited = $this->refused($this->inner->edit($chat, $message, $shown, $parseMode, $buttons), $chat);
            $result = $result->success ? $result : $edited;
        }
        return $result;
    }

    public function answerCallback(string $callbackId, ?string $text = null, bool $alert = false): void {
        $this->inner->answerCallback($callbackId, $text, $alert);
    }

    public function delete(string $chatId, string $messageId): bool {
        $card = $chatId === self::AGENT_OWNERS ? (ctype_digit($messageId) ? (int) $messageId : null) : null;
        if ($card === null) {
            $deleted = $this->inner->delete($chatId, $messageId);
            if ($deleted) {
                $this->feed?->deleted($chatId, $messageId);
            }
            return $deleted;
        }
        $deleted = false;
        foreach ($this->cards->copies($card) as [$chat, $message]) {
            $deleted = $this->inner->delete($chat, $message) || $deleted;
        }
        return $deleted;
    }

    public function leave(string $chatId): bool {
        return $this->inner->leave($chatId);
    }

    public function sendFile(string $chatId, string $fileName, string $content, ?string $caption = null, ?string $threadId = null, ParseMode $captionMode = ParseMode::Plain): SendResult {
        if ($chatId !== self::AGENT_OWNERS) {
            $sent = $this->inner->sendFile($chatId, $fileName, $content, $caption, $threadId, $captionMode);
            if ($sent->success && $sent->messageId !== null) {
                $this->feed?->sentFile($chatId, $threadId, $sent->messageId, $fileName, $content, 'document', $caption, $sent->fileId);
            }
            return $sent;
        }
        return $this->toEveryAgentOwner(fn(string $chat): SendResult => $this->inner->sendFile($chat, $fileName, $content, $caption, null, $captionMode));
    }

    public function sendMedia(string $chatId, MediaKind $kind, string $fileName, string $content, ?string $caption = null, ?string $threadId = null, ParseMode $captionMode = ParseMode::Plain): SendResult {
        if ($chatId !== self::AGENT_OWNERS) {
            $sent = $this->inner->sendMedia($chatId, $kind, $fileName, $content, $caption, $threadId, $captionMode);
            if ($sent->success && $sent->messageId !== null) {
                $this->feed?->sentFile($chatId, $threadId, $sent->messageId, $fileName, $content, $kind->value, $caption, $sent->fileId);
            }
            return $sent;
        }
        return $this->toEveryAgentOwner(fn(string $chat): SendResult => $this->inner->sendMedia($chat, $kind, $fileName, $content, $caption, null, $captionMode));
    }

    /** @param Closure(string): SendResult $send */
    private function toEveryAgentOwner(Closure $send): SendResult {
        $result = SendResult::failed(SendErrorKind::NotFound, 'no owner to reach');
        foreach ($this->agentOwners->chatIds() as $chat) {
            $sent = $send($chat);
            $result = $result->success ? $result : $sent;
        }
        return $result;
    }

    public function download(string $fileId, int $maxBytes): ?string {
        return $this->inner->download($fileId, $maxBytes);
    }

    public function downloadTo(string $fileId, string $path, int $maxBytes): bool {
        return $this->inner instanceof \Mercurius\Messenger\FileDownloads && $this->inner->downloadTo($fileId, $path, $maxBytes);
    }

    public function typing(string $chatId): void {
        if ($chatId !== self::AGENT_OWNERS) {
            $this->inner->typing($chatId);
        }
    }

    public function capabilities(): Capabilities {
        return $this->inner->capabilities();
    }

    /** The owners' chats are their private chats: their capabilities are those of the first owner's chat. */
    public function capabilitiesOf(string $chatId): Capabilities {
        if ($chatId === self::AGENT_OWNERS) {
            $first = $this->agentOwners->chatIds()[0] ?? null;
            if ($first === null) {
                return $this->inner->capabilities();
            }
            $chatId = $first;
        }
        return $this->inner instanceof ChatCapabilities ? $this->inner->capabilitiesOf($chatId) : $this->inner->capabilities();
    }

    public function kindOf(string $chatId): ?ChatType {
        if ($chatId === self::AGENT_OWNERS) {
            return ChatType::Private;
        }
        return $this->inner instanceof ChatTypes ? $this->inner->kindOf($chatId) : null;
    }

    public function sendMediaFrom(string $chatId, MediaKind $kind, string $fileName, string $path, ?string $caption = null, ?string $threadId = null, ParseMode $captionMode = ParseMode::Plain): SendResult {
        $send = function (string $chat, ?string $thread) use ($kind, $fileName, $path, $caption, $captionMode): SendResult {
            if ($this->inner instanceof FileUploads) {
                return $this->inner->sendMediaFrom($chat, $kind, $fileName, $path, $caption, $thread, $captionMode);
            }
            $content = @file_get_contents($path);
            return $content === false
                ? SendResult::failed(SendErrorKind::NotFound, 'the file to upload is not readable')
                : $this->inner->sendMedia($chat, $kind, $fileName, $content, $caption, $thread, $captionMode);
        };
        if ($chatId === self::AGENT_OWNERS) {
            return $this->toEveryAgentOwner(fn(string $chat): SendResult => $send($chat, null));
        }
        $sent = $send($chatId, $threadId);
        if ($sent->success && $sent->messageId !== null) {
            $this->feed?->sentFileAt($chatId, $threadId, $sent->messageId, $fileName, $path, $kind->value, $caption, $sent->fileId);
        }
        return $sent;
    }

    public function uploadLimit(): int {
        return $this->inner instanceof FileUploads ? $this->inner->uploadLimit() : RoutingMessenger::IN_MEMORY_MAX;
    }

    public function startStream(string $chatId, ?string $threadId, string $text): ?string {
        return $this->inner instanceof AnswerStreamMessenger ? $this->inner->startStream($chatId, $threadId, $text) : null;
    }

    public function appendStream(string $chatId, string $streamId, string $delta): bool {
        return $this->inner instanceof AnswerStreamMessenger && $this->inner->appendStream($chatId, $streamId, $delta);
    }

    public function streamStep(string $chatId, string $streamId, string $stepId, string $title, \Mercurius\Messenger\StepState $state): bool {
        return $this->inner instanceof AnswerStreamMessenger && $this->inner->streamStep($chatId, $streamId, $stepId, $title, $state);
    }

    public function streamStepInfo(string $chatId, string $streamId, string $stepId, string $title, \Mercurius\Messenger\StepState $state, \Mercurius\Messenger\StepInfo $info): bool {
        return $this->inner instanceof \Mercurius\Messenger\StepDetailMessenger
            ? $this->inner->streamStepInfo($chatId, $streamId, $stepId, $title, $state, $info)
            : $this->streamStep($chatId, $streamId, $stepId, $title, $state);
    }

    public function stopStream(string $chatId, string $streamId, ?string $finalText = null, ?string $feedback = null): bool {
        return $this->inner instanceof AnswerStreamMessenger && $this->inner->stopStream($chatId, $streamId, $finalText, $feedback);
    }

    public function react(string $chatId, string $messageId, string $emoji): bool {
        return $this->inner instanceof ReactionMessenger && $this->inner->react($chatId, $messageId, $emoji);
    }

    public function unreact(string $chatId, string $messageId, string $emoji): bool {
        return $this->inner instanceof ReactionMessenger && $this->inner->unreact($chatId, $messageId, $emoji);
    }

    public function sendEphemeral(string $chatId, string $userId, string $text, ?string $threadId = null): SendResult {
        return $this->inner instanceof EphemeralMessenger
            ? $this->inner->sendEphemeral($chatId, $userId, $text, $threadId)
            : SendResult::failed(SendErrorKind::NotFound, 'no ephemeral messages');
    }

    public function setStatus(string $chatId, ?string $threadId, SessionStatus $status): bool {
        if ($this->statusListener !== null) {
            ($this->statusListener)($chatId, $threadId, $status);
        }
        return $this->inner instanceof SessionStatusMessenger && $this->inner->setStatus($chatId, $threadId, $status);
    }

    public function createTopic(string $chatId, string $name): ?string {
        return $this->inner instanceof ForumMessenger ? $this->inner->createTopic($chatId, $name) : null;
    }

    public function editTopic(string $chatId, string $threadId, string $name): bool {
        return $this->inner instanceof ForumMessenger && $this->inner->editTopic($chatId, $threadId, $name);
    }

    public function closeTopic(string $chatId, string $threadId): bool {
        return $this->inner instanceof ForumMessenger && $this->inner->closeTopic($chatId, $threadId);
    }

    public function reopenTopic(string $chatId, string $threadId): bool {
        return $this->inner instanceof ForumMessenger && $this->inner->reopenTopic($chatId, $threadId);
    }

    public function deleteTopic(string $chatId, string $threadId): bool {
        return $this->inner instanceof ForumMessenger && $this->inner->deleteTopic($chatId, $threadId);
    }

    public function rights(string $chatId): ?\Mercurius\Messenger\BotRights {
        return $this->inner instanceof \Mercurius\Messenger\RightsMessenger ? $this->inner->rights($chatId) : null;
    }

    public function sendPoll(string $chatId, string $question, array $options, bool $anonymous = true, bool $multiple = false, ?string $threadId = null): SendResult {
        return $this->inner instanceof PollMessenger ? $this->inner->sendPoll($chatId, $question, $options, $anonymous, $multiple, $threadId) : SendResult::failed(SendErrorKind::NotFound, 'no polls');
    }

    public function sendContact(string $chatId, string $phone, string $firstName, ?string $lastName = null, ?string $threadId = null): SendResult {
        return $this->inner instanceof ContactMessenger ? $this->inner->sendContact($chatId, $phone, $firstName, $lastName, $threadId) : SendResult::failed(SendErrorKind::NotFound, 'no contacts');
    }

    public function sendLocation(string $chatId, float $latitude, float $longitude, ?string $threadId = null): SendResult {
        return $this->inner instanceof LocationMessenger ? $this->inner->sendLocation($chatId, $latitude, $longitude, $threadId) : SendResult::failed(SendErrorKind::NotFound, 'no locations');
    }
}
