<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

/**
 * A sliding window of recent requests by sender (an address, a Telegram account): the sign-in entrances refuse a
 * sender that asks more often than its limit. A flood of senders does not grow memory without end — the oldest are
 * forgotten. An IPv6 address counts by its /64 (network()): one host commonly holds a whole /64.
 *
 * spec: brief/client-app.md#вход-в-клиентское-приложение
 */
final class LoginLimits {
    private const MAX_SENDERS = 10_000;

    /** @var array<string, list<int>> sender => times of its recent requests */
    private array $recent = [];

    public function __construct(private readonly int $window = 60) {}

    /** The network an address is counted by: an IPv6 address — its /64, anything else as it is. */
    public static function network(string $address): string {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return $address;
        }
        $packed = inet_pton($address);
        return $packed === false ? $address : bin2hex(substr($packed, 0, 8)) . '::/64';
    }

    public function allowed(string $sender, int $limit, int $now): bool {
        $recent = array_values(array_filter($this->recent[$sender] ?? [], fn(int $at): bool => $at > $now - $this->window));
        if (count($recent) >= $limit) {
            $this->recent[$sender] = $recent;
            return false;
        }
        $recent[] = $now;
        unset($this->recent[$sender]);
        $this->recent[$sender] = $recent;
        if (count($this->recent) > self::MAX_SENDERS) {
            $this->recent = array_slice($this->recent, -intdiv(self::MAX_SENDERS, 2), null, true);
        }
        return true;
    }
}
