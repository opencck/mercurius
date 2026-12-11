<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\MachineRepository;

/**
 * One-time codes that connect a machine: 160 random bits, 15 minutes, spent once. Only the hash is kept; the code
 * goes to the person in the connect command and nowhere else — not to the model, not to the logs.
 *
 * spec: brief/connections.md#регистрация-машины
 */
final class EnrollCode {
    public const TTL = 900;
    /** live codes a member may hold at once */
    public const MAX_LIVE = 5;
    public const TTL_CHAT = 600;
    /**
     * Where a code came from: the server command, the chat of a machine, the Mini App, the bot's sign-in link,
     * Telegram OpenID Connect, a signed-in device (`/app`, a code for another device). The store keeps only these.
     */
    public const SOURCES = ['server', 'chat', 'miniapp', 'bot', 'oidc', 'device'];
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public function __construct(private readonly MachineRepository $machines) {}

    /** @throws \OverflowException the member already holds as many live codes as allowed */
    /**
     * @param string $type the device the code registers; a desktop code lives 10 minutes
     *        (spec: brief/connections.md#вход-клиента-без-мессенджеров)
     */
    public function issue(int $memberId, ?int $projectId, string $chatId, ?string $threadId, string $type = Machine::TYPE_MACHINE, ?string $fingerprint = null, string $source = 'server'): string {
        // spec: brief/connections.md#вход-клиента-без-мессенджеров — each kind of device has its own quota
        if ($this->machines->liveCodesOf($memberId, $type) >= self::MAX_LIVE) {
            throw new \OverflowException('too many live connect codes');
        }
        $code = self::base32(random_bytes(20));
        $this->machines->addCode(self::hash($code), $memberId, $projectId, $chatId, $threadId, $type === Machine::TYPE_CHAT ? self::TTL_CHAT : self::TTL, $type, $fingerprint, $source);
        return $code;
    }

    /**
     * @param string|null $fingerprint the key of the device that brings the code: a code bound to another key is no good
     * @return array{memberId: int, projectId: ?int, chatId: string, threadId: ?string}|null
     */
    public function spend(string $code, string $type = Machine::TYPE_MACHINE, ?string $fingerprint = null): ?array {
        if (preg_match('/^[A-Z2-7]{32}$/', $code) !== 1) {
            return null;
        }
        return $this->machines->spendCode(self::hash($code), $type, $fingerprint);
    }

    /** The member a code was issued to, the code left as it is. */
    public function holder(string $code, string $type = Machine::TYPE_MACHINE, ?string $fingerprint = null): ?int {
        return $this->machines->peekCode(self::hash($code), $type, $fingerprint);
    }

    private static function hash(string $code): string {
        return hash('sha256', $code);
    }

    /** RFC 4648 base32 without padding: 20 bytes give 32 letters a person can copy without confusion */
    private static function base32(string $bytes): string {
        $bits = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[(int) bindec(str_pad($chunk, 5, '0'))];
        }
        return $out;
    }
}
