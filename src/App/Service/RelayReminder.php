<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use DateTimeImmutable;
use Mercurius\Messenger\IncomingMessage;
use OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\MemberRepository;
use OpenCCK\Domain\Repository\MessageRelayRepository;

use function Mercurius\I18n\t;

/**
 * What the agent passed to a person at the request of others, told to the agent once, when the person writes next: their
 * conversation has no trace of it, and «what was that about?» got «I wrote nothing».
 *
 * spec: brief/channels.md#напоминание-о-переданном
 * ref: references/hermes-agent/gateway/mirror.py@e96221fa:L36-L88 (mirror_to_session, _find_session_id) — hermes writes the
 *      text into the session of the recipient as the assistant's; here others ask for it, so their words are not given out
 *      as the agent's: shown once, in a frame, and the run that takes them is marked
 */
final class RelayReminder {
    private const SINCE = '-24 hours';
    private const MAX = 3;
    private const TEXT_MAX = 1000;
    public const SOURCE = 'relay';

    public function __construct(
        private readonly MessageRelayRepository $relays,
        private readonly RepliedLookup $texts,
        private readonly MemberRepository $members,
    ) {}

    /** @return array{block: string, outside: ?string}|null null — nothing to tell */
    public function for(Member $recipient, IncomingMessage $message): ?array {
        $quoted = $message->replied->messageId ?? $message->replyToMessageId;
        if (!$message->isPrivateChat || ($quoted !== null && $this->relays->tell($message->messenger, $message->chatId, $quoted))) {
            return null;
        }
        $lines = [];
        $outside = null;
        foreach ($this->relays->takeUntold($message->messenger, $message->chatId, $recipient->id, new DateTimeImmutable(self::SINCE), self::MAX) as $relay) {
            $text = $relay->messageId === null ? null : $this->texts->textOf($message->messenger, $message->chatId, $relay->messageId);
            if ($text === null) {
                continue;
            }
            $hours = intdiv(max(0, time() - ($relay->createdAt?->getTimestamp() ?? time())), 3600);
            $lines[] = sprintf(
                t('relay.reminder_line'),
                $hours,
                MessageMeta::inline($this->members->find($relay->originMemberId)->displayName ?? '#' . $relay->originMemberId),
                mb_substr($text, 0, self::TEXT_MAX) . (mb_strlen($text) > self::TEXT_MAX ? '…' : ''),
            );
            $outside = $relay->trusted ? $outside : self::SOURCE;
        }
        return $lines === [] ? null : ['block' => UntrustedWrapper::wrap('relayed-message', t('relay.reminder') . "\n" . implode("\n", $lines)), 'outside' => $outside];
    }
}
