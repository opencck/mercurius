<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use DateTimeImmutable;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\OutgoingMessage;
use OpenCCK\App\Agent\RunQueue;
use OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\ConversationRepository;
use OpenCCK\Domain\Repository\MessageRelayRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function Mercurius\I18n\t;

/**
 * Brings the answer to a personal message back: when someone the agent wrote to on a request answers in their private
 * chat, the answer becomes a message of the conversation that asked, from the one who asked, wrapped as outside data.
 * The answerer gets a short note that it was passed on.
 *
 * spec: brief/channels.md#личные-сообщения-участникам
 */
final class RelayService {
    /** How long a question waits for its answer. */
    private const WAIT = '-3 days';

    public function __construct(
        private readonly MessageRelayRepository $relays,
        private readonly MemberRepository $members,
        private readonly ConversationRepository $conversations,
        private readonly RunQueue $scheduler,
        private readonly Messenger $messenger,
        private readonly LoggerInterface $logger = new NullLogger(),
        /** files of the answer go into the sandbox of the one who asked, as files of their own message would */
        private readonly ?\OpenCCK\App\Agent\Media\AttachmentIntake $intake = null,
        private readonly ?PolicyService $policies = null,
    ) {}

    /** True when the message answered a question and went back to who asked: it is not a request of its own then. */
    public function answer(Member $sender, IncomingMessage $message): bool {
        $text = trim($message->text);
        $files = $message->attachments !== [] && $this->intake !== null && $this->policies !== null;
        if (!$message->isPrivateChat || ($text === '' && !$files) || str_starts_with($text, '/')) {
            return false;
        }
        $relay = $this->relays->takeOpen($message->messenger, $message->chatId, new DateTimeImmutable(self::WAIT), $message->replied->messageId ?? $message->replyToMessageId);
        if ($relay === null) {
            return false;
        }
        $originMember = $this->members->find($relay->originMemberId);
        $meta = $this->conversations->meta($relay->originConversationId);
        if ($originMember === null || $meta === null) {
            $this->logger->warning('Relay lost its conversation', ['relay' => $relay->id]);
            return false;
        }
        $name = $sender->displayName ?? '#' . $sender->id;
        // spec: brief/internet.md#между-агентами — the files of the answer are taken as the sender's own, kept in its sandbox
        $taken = '';
        if ($this->intake !== null && $this->policies !== null && $message->attachments !== []) {
            $taken = $this->intake->intake($originMember, $this->policies->forMember($originMember), $message, new \Amp\NullCancellation(), $relay->originConversationId)->text;
        }
        $body = sprintf(t('relay.answer'), MessageMeta::inline($name), $relay->originRunId ?? 0, MessageMeta::inline($relay->question))
            . "\n" . UntrustedWrapper::wrap('direct-reply', trim($text . "\n\n" . $taken));
        $shared = PlaceKind::shared($meta->chatId);
        $relayed = new IncomingMessage(
            $meta->messenger,
            $meta->chatId,
            $this->members->externalId($originMember->id, $meta->messenger) ?? '',
            null,
            $originMember->displayName,
            $body,
            '0',
            null,
            !$shared,
            new DateTimeImmutable(),
            'relay-' . $relay->id,
            $meta->threadId === '' ? null : $meta->threadId,
        );
        $this->messenger->send(new OutgoingMessage($message->chatId, sprintf(t('relay.passed'), $originMember->displayName ?? '#' . $originMember->id), $message->messageId));
        $this->logger->info('Answer relayed', ['relay' => $relay->id, 'conversation' => $relay->originConversationId]);
        // in a group the agent may stay silent there after answering in private, as it was asked
        // spec: brief/agent-loop.md#запуск-начатый-внешними-данными — someone's answer is data from outside: no saved grant in its run
        $this->scheduler->submit($originMember, $relayed, $relay->originConversationId, $shared, 'relay', author: $sender);
        return true;
    }
}
