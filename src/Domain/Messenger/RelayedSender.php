<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Messenger;

/**
 * The sender of a message a member wrote into a place of Telegram or Slack from the client app: the bot sends it there
 * under the member's name, and the message reaches the agent from `ws:p<number>` — the personal chat of the member in
 * the messenger ws. Such an id cannot come from outside: Telegram numbers its users and Slack names them `U…` (`W…`,
 * `B…` for bots), neither with a colon, so only this server makes it. Other messengers are not trusted with it.
 *
 * spec: brief/client-app.md#места-мессенджеров-в-клиентском-приложении
 */
final class RelayedSender {
    /** the messengers whose user ids never hold a colon */
    public const MESSENGERS = ['telegram', 'slack'];
    private const PATTERN = '/^ws:(p[1-9][0-9]{0,17})$/D';

    /** The id of the member as the sender of a message in a place of another messenger. */
    public static function of(int $memberId): string {
        return 'ws:p' . $memberId;
    }

    /** The account of the messenger ws a sender id of Telegram or Slack names (`p<number>`); null — a person of that messenger. */
    public static function wsAccount(string $messenger, string $externalId): ?string {
        if (!in_array($messenger, self::MESSENGERS, true) || preg_match(self::PATTERN, $externalId, $m) !== 1) {
            return null;
        }
        return $m[1];
    }
}
