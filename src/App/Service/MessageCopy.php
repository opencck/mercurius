<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Mercurius\Messenger\IncomingMessage;

/**
 * The same incoming message with another text (a header for the agent, a glued text): everything the channel told
 * about it stays. One place lists the fields, so a field added to the model is not lost in one of the copies.
 *
 * spec: brief/channels.md#входящее-сообщение-без-сырых-полей
 */
final class MessageCopy {
    /**
     * @param bool|null $isPrivate another privacy of the copy (a group message handed on as shared); null — the same
     * @param bool|null $forwarded the text is someone else's (another voice of a live conversation); null — the same
     * @param \Mercurius\Messenger\RepliedMessage|null $replied the message it answers, found for it; null — the same
     */
    public static function withText(IncomingMessage $message, string $text, ?bool $isPrivate = null, ?bool $forwarded = null, ?\Mercurius\Messenger\RepliedMessage $replied = null): IncomingMessage {
        return new IncomingMessage(
            messenger: $message->messenger,
            chatId: $message->chatId,
            userId: $message->userId,
            userName: $message->userName,
            displayName: $message->displayName,
            text: $text,
            messageId: $message->messageId,
            replyToMessageId: $message->replyToMessageId,
            isPrivateChat: $isPrivate ?? $message->isPrivateChat,
            receivedAt: $message->receivedAt,
            updateId: $message->updateId,
            threadId: $message->threadId,
            isEdited: $message->isEdited,
            raw: $message->raw,
            attachments: $message->attachments,
            repliedAttachments: $message->repliedAttachments,
            fromBot: $message->fromBot,
            chatKind: $message->chatKind,
            chatTitle: $message->chatTitle,
            isForum: $message->isForum,
            threadIsConversation: $message->threadIsConversation,
            topicName: $message->topicName,
            topicOpened: $message->topicOpened,
            forwarded: $forwarded ?? $message->forwarded,
            quote: $message->quote,
            replied: $replied ?? $message->replied,
            moved: $message->moved,
            contentSummary: $message->contentSummary,
            threadStarterId: $message->threadStarterId,
            moreFiles: $message->moreFiles,
            forwardedFrom: $message->forwardedFrom,
        );
    }
}
