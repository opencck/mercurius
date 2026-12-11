<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Closure;
use Mercurius\Device\DeviceKey;
use OpenCCK\App\Machine\EnrollCode;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\MachineRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * POST /web/telegram — the web app opened as a Telegram Mini App asks for a one-time code of a desktop client (role
 * "chat") with the initData Telegram signed. The signature is checked with the bot token (key of the HMAC —
 * "WebAppData"), the initData is fresh (5 minutes) and serves once, the person is a known active member, and
 * the code is bound to the key of their browser and replaces their earlier Mini App code. The rest of the sign-in is
 * the usual one of a device: a member's device waits for the owner's card, the owner's gets in at once.
 *
 * spec: brief/connections.md#вход-клиента-без-мессенджеров
 * ref: docs/notes/telegram-mini-apps.md (fetched 2026-12-06) — the check of initData; own parse instead of parse_str,
 *      which renames keys (plan Б60)
 */
final class MiniAppEndpoint {
    public const MAX_AGE = 300;
    public const SOURCE = 'miniapp';
    private const MAX_BODY = 8192;
    private const PER_ADDRESS = 10;
    private const PER_PERSON = 5;
    private const WINDOW = 60;

    /** @var array<string, int> hashes of initData already used, until they expire */
    private array $used = [];
    /** @var array<string, list<int>> recent requests by address and by person */
    private array $recent = [];

    /**
     * @param Closure(): int $now
     */
    public function __construct(
        #[\SensitiveParameter] private readonly string $botToken,
        private readonly MemberRepository $members,
        private readonly EnrollCode $codes,
        private readonly MachineRepository $machines,
        /** the fingerprint of the server's device key: the browser pins it */
        private readonly string $instanceKey,
        private readonly Closure $now,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {}

    /**
     * @return array{0: int, 1: array<string, mixed>} the HTTP status and the body of the answer
     */
    public function handle(string $body, string $address): array {
        $now = ($this->now)();
        // an IPv6 address counts by its /64, as sign-in through the bot and OpenID Connect count it
        if (!$this->allowed('a:' . LoginLimits::network($address), self::PER_ADDRESS, $now)) {
            return [429, ['error' => 'too_many']];
        }
        if (strlen($body) > self::MAX_BODY) {
            return [400, ['error' => 'bad_request']];
        }
        try {
            /** @var mixed $request */
            $request = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [400, ['error' => 'bad_request']];
        }
        $initData = is_array($request) ? ($request['init_data'] ?? null) : null;
        $key = is_array($request) ? ($request['key'] ?? null) : null;
        if (!is_string($initData) || !is_string($key) || strlen($key) > 1000) {
            return [400, ['error' => 'bad_request']];
        }
        // a code is always bound to a key: no valid P-256 key, no code (plan Б56)
        $fingerprint = DeviceKey::fingerprintOf($key);
        if ($fingerprint === null) {
            return [400, ['error' => 'bad_key']];
        }
        $fields = self::parse($initData);
        if ($fields === null) {
            return [400, ['error' => 'bad_request']];
        }
        $hash = $fields['hash'] ?? '';
        unset($fields['hash']);
        ksort($fields, SORT_STRING);
        $check = implode("\n", array_map(static fn(string $k, string $v): string => $k . '=' . $v, array_keys($fields), $fields));
        $secret = hash_hmac('sha256', $this->botToken, 'WebAppData', true);
        if (!hash_equals(hash_hmac('sha256', $check, $secret), $hash)) {
            return [401, ['error' => 'signature']];
        }
        $signedAt = ctype_digit($fields['auth_date'] ?? '') ? (int) $fields['auth_date'] : 0;
        if ($signedAt < $now - self::MAX_AGE || $signedAt > $now + 60) {
            return [401, ['error' => 'expired']];
        }
        $this->forgetUsed($now);
        if (isset($this->used[$hash])) {
            return [401, ['error' => 'used']];
        }
        $this->used[$hash] = $signedAt + self::MAX_AGE;
        $userId = self::userId($fields['user'] ?? '');
        if ($userId === null) {
            return [400, ['error' => 'bad_request']];
        }
        if (!$this->allowed('u:' . $userId, self::PER_PERSON, $now)) {
            return [429, ['error' => 'too_many']];
        }
        $person = $this->members->findByMessengerAccount('telegram', $userId);
        if ($person === null || $person->type !== MemberType::Human || $person->status !== MemberStatus::Active) {
            $this->logger->notice('Mini App sign-in of an unknown person refused', ['telegram' => $userId]);
            return [403, ['error' => 'unknown']];
        }
        $this->machines->dropCodes($person->id, Machine::TYPE_CHAT, self::SOURCE);
        try {
            $code = $this->codes->issue($person->id, null, 'ws:p' . $person->id, null, Machine::TYPE_CHAT, $fingerprint, self::SOURCE);
        } catch (\OverflowException) {
            return [429, ['error' => 'too_many']];
        }
        $this->logger->info('Mini App code issued', ['member' => $person->id, 'device' => $fingerprint]);
        return [200, ['code' => $code, 'server_key' => $this->instanceKey, 'owner' => $person->isAgentOwner()]];
    }

    /**
     * The pairs of initData, each part decoded once; a repeated key or a broken pair — null.
     *
     * @return array<string, string>|null
     */
    private static function parse(string $initData): ?array {
        if ($initData === '' || strlen($initData) > 4096) {
            return null;
        }
        $fields = [];
        foreach (explode('&', $initData) as $pair) {
            $parts = explode('=', $pair, 2);
            if (count($parts) !== 2) {
                return null;
            }
            $name = rawurldecode($parts[0]);
            if ($name === '' || isset($fields[$name])) {
                return null;
            }
            $fields[$name] = rawurldecode($parts[1]);
        }
        return preg_match('/^[0-9a-f]{64}$/', $fields['hash'] ?? '') === 1 ? $fields : null;
    }

    private static function userId(string $user): ?string {
        try {
            /** @var mixed $data */
            $data = json_decode($user, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        /** @var mixed $id */
        $id = is_array($data) ? ($data['id'] ?? null) : null;
        return is_int($id) && $id > 0 ? (string) $id : null;
    }

    private function allowed(string $sender, int $limit, int $now): bool {
        $recent = array_values(array_filter($this->recent[$sender] ?? [], static fn(int $at): bool => $at > $now - self::WINDOW));
        if (count($recent) >= $limit) {
            $this->recent[$sender] = $recent;
            return false;
        }
        $recent[] = $now;
        $this->recent[$sender] = $recent;
        if (count($this->recent) > 10_000) {
            // a flood of addresses does not grow memory without end: the oldest are forgotten
            $this->recent = array_slice($this->recent, -5_000, null, true);
        }
        return true;
    }

    private function forgetUsed(int $now): void {
        foreach ($this->used as $hash => $until) {
            if ($until < $now) {
                unset($this->used[$hash]);
            }
        }
    }
}
