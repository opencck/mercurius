<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Closure;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Repository\ApiKeyRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use SensitiveParameter;

use function Mercurius\I18n\t;

/**
 * Keys of the WebSocket API: the owner issues one to a member (themselves too), it is shown once and only its
 * SHA-256 is kept; a key brings the member with the rights they have, a revoked key or a member who is no
 * longer active does not get in.
 *
 * spec: brief/operations.md#второй-мессенджер-websocket-api
 * ref: references/hermes-agent/gateway/platforms/api_server.py@e96221fa:L1413-L1433 (_check_auth) — a Bearer key,
 *      refused without it; hermes has one key of the owner, here a key per member, kept only as a hash
 */
final class WsApiKeys {
    public const PREFIX = 'mk_';

    /** @var list<Closure(int): void> */
    private array $revoked = [];

    public function __construct(
        private readonly ApiKeyRepository $keys,
        private readonly MemberRepository $members,
    ) {}

    /** A new key of the member, to show once. */
    public function issue(Member $member, string $name): string {
        $key = self::PREFIX . bin2hex(random_bytes(24));
        $this->keys->add($member->id, mb_substr(trim($name), 0, 60), hash('sha256', $key));
        return $key;
    }

    /** The member of an `Authorization: Bearer <key>` header; null when the key is unknown, revoked or theirs is not active. */
    public function authenticate(#[SensitiveParameter] string $authorization): ?Member {
        if (preg_match('~^Bearer\s+(' . self::PREFIX . '[0-9a-f]{48})$~', trim($authorization), $m) !== 1) {
            return null;
        }
        $id = $this->keys->memberOf(hash('sha256', $m[1]));
        $member = $id === null ? null : $this->members->find($id);
        return $member !== null && $member->status === MemberStatus::Active ? $member : null;
    }

    /**
     * The member of a key and the number of the key: a connection keeps the number, so a revoke reaches it.
     *
     * @return array{Member, int}|null
     */
    public function session(#[SensitiveParameter] string $authorization): ?array {
        $member = $this->authenticate($authorization);
        if ($member === null || preg_match('~^Bearer\s+(' . self::PREFIX . '[0-9a-f]{48})$~', trim($authorization), $m) !== 1) {
            return null;
        }
        $id = $this->keys->idOf(hash('sha256', $m[1]));
        return $id === null ? null : [$member, $id];
    }

    /** Whether the key still works for this member and the member is still active. */
    public function alive(int $keyId, int $memberId): bool {
        if ($this->keys->holder($keyId) !== $memberId) {
            return false;
        }
        return $this->members->find($memberId)?->status === MemberStatus::Active;
    }

    /** @param Closure(int): void $revoked gets the number of a key the owner revoked */
    public function onRevoke(Closure $revoked): void {
        $this->revoked[] = $revoked;
    }

    public function members(): MemberRepository {
        return $this->members;
    }

    public function revoke(int $id): bool {
        if (!$this->keys->revoke($id)) {
            return false;
        }
        // spec: brief/operations.md#второй-мессенджер-websocket-api — a revoked key does not stay on a connection already open
        foreach ($this->revoked as $revoked) {
            $revoked($id);
        }
        return true;
    }

    /**
     * The keys that work as rows, without the keys themselves: for the section of keys of the client app.
     *
     * @return list<array{id: int, member: int, name: string, created: int, used: ?int}>
     */
    public function active(): array {
        return $this->keys->active();
    }

    /** The keys that work, without the keys themselves. */
    public function text(): string {
        $keys = $this->keys->active();
        if ($keys === []) {
            return t('api.keys.none');
        }
        $lines = [];
        foreach ($keys as $key) {
            $target = $this->members->find($key['member']);
            $lines[] = sprintf('#%d %s — %s (#%d)%s', $key['id'], $key['name'] === '' ? '—' : $key['name'], ($target === null ? '?' : ($target->displayName ?? '?')), $key['member'], $key['used'] === null ? '' : ', ' . t('api.keys.used') . ' ' . gmdate('Y-m-d H:i', $key['used']) . ' UTC');
        }
        return t('api.keys.list') . "\n" . implode("\n", $lines);
    }
}
