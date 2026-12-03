<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Repository\McpOAuthRepository;

/**
 * The storage of the MCP entrance in memory, with a clock the test moves.
 *
 * @psalm-import-type McpClient from McpOAuthRepository
 * @psalm-import-type McpLogin from McpOAuthRepository
 * @psalm-import-type McpCode from McpOAuthRepository
 * @psalm-import-type McpToken from McpOAuthRepository
 */
final class MemoryMcpOAuthRepository implements McpOAuthRepository {
    public int $now = 1_800_000_000;
    /** @var array<string, array{client: McpClient, created: int, used: bool}> */
    public array $clients = [];
    /** @var array<string, McpLogin> */
    public array $logins = [];
    /** @var array<string, McpCode> */
    public array $codes = [];
    /** @var array<string, array{kind: string, token: McpToken}> */
    public array $tokens = [];

    public function addClient(string $id, string $name, array $redirects): void {
        $this->clients[$id] = ['client' => ['id' => $id, 'name' => $name, 'redirects' => $redirects], 'created' => $this->now, 'used' => false];
    }

    public function client(string $id): ?array {
        return isset($this->clients[$id]) ? $this->clients[$id]['client'] : null;
    }

    public function useClient(string $id): void {
        if (isset($this->clients[$id])) {
            $this->clients[$id]['used'] = true;
        }
    }

    public function clientsSince(int $seconds): int {
        return count(array_filter($this->clients, fn(array $c): bool => $c['created'] > $this->now - $seconds));
    }

    public function pruneClients(): int {
        $before = count($this->clients);
        $this->clients = array_filter($this->clients, fn(array $c): bool => $c['used'] || $c['created'] >= $this->now - 86400);
        return $before - count($this->clients);
    }

    public function addLogin(string $nonce, string $clientId, string $redirect, string $state, string $challenge, string $resource, int $expiresAt): void {
        $this->logins[$nonce] = ['clientId' => $clientId, 'redirect' => $redirect, 'state' => $state, 'challenge' => $challenge, 'resource' => $resource, 'fingerprint' => null, 'expiresAt' => $expiresAt];
    }

    public function login(string $nonce): ?array {
        $login = $this->logins[$nonce] ?? null;
        return $login === null || $login['expiresAt'] <= $this->now ? null : $login;
    }

    public function bindLogin(string $nonce, string $fingerprint): void {
        if (isset($this->logins[$nonce])) {
            $this->logins[$nonce]['fingerprint'] = $fingerprint;
        }
    }

    public function dropLogin(string $nonce): void {
        unset($this->logins[$nonce]);
    }

    public function addCode(string $hash, array $code): void {
        $this->codes[$hash] = $code;
    }

    public function takeCode(string $hash): ?array {
        $code = $this->codes[$hash] ?? null;
        unset($this->codes[$hash]);
        return $code === null || $code['expiresAt'] <= $this->now ? null : $code;
    }

    public function addToken(string $hash, string $kind, array $token): void {
        $this->tokens[$hash] = ['kind' => $kind, 'token' => $token];
    }

    public function token(string $hash, string $kind): ?array {
        $row = $this->tokens[$hash] ?? null;
        return $row === null || $row['kind'] !== $kind || $row['token']['expiresAt'] <= $this->now ? null : $row['token'];
    }

    public function takeToken(string $hash, string $kind): ?array {
        $token = $this->token($hash, $kind);
        if ($token !== null) {
            unset($this->tokens[$hash]);
        }
        return $token;
    }

    public function dropTokensOf(string $fingerprint): int {
        $before = count($this->tokens);
        $this->tokens = array_filter($this->tokens, static fn(array $t): bool => $t['token']['fingerprint'] !== $fingerprint);
        return $before - count($this->tokens);
    }
}
