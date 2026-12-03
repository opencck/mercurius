<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Repository\McpOAuthRepository;

/**
 * spec: brief/network.md#как-устроен-вход-mcp
 *
 * @psalm-import-type McpCode from McpOAuthRepository
 * @psalm-import-type McpToken from McpOAuthRepository
 */
final class PostgresMcpOAuthRepository implements McpOAuthRepository {
    private const CODE = 'client_id, principal_id, fingerprint, redirect_uri, code_challenge, resource, extract(epoch FROM expires_at)::bigint AS expires';
    private const TOKEN = 'client_id, principal_id, fingerprint, resource, extract(epoch FROM expires_at)::bigint AS expires';

    public function __construct(private readonly PostgresLink $db) {}

    public function addClient(string $id, string $name, array $redirects): void {
        $this->db->execute('INSERT INTO mcp_clients (id, name, redirect_uris) VALUES (?, ?, ?::jsonb)', [$id, $name, json_encode($redirects, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)]);
    }

    public function client(string $id): ?array {
        $row = $this->db->execute('SELECT id, name, redirect_uris FROM mcp_clients WHERE id = ?', [$id])->fetchRow();
        if ($row === null) {
            return null;
        }
        /** @var mixed $uris */
        $uris = json_decode(self::text($row['redirect_uris'] ?? null), true);
        return ['id' => self::text($row['id'] ?? null), 'name' => self::text($row['name'] ?? null), 'redirects' => is_array($uris) ? array_values(array_filter($uris, 'is_string')) : []];
    }

    public function useClient(string $id): void {
        $this->db->execute('UPDATE mcp_clients SET used_at = now() WHERE id = ?', [$id]);
    }

    public function clientsSince(int $seconds): int {
        $row = $this->db->execute('SELECT count(*) AS n FROM mcp_clients WHERE created_at > now() - make_interval(secs => ?)', [$seconds])->fetchRow();
        return self::int($row['n'] ?? null);
    }

    public function pruneClients(): int {
        $this->db->execute('DELETE FROM mcp_logins WHERE expires_at < now()');
        $this->db->execute('DELETE FROM mcp_codes WHERE expires_at < now()');
        $this->db->execute('DELETE FROM mcp_tokens WHERE expires_at < now()');
        return $this->db->execute("DELETE FROM mcp_clients WHERE used_at IS NULL AND created_at < now() - interval '1 day'")->getRowCount() ?? 0;
    }

    public function addLogin(string $nonce, string $clientId, string $redirect, string $state, string $challenge, string $resource, int $expiresAt): void {
        $this->db->execute(
            'INSERT INTO mcp_logins (nonce, client_id, redirect_uri, state, code_challenge, resource, expires_at) VALUES (?, ?, ?, ?, ?, ?, to_timestamp(?))',
            [$nonce, $clientId, $redirect, $state, $challenge, $resource, $expiresAt],
        );
    }

    public function login(string $nonce): ?array {
        $row = $this->db->execute(
            'SELECT client_id, redirect_uri, state, code_challenge, resource, fingerprint, extract(epoch FROM expires_at)::bigint AS expires FROM mcp_logins WHERE nonce = ? AND expires_at > now()',
            [$nonce],
        )->fetchRow();
        if ($row === null) {
            return null;
        }
        $fingerprint = $row['fingerprint'] ?? null;
        return [
            'clientId' => self::text($row['client_id'] ?? null),
            'redirect' => self::text($row['redirect_uri'] ?? null),
            'state' => self::text($row['state'] ?? null),
            'challenge' => self::text($row['code_challenge'] ?? null),
            'resource' => self::text($row['resource'] ?? null),
            'fingerprint' => is_string($fingerprint) ? $fingerprint : null,
            'expiresAt' => self::int($row['expires'] ?? null),
        ];
    }

    public function bindLogin(string $nonce, string $fingerprint): void {
        $this->db->execute('UPDATE mcp_logins SET fingerprint = ? WHERE nonce = ?', [$fingerprint, $nonce]);
    }

    public function dropLogin(string $nonce): void {
        $this->db->execute('DELETE FROM mcp_logins WHERE nonce = ?', [$nonce]);
    }

    public function addCode(string $hash, array $code): void {
        $this->db->execute(
            'INSERT INTO mcp_codes (hash, client_id, principal_id, fingerprint, redirect_uri, code_challenge, resource, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?, to_timestamp(?))',
            [$hash, $code['clientId'], $code['principal'], $code['fingerprint'], $code['redirect'], $code['challenge'], $code['resource'], $code['expiresAt']],
        );
    }

    public function takeCode(string $hash): ?array {
        $row = $this->db->execute('DELETE FROM mcp_codes WHERE hash = ? RETURNING ' . self::CODE, [$hash])->fetchRow();
        if ($row === null || self::int($row['expires'] ?? null) <= time()) {
            return null;
        }
        return [
            'clientId' => self::text($row['client_id'] ?? null),
            'principal' => self::int($row['principal_id'] ?? null),
            'fingerprint' => self::text($row['fingerprint'] ?? null),
            'redirect' => self::text($row['redirect_uri'] ?? null),
            'challenge' => self::text($row['code_challenge'] ?? null),
            'resource' => self::text($row['resource'] ?? null),
            'expiresAt' => self::int($row['expires'] ?? null),
        ];
    }

    public function addToken(string $hash, string $kind, array $token): void {
        $this->db->execute(
            'INSERT INTO mcp_tokens (hash, kind, client_id, principal_id, fingerprint, resource, expires_at) VALUES (?, ?, ?, ?, ?, ?, to_timestamp(?))',
            [$hash, $kind, $token['clientId'], $token['principal'], $token['fingerprint'], $token['resource'], $token['expiresAt']],
        );
    }

    public function token(string $hash, string $kind): ?array {
        return self::tokenOf($this->db->execute('SELECT ' . self::TOKEN . ' FROM mcp_tokens WHERE hash = ? AND kind = ? AND expires_at > now()', [$hash, $kind])->fetchRow());
    }

    public function takeToken(string $hash, string $kind): ?array {
        $token = self::tokenOf($this->db->execute('DELETE FROM mcp_tokens WHERE hash = ? AND kind = ? RETURNING ' . self::TOKEN, [$hash, $kind])->fetchRow());
        return $token === null || $token['expiresAt'] <= time() ? null : $token;
    }

    public function dropTokensOf(string $fingerprint): int {
        return $this->db->execute('DELETE FROM mcp_tokens WHERE fingerprint = ?', [$fingerprint])->getRowCount() ?? 0;
    }

    /**
     * @param array<string, mixed>|null $row
     * @return McpToken|null
     */
    private static function tokenOf(?array $row): ?array {
        if ($row === null) {
            return null;
        }
        return [
            'clientId' => self::text($row['client_id'] ?? null),
            'principal' => self::int($row['principal_id'] ?? null),
            'fingerprint' => self::text($row['fingerprint'] ?? null),
            'resource' => self::text($row['resource'] ?? null),
            'expiresAt' => self::int($row['expires'] ?? null),
        ];
    }

    private static function text(mixed $value): string {
        return is_string($value) ? $value : '';
    }

    private static function int(mixed $value): int {
        return is_int($value) ? $value : (is_string($value) && ctype_digit($value) ? (int) $value : 0);
    }
}
