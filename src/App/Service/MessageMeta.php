<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Mercurius\Messenger\IncomingMessage;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;

use function Mercurius\I18n\t;

/**
 * What the agent knows about a message besides its text: its number, the forum topic, and the message it answers
 * (author and a piece of its text). The owner asked "which message am I replying to?" and the agent could not tell.
 *
 * spec: brief/channels.md#разговор-группы — the agent sees where and to what a message answers
 * spec: brief/channels.md#входящее-сообщение-без-сырых-полей — read from the fields the channel normalized, not the raw update
 * ref: references/hermes-agent/gateway/inbound_reply_context.py@e96221fa:L60-L81 (reply_pointer) — the whole replied-to
 * text, not a preview, and "your previous message" for a reply to the agent; it goes into the turn's message, never the
 * system prompt. We add the message and topic numbers: the agent is asked about them in groups.
 */
final class MessageMeta {
    /** The cap of the agent's own quoted message: it only guards against a malformed update. */
    private const QUOTE = 4096;

    /** Text from outside as one inert line of at most 240 characters: no line breaks, no control characters. */
    public static function inline(string $text, int $max = 240): string {
        $text = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text) ?? '';
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1) . '…' : $text;
    }

    /**
     * The text of the message, or what it was when it had none: a sticker, a photo, a voice message. Without this a group
     * member's sticker or voice reply was an empty line the agent could not tell from nothing.
     */
    public static function content(IncomingMessage $message): string {
        $text = trim($message->text);
        if ($text !== '') {
            return $text;
        }
        // the channel says `<kind> <detail>`; the words are in the language of the agent
        [$kind, $detail] = array_pad(explode(' ', $message->contentSummary ?? '', 2), 2, '');
        $detail = self::inline($detail, 80);
        $describe = match ($kind) {
            'voice' => sprintf(t('service.message_meta.voice'), (int) $detail),
            'sticker', 'audio', 'document', 'poll' => trim(t('service.message_meta.' . $kind) . ' ' . $detail),
            'video_note', 'photo', 'video', 'animation', 'location', 'contact' => t('service.message_meta.' . $kind),
            default => t('service.message_meta.empty'),
        };
        return '[' . $describe . ']';
    }

    /**
     * What the agent is told of a forwarded message: whose words it carries and that they are not the sender's request.
     * The name is one short inert line, as every name from outside.
     *
     * spec: brief/channels.md#пересланные-сообщения
     */
    public static function forward(IncomingMessage $message): ?string {
        if (!$message->forwarded) {
            return null;
        }
        $from = $message->forwardedFrom === null ? '' : self::inline($message->forwardedFrom, 64);
        return sprintf(t('service.message_meta.forwarded'), $from === '' ? '' : sprintf(t('service.message_meta.forwarded_from'), SecretMasker::mask($from)));
    }

    /**
     * Whether the message was forwarded: its text is what someone else wrote.
     *
     * spec: brief/memory.md#как-сделано-области-и-факты — facts are looked up by the member's own words
     */
    public static function forwarded(IncomingMessage $message): bool {
        return $message->forwarded;
    }

    /** A header line, or '' when there is nothing beyond the text (a plain private message). */
    public static function header(IncomingMessage $message, string $botId, bool $always = false, ?int $run = null): string {
        $parts = [];
        $topic = self::topic($message);
        if ($topic !== null) {
            $parts[] = $topic;
        }
        $reply = self::reply($message, $botId, $run);
        if ($reply !== null) {
            $parts[] = $reply;
        }
        $forward = self::forward($message);
        if ($forward !== null) {
            $parts[] = $forward;
        }
        if ($parts === [] && !$always) {
            return '';
        }
        return sprintf(t('service.message_meta.eto_soobschenie'), $message->messageId, $parts === [] ? '' : '; ' . implode('; ', $parts));
    }

    /**
     * The forum topic a message belongs to, '' when none. A thread may be only the root of a chain of replies (Telegram
     * gives one outside a forum too); the channel says whether it is a conversation of its own, so an ordinary group
     * stays one conversation.
     *
     * ref: references/hermes-agent/gateway/session.py@e96221fa:L722-L768 (build_session_key) — the session key is the
     *      chat and its thread; a thread is shared by everyone in it
     */
    public static function topicKey(IncomingMessage $message): string {
        if ($message->isPrivateChat || $message->threadId === null) {
            return '';
        }
        return $message->threadIsConversation ? $message->threadId : '';
    }

    /** "тема «Name» (#id)" for a message in a forum topic. */
    public static function topic(IncomingMessage $message): ?string {
        if ($message->threadId === null) {
            return null;
        }
        $name = $message->topicName === null ? null : self::inline($message->topicName, 128);
        return $name === null ? sprintf(t('service.message_meta.tema'), $message->threadId) : sprintf(t('service.message_meta.tema_2'), $name, $message->threadId);
    }

    /**
     * "оно отвечает на сообщение #id, которое написал ты (агент): «text»"; the root message of a topic is the topic,
     * not a reply. A weak model mixed up "#292; ответ на #291" and named the number of the message itself.
     *
     * @param bool $brief the agent's own message too is quoted as one short line
     */
    public static function reply(IncomingMessage $message, string $botId, ?int $run = null, bool $brief = false): ?string {
        $reply = $message->replied;
        if ($reply === null) {
            return null;
        }
        $own = $reply->authorId !== null && $reply->authorId === $botId;
        $author = match (true) {
            $own => t('service.message_meta.ty_agent') . ($run === null ? '' : t('service.message_meta.v_zapuske') . $run),
            $reply->authorId === null => t('service.message_meta.neizvestno_kto'),
            default => $reply->authorName !== null ? self::inline($reply->authorName, 64) : t('service.message_meta.uchastnik'),
        };
        $text = $reply->text;
        // ref: references/hermes-agent/plugins/platforms/telegram/adapter.py@e96221fa:L6362-L6393 (_reply_context) — the
        //      piece the member selected (Telegram's quote) first: they ask about it, not about the rest of the message
        if ($message->quote !== null && trim($message->quote) !== '') {
            $text = $message->quote;
            $author .= ', ' . t('service.message_meta.selected');
        }
        // the agent's own message is quoted whole (it wrote it); what someone else wrote is one short inert line
        $piece = $text === null ? '' : ($own && !$brief ? mb_substr(trim($text), 0, self::QUOTE) : self::inline($text));
        return sprintf(
            t('service.message_meta.ono_otvechaet_na_soobschenie_kotoroe'),
            $reply->messageId,
            $author,
            $piece === '' ? '' : ': «' . SecretMasker::mask($piece) . '»',
        );
    }

    /** The id of the message this one answers, when it is the agent's own; null otherwise. */
    public static function repliedToAgent(IncomingMessage $message, string $botId): ?string {
        $reply = $message->replied;
        return $reply !== null && $reply->authorId !== null && $reply->authorId === $botId ? $reply->messageId : null;
    }
}
