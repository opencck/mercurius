<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Mercurius\Messenger\Websocket\WebsocketMessenger;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Peer\PlaceFeed;
use OpenCCK\Domain\Repository\SentTextRepository;
use Psr\Log\LoggerInterface;

/**
 * Keeps what the bot sent, by its message, for the replies to it: secrets masked, bounded by the length of a message.
 * A chat of the client app is not kept here — it has its own history. A store that fails never stops a message.
 *
 * spec: brief/channels.md#ответ-на-сообщение-агента
 * ref: references/hermes-agent/plugins/platforms/telegram/adapter.py@e96221fa:L1334-L1347 (_record_sent_text) — an
 *      index of sent texts by message id; ours is kept in the base and masks secrets
 */
final class SentTexts {
    /** characters of a text kept: what the header quotes of the agent's own message */
    public const TEXT_MAX = 4096;
    /** days a text is kept */
    public const DAYS = 30;

    public function __construct(private readonly SentTextRepository $texts, private readonly LoggerInterface $logger) {}

    /** @param list<string> $parts the numbers of the further messages of a long text */
    public function sent(string $chatId, string $messageId, string $text, array $parts = []): void {
        if (str_starts_with($chatId, WebsocketMessenger::PREFIX) || trim($text) === '') {
            return;
        }
        $kept = mb_substr(SecretMasker::mask($text), 0, self::TEXT_MAX);
        try {
            foreach ([$messageId, ...$parts] as $id) {
                $this->texts->put(PlaceFeed::messengerOfChat($chatId), $chatId, $id, $kept);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('A sent text was not kept', ['error' => $e::class]);
        }
    }

    public function prune(): void {
        try {
            $this->texts->prune(self::DAYS);
        } catch (\Throwable $e) {
            $this->logger->warning('Sent texts were not pruned', ['error' => $e::class]);
        }
    }
}
