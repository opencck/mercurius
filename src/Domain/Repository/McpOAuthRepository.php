<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

/**
 * Clients of OAuth of the MCP entrance, their sign-ins in progress, one-time codes and tokens. Codes and tokens are
 * kept as sha256 only; what has expired is not given back.
 *
 * spec: brief/network.md#как-устроен-вход-mcp
 *
 * @psalm-type McpClient = array{id: string, name: string, redirects: list<string>}
 * @psalm-type McpLogin = array{clientId: string, redirect: string, state: string, challenge: string, resource: string, fingerprint: ?string, expiresAt: int}
 * @psalm-type McpCode = array{clientId: string, principal: int, fingerprint: string, redirect: string, challenge: string, resource: string, expiresAt: int}
 * @psalm-type McpToken = array{clientId: string, principal: int, fingerprint: string, resource: string, expiresAt: int}
 */
interface McpOAuthRepository {
    /** @param list<string> $redirects */
    public function addClient(string $id, string $name, array $redirects): void;

    /** @return McpClient|null */
    public function client(string $id): ?array;

    /** The client got a code: it is kept past the day of unused clients. */
    public function useClient(string $id): void;

    /** How many clients registered in the last $seconds. */
    public function clientsSince(int $seconds): int;

    /** Removes the clients that never got a code and are older than a day; how many. */
    public function pruneClients(): int;

    public function addLogin(string $nonce, string $clientId, string $redirect, string $state, string $challenge, string $resource, int $expiresAt): void;

    /** @return McpLogin|null */
    public function login(string $nonce): ?array;

    /** The key that signed the phrase of the sign-in: waiting for the owner, the page asks again by it. */
    public function bindLogin(string $nonce, string $fingerprint): void;

    public function dropLogin(string $nonce): void;

    /** @param McpCode $code */
    public function addCode(string $hash, array $code): void;

    /**
     * The code, taken away in the same step: a second take gets nothing.
     *
     * @return McpCode|null
     */
    public function takeCode(string $hash): ?array;

    /** @param McpToken $token */
    public function addToken(string $hash, string $kind, array $token): void;

    /** @return McpToken|null */
    public function token(string $hash, string $kind): ?array;

    /**
     * The token, taken away in the same step (a refresh token is used once).
     *
     * @return McpToken|null
     */
    public function takeToken(string $hash, string $kind): ?array;

    /** Removes every token of a key; how many. */
    public function dropTokensOf(string $fingerprint): int;
}
