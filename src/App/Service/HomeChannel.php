<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

/**
 * The messenger a participant is reached in when no chat is given: the private chat a job reports to, the inbox of a
 * participant, the notice about memory rules. The setting `HOME_CHANNEL` names it; without it — Telegram, when it is
 * connected, otherwise the first connected channel.
 *
 * spec: brief/channels.md#домашний-канал — a setting, not the name of Telegram in the code
 */
final class HomeChannel {
    /** the home when the setting names none: the spec's default while it is connected */
    public const PREFERRED = 'telegram';

    /** @param list<string> $connected the names of the messenger channels of the instance, in their order */
    public static function choose(?string $setting, array $connected): string {
        $setting = trim($setting ?? '');
        if ($setting !== '' && in_array($setting, $connected, true)) {
            return $setting;
        }
        if (in_array(self::PREFERRED, $connected, true) || $connected === []) {
            return self::PREFERRED;
        }
        return $connected[0];
    }

    /** @var array<string, string> channel name => the prefix of its chat ids (`ws` => `ws:`) */
    private static array $prefixes = [];

    /** @param array<string, string> $prefixes the prefixes of the routing channel, by the name of each channel */
    public static function usePrefixes(array $prefixes): void {
        self::$prefixes = $prefixes;
    }

    /**
     * The private chat of an identity in a channel: the identity itself in Telegram, `ws:<identity>` over the
     * WebSocket API. Null — no identity there.
     */
    public static function chatOf(string $channel, ?string $externalId): ?string {
        if ($externalId === null || $externalId === '') {
            return null;
        }
        $prefix = self::$prefixes[$channel] ?? '';
        return $prefix === '' || str_starts_with($externalId, $prefix) ? $externalId : $prefix . $externalId;
    }

    /**
     * The private chat to write a person in: the messenger asked for, else the one they wrote from last, else the home
     * one, else any messenger of theirs (not the agent network, not MCP). Null — no account there (or none at all).
     *
     * spec: brief/channels.md#домашний-канал — the main messenger of a person is the one they wrote from last
     *
     * @return array{0: string, 1: string}|null the channel and the chat
     */
    public static function personChat(\OpenCCK\Domain\Repository\MemberRepository $principals, int $principalId, string $home, ?string $messenger = null): ?array {
        $mine = $principals->identities($principalId);
        if ($messenger !== null && trim($messenger) !== '') {
            $channel = strtolower(trim($messenger));
            $chat = self::chatOf($channel, $mine[$channel] ?? null);
            return $chat === null ? null : [$channel, $chat];
        }
        $order = [...$principals->lastSeen($principalId), $home, ...array_keys($mine)];
        foreach (array_unique($order) as $channel) {
            if (in_array($channel, ['a2a', 'mcp'], true)) {
                continue;
            }
            $chat = self::chatOf($channel, $mine[$channel] ?? null);
            if ($chat !== null) {
                return [$channel, $chat];
            }
        }
        return null;
    }

    /**
     * The messenger of a chat by the prefix of its id; a chat without a prefix is of Telegram, as the routing channel
     * takes it. A card pressed in one messenger may decide about a chat of another.
     */
    public static function channelOfChat(string $chatId): string {
        foreach (self::$prefixes as $channel => $prefix) {
            if ($prefix !== '' && str_starts_with($chatId, $prefix)) {
                return $channel;
            }
        }
        return \Mercurius\Messenger\Telegram\TelegramChannel::NAME;
    }

    /**
     * Whether a chat is the private chat of a person in a channel: `42` of `42` in Telegram, `slack:U1` of `U1` in
     * Slack, `ws:p1` of `p1` over the WebSocket API. A press on a card of a person is taken only there.
     *
     * spec: brief/channels.md#slack-личка-и-вкладка-агента — a private chat is named by its person in every messenger
     */
    public static function isPrivateChatOf(string $channel, string $chatId, string $userId): bool {
        $own = self::chatOf($channel, $userId);
        return $own !== null && $own === $chatId;
    }
}
