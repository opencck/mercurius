<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

/**
 * The messenger a member is reached in when no chat is given: the private chat a job reports to, the inbox of a
 * member, the notice about memory rules. The setting `HOME_MESSENGER` names it; without it — Telegram, when it is
 * connected, otherwise the first connected channel.
 *
 * spec: brief/channels.md#домашний-мессенджер — a setting, not the name of Telegram in the code
 */
final class HomeMessenger {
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
    public static function chatOf(string $messenger, ?string $externalId): ?string {
        if ($externalId === null || $externalId === '') {
            return null;
        }
        $prefix = self::$prefixes[$messenger] ?? '';
        return $prefix === '' || str_starts_with($externalId, $prefix) ? $externalId : $prefix . $externalId;
    }

    /**
     * The private chat to write a person in: the messenger asked for, else the one they wrote from last, else the home
     * one, else any messenger of theirs (not the agent network, not MCP). Null — no account there (or none at all).
     *
     * spec: brief/channels.md#домашний-мессенджер — the main messenger of a person is the one they wrote from last
     *
     * @return array{0: string, 1: string}|null the channel and the chat
     */
    public static function personChat(\OpenCCK\Domain\Repository\MemberRepository $members, int $memberId, string $home, ?string $messenger = null): ?array {
        $mine = $members->messengerAccounts($memberId);
        if ($messenger !== null && trim($messenger) !== '') {
            $candidate = strtolower(trim($messenger));
            $chat = self::chatOf($candidate, $mine[$candidate] ?? null);
            return $chat === null ? null : [$candidate, $chat];
        }
        $order = [...$members->lastSeen($memberId), $home, ...array_keys($mine)];
        foreach (array_unique($order) as $candidate) {
            if (in_array($candidate, ['a2a', 'mcp'], true)) {
                continue;
            }
            $chat = self::chatOf($candidate, $mine[$candidate] ?? null);
            if ($chat !== null) {
                return [$candidate, $chat];
            }
        }
        return null;
    }

    /**
     * The messenger of a chat by the prefix of its id; a chat without a prefix is of Telegram, as the routing channel
     * takes it. A card pressed in one messenger may decide about a chat of another.
     */
    public static function messengerOfChat(string $chatId): string {
        foreach (self::$prefixes as $messenger => $prefix) {
            if ($prefix !== '' && str_starts_with($chatId, $prefix)) {
                return $messenger;
            }
        }
        return \Mercurius\Messenger\Telegram\TelegramMessenger::NAME;
    }

    /**
     * Whether a chat is the private chat of a person in a channel: `42` of `42` in Telegram, `slack:U1` of `U1` in
     * Slack, `ws:p1` of `p1` over the WebSocket API. A press on a card of a person is taken only there.
     *
     * spec: brief/channels.md#slack-личка-и-вкладка-агента — a private chat is named by its person in every messenger
     */
    public static function isPrivateChatOf(string $messenger, string $chatId, string $userId): bool {
        $own = self::chatOf($messenger, $userId);
        return $own !== null && $own === $chatId;
    }
}
