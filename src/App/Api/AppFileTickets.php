<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Closure;

/**
 * One-time tickets of the files of the client app: a file goes past the device socket over HTTP, and the address the
 * protocol gives carries a ticket instead of a key. A ticket is 32 random bytes in base64url; only its SHA-256 is kept,
 * so a dump of the store opens nothing. It lives five minutes, serves once and is bound to the device, the member, the
 * chat, the direction and the file. Every device has at most PER_DEVICE live tickets and every member PER_MEMBER (the
 * oldest of theirs is dropped), and the store as a whole at most TOTAL.
 *
 * spec: brief/client-app.md#файлы-клиентского-приложения
 * ref: references/hermes-agent/hermes_cli/dashboard_auth/ws_tickets.py@e96221f:L36-L71 (mint_ticket, consume_ticket,
 *      _gc_expired_locked) — a base64url ticket of 32 random bytes bound to an identity, popped on use, expired ones
 *      dropped when a new one is minted; here the hash is kept instead of the ticket, the life is 5 minutes for a file
 *      of up to 20 MB, and the store is bounded per device
 */
final class AppFileTickets {
    public const UPLOAD = 'upload';
    public const DOWNLOAD = 'download';
    /** seconds a ticket lives */
    public const TTL = 300;
    /** live tickets of one device, and of one member on all devices; the oldest of them is dropped past it */
    public const PER_DEVICE = 100;
    public const PER_MEMBER = 100;
    /** live tickets of all devices */
    public const TOTAL = 10_000;
    private const PATTERN = '/^[A-Za-z0-9_-]{43}$/D';

    /** @var array<string, array{device: int, member: int, chat: string, direction: string, file: string, expires: float}> by the hash, the oldest first */
    private array $tickets = [];
    /** @var Closure(): float */
    private readonly Closure $clock;

    /**
     * @param (Closure(): float)|null $clock seconds
     * @param (Closure(int): bool)|null $deviceAlive whether the device a ticket was issued to is still let in: a
     *        revoked device spends no ticket it took before
     */
    public function __construct(?Closure $clock = null, private readonly ?Closure $deviceAlive = null) {
        $this->clock = $clock ?? static fn(): float => microtime(true);
    }

    /** A new ticket: the text that goes into the address. */
    public function issue(int $deviceId, int $memberId, string $chat, string $direction, string $file): string {
        $now = ($this->clock)();
        foreach ($this->tickets as $hash => $entry) {
            if ($entry['expires'] <= $now) {
                unset($this->tickets[$hash]);
            }
        }
        // a member cannot push out the tickets of others: past the own bound the own oldest goes
        foreach ([['device', $deviceId, self::PER_DEVICE], ['member', $memberId, self::PER_MEMBER]] as [$key, $value, $bound]) {
            $own = array_keys(array_filter($this->tickets, static fn(array $e): bool => $e[$key] === $value));
            foreach (array_slice($own, 0, max(0, count($own) - $bound + 1)) as $hash) {
                unset($this->tickets[$hash]);
            }
        }
        foreach (array_slice(array_keys($this->tickets), 0, max(0, count($this->tickets) - self::TOTAL + 1)) as $hash) {
            unset($this->tickets[$hash]);
        }
        $ticket = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->tickets[hash('sha256', $ticket)] = [
            'device' => $deviceId,
            'member' => $memberId,
            'chat' => $chat,
            'direction' => $direction,
            'file' => $file,
            'expires' => $now + (float) self::TTL,
        ];
        return $ticket;
    }

    /**
     * What a ticket was given for, once; null for a ticket that is wrong, expired, spent or of the other direction. A
     * ticket shown with the wrong direction is spent as well.
     *
     * @return array{device: int, member: int, chat: string, direction: string, file: string, expires: float}|null
     */
    public function take(string $ticket, string $direction): ?array {
        if (preg_match(self::PATTERN, $ticket) !== 1) {
            return null;
        }
        $hash = hash('sha256', $ticket);
        $entry = $this->tickets[$hash] ?? null;
        unset($this->tickets[$hash]);
        if ($entry === null || $entry['expires'] <= ($this->clock)() || $entry['direction'] !== $direction) {
            return null;
        }
        if ($this->deviceAlive !== null && !($this->deviceAlive)($entry['device'])) {
            return null;
        }
        return $entry;
    }
}
