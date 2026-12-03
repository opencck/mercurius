<?php

declare(strict_types=1);

namespace OpenCCK\App\Mcp\Http;

use Closure;
use Mercurius\Peer\AgentIdentity;
use OpenCCK\Domain\Repository\McpOAuthRepository;
use Psr\Log\LoggerInterface;

/**
 * The authorization server of the MCP entrance. A client of Claude registers itself (DCR, public, PKCE S256), the
 * sign-in page proves the key of an agent with a signature, and a key the owner has let in gets a code, then tokens.
 * The tokens stand only while the key stays let in: every check asks who the key is now.
 *
 * spec: brief/network.md#как-устроен-вход-mcp
 * spec: brief/network.md#требования-клиентов-claude-к-входу
 * ref: references/hermes-agent/evals/desktop_mcp_oauth/backend_http_fixture.py@e96221fa:L62-L114 — the metadata,
 *      the S256 check of the code and the token answer; here codes and tokens are kept as hashes, a code and a refresh
 *      token are used once, and the user is an agent proving its key instead of a password.
 *
 * @psalm-import-type McpLogin from McpOAuthRepository
 * @psalm-type Step = array{status: 'login'|'redirect'|'wait'|'error', nonce: string, client: string, url: string, error: string}
 */
final class McpOAuth {
    public const SCOPE = 'mcp';
    private const LOGIN_TTL = 600;
    private const CODE_TTL = 60;
    private const ACCESS_TTL = 3600;
    private const REFRESH_TTL = 30 * 86400;
    private const CLIENTS_PER_HOUR = 20;
    private const REDIRECTS_MAX = 5;
    private const TRIES_PER_MINUTE = 10;
    private const BAD_TOKENS = 5;
    private const PAUSE = 900;
    private const ADDRESSES_MAX = 10000;

    private readonly string $resource;
    /** @var array<string, list<int>> address → times of sign-in tries in the last minute */
    private array $tries = [];
    /** @var array<string, array{bad: int, until: int}> address → wrong entrance tokens and the pause they earned */
    private array $bad = [];
    private ?LoggerInterface $log = null;

    /**
     * @param Closure(string): ?int $principalOf the agent a key fingerprint is let in as, now
     * @param Closure(string, string): string $knock asks the owner to let a new key in (fingerprint, name)
     * @param Closure(string): bool $entrance whether a token is the entrance token of A2A
     * @param Closure(): int $now
     */
    public function __construct(
        private readonly McpOAuthRepository $store,
        private readonly string $base,
        private readonly Closure $principalOf,
        private readonly Closure $knock,
        private readonly Closure $entrance,
        private readonly Closure $now,
    ) {
        $this->resource = $base . '/mcp';
    }

    /** The journal of sign-ins: who, from where, with what outcome; never a code, a token or the entrance token. */
    public function useLog(LoggerInterface $log): void {
        $this->log = $log;
    }

    /** The address of this instance, the one a sign-in is signed for. */
    public function base(): string {
        return $this->base;
    }

    /** @return array<string, mixed> */
    public function metadataResource(): array {
        return ['resource' => $this->resource, 'authorization_servers' => [$this->base], 'scopes_supported' => [self::SCOPE], 'bearer_methods_supported' => ['header']];
    }

    /** @return array<string, mixed> */
    public function metadataServer(): array {
        return [
            'issuer' => $this->base,
            'authorization_endpoint' => $this->base . '/mcp/authorize',
            'token_endpoint' => $this->base . '/mcp/token',
            'registration_endpoint' => $this->base . '/mcp/register',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'code_challenge_methods_supported' => ['S256'],
            'scopes_supported' => [self::SCOPE],
        ];
    }

    /** The WWW-Authenticate of a 401: where a client finds how to sign in. */
    public function challenge(): string {
        return 'Bearer resource_metadata="' . $this->base . '/.well-known/oauth-protected-resource/mcp", scope="' . self::SCOPE . '"';
    }

    /**
     * Whether the setting MCP_HTTP leaves the entrance on: on unless it says off.
     *
     * spec: brief/network.md#вход-mcp-по-http-oauth-с-подписью-ключом — on by default
     */
    public static function switchedOn(string $setting): bool {
        return strtolower(trim($setting)) !== 'off';
    }

    /**
     * Dynamic registration (RFC 7591) of a public client.
     *
     * @param array<array-key, mixed> $body
     * @return array{int, array<string, mixed>}
     */
    public function register(array $body): array {
        $this->store->pruneClients();
        if ($this->store->clientsSince(3600) >= self::CLIENTS_PER_HOUR) {
            return [429, ['error' => 'too_many_requests', 'error_description' => 'Too many clients registered in the last hour']];
        }
        $redirects = $body['redirect_uris'] ?? null;
        if (!is_array($redirects) || $redirects === [] || count($redirects) > self::REDIRECTS_MAX) {
            return [400, ['error' => 'invalid_redirect_uri', 'error_description' => 'One to five redirect URIs are needed']];
        }
        $list = [];
        foreach ($redirects as $redirect) {
            if (!is_string($redirect) || !self::allowedRedirect($redirect)) {
                return [400, ['error' => 'invalid_redirect_uri', 'error_description' => 'Only the callback of Claude or of this computer is allowed']];
            }
            $list[] = $redirect;
        }
        $name = self::clean(self::field($body, 'client_name'));
        $id = 'mcp-' . bin2hex(random_bytes(16));
        $this->store->addClient($id, $name, $list);
        return [201, [
            'client_id' => $id,
            'client_id_issued_at' => ($this->now)(),
            'client_name' => $name,
            'redirect_uris' => $list,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ]];
    }

    /**
     * The start of a sign-in. Until the client and its redirect are known an error is shown on the page itself;
     * after that errors go back to the client by its redirect.
     *
     * @param array<array-key, mixed> $query
     * @return Step
     */
    public function authorize(array $query, string $address = ''): array {
        if ($this->paused($address, ($this->now)())) {
            $this->log?->notice('MCP sign-in refused: too many tries', ['address' => $address]);
            return self::step('error', error: 'paused');
        }
        $clientId = self::field($query, 'client_id');
        $client = $clientId === '' ? null : $this->store->client($clientId);
        $redirect = self::field($query, 'redirect_uri');
        if ($client === null) {
            return self::step('error', error: 'unknown_client');
        }
        if ($redirect === '' && count($client['redirects']) === 1) {
            $redirect = $client['redirects'][0];
        }
        if (!self::registered($redirect, $client['redirects'])) {
            return self::step('error', error: 'unknown_redirect');
        }
        $state = self::field($query, 'state');
        $fail = static fn(string $error): array => self::step('redirect', url: self::withQuery($redirect, ['error' => $error] + ($state === '' ? [] : ['state' => $state])));
        if (self::field($query, 'response_type') !== 'code') {
            return $fail('unsupported_response_type');
        }
        $challenge = self::field($query, 'code_challenge');
        if (self::field($query, 'code_challenge_method') !== 'S256' || preg_match('~^[A-Za-z0-9_-]{43,128}\z~', $challenge) !== 1) {
            return $fail('invalid_request');
        }
        $resource = self::field($query, 'resource');
        if ($resource !== '' && rtrim($resource, '/') !== $this->resource) {
            return $fail('invalid_target');
        }
        if (strlen($state) > 512) {
            return $fail('invalid_request');
        }
        $nonce = bin2hex(random_bytes(16));
        $this->store->addLogin($nonce, $client['id'], $redirect, $state, $challenge, $this->resource, ($this->now)() + self::LOGIN_TTL);
        // the name is the client's own word; the host is where the code really goes
        $host = self::httpsHost($redirect) ?? 'localhost';
        return self::step('login', nonce: $nonce, client: $client['name'] . ' (' . $host . ')');
    }

    /**
     * The page has signed the sign-in with the key of an agent.
     *
     * @param string $spki base64 of the DER public key
     * @param string $signature base64 of r||s, as WebCrypto gives it
     * @return Step
     */
    public function signIn(string $nonce, #[\SensitiveParameter] string $entranceToken, string $spki, string $signature, string $name, string $address): array {
        $now = ($this->now)();
        $refuse = function (string $error, string $client = '', string $fingerprint = '') use ($address): array {
            $this->log?->notice('MCP sign-in refused: ' . $error, ['address' => $address, 'client' => $client, 'fingerprint' => $fingerprint]);
            return self::step('error', error: $error);
        };
        if ($this->paused($address, $now)) {
            return $refuse('paused');
        }
        $login = $this->store->login($nonce);
        if ($login === null) {
            return $refuse('expired');
        }
        if (!($this->entrance)($entranceToken)) {
            $this->wrongToken($address, $now);
            return $refuse('bad_token', $login['clientId']);
        }
        unset($this->bad[$address]);
        $der = base64_decode($spki, true);
        $pem = $der === false || strlen($der) > 512 ? '' : "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
        $fingerprint = $pem === '' ? null : AgentIdentity::fingerprintOf($pem);
        if ($fingerprint === null) {
            return $refuse('bad_key', $login['clientId']);
        }
        $raw = base64_decode($signature, true);
        $signed = $raw === false ? null : LoginSignature::der($raw);
        if ($signed === null || !AgentIdentity::verify($pem, LoginSignature::data($nonce, $this->base, $login['clientId']), base64_encode($signed))) {
            return $refuse('bad_signature', $login['clientId'], $fingerprint);
        }
        $this->store->bindLogin($nonce, $fingerprint);
        $login['fingerprint'] = $fingerprint;
        $principal = ($this->principalOf)($fingerprint);
        if ($principal === null) {
            $name = self::clean($name);
            if ($name === '') {
                $name = ($this->store->client($login['clientId'])['name'] ?? '') ?: 'MCP';
            }
            ($this->knock)($fingerprint, $name);
            $this->log?->notice('MCP sign-in waits for the owner: an unknown key', ['address' => $address, 'client' => $login['clientId'], 'fingerprint' => $fingerprint]);
            return self::step('wait');
        }
        return $this->finish($nonce, $login, $principal);
    }

    /**
     * Whether the owner has let in the key a sign-in waits for.
     *
     * @return Step
     */
    public function waitState(string $nonce): array {
        $login = $this->store->login($nonce);
        if ($login === null) {
            return self::step('error', error: 'expired');
        }
        $principal = $login['fingerprint'] === null ? null : ($this->principalOf)($login['fingerprint']);
        return $principal === null ? self::step('wait') : $this->finish($nonce, $login, $principal);
    }

    /**
     * The token endpoint: a code or a refresh token for a new pair. Both are used once.
     *
     * @param array<array-key, mixed> $form
     * @return array{int, array<string, mixed>}
     */
    public function token(array $form): array {
        $grant = self::field($form, 'grant_type');
        $clientId = self::field($form, 'client_id');
        $resource = self::field($form, 'resource');
        if ($grant === 'authorization_code') {
            $code = $this->store->takeCode(self::hash(self::field($form, 'code')));
            if (
                $code === null
                || $clientId !== $code['clientId']
                || self::field($form, 'redirect_uri') !== $code['redirect']
                || !hash_equals($code['challenge'], self::s256(self::field($form, 'code_verifier')))
                || ($resource !== '' && rtrim($resource, '/') !== $code['resource'])
                || ($this->principalOf)($code['fingerprint']) !== $code['principal']
            ) {
                return $this->invalidGrant($grant, $clientId);
            }
            return $this->pair($code['clientId'], $code['principal'], $code['fingerprint']);
        }
        if ($grant === 'refresh_token') {
            $token = $this->store->takeToken(self::hash(self::field($form, 'refresh_token')), 'refresh');
            if (
                $token === null
                || ($clientId !== '' && $clientId !== $token['clientId'])
                || ($resource !== '' && rtrim($resource, '/') !== $token['resource'])
                || ($this->principalOf)($token['fingerprint']) !== $token['principal']
            ) {
                return $this->invalidGrant($grant, $clientId);
            }
            return $this->pair($token['clientId'], $token['principal'], $token['fingerprint']);
        }
        return [400, ['error' => 'unsupported_grant_type']];
    }

    /**
     * Who an Authorization header is: the agent and its key, while the key stays let in.
     *
     * @return array{principal: int, fingerprint: string}|null
     */
    public function bearer(string $header): ?array {
        if (preg_match('#^Bearer\s+([A-Za-z0-9._~+/-]+=*)\s*\z#i', $header, $match) !== 1) {
            return null;
        }
        $token = $this->store->token(self::hash($match[1]), 'access');
        if ($token === null || $token['resource'] !== $this->resource || ($this->principalOf)($token['fingerprint']) !== $token['principal']) {
            return null;
        }
        return ['principal' => $token['principal'], 'fingerprint' => $token['fingerprint']];
    }

    /**
     * @param McpLogin $login
     * @return Step
     */
    private function finish(string $nonce, array $login, int $principal): array {
        $code = bin2hex(random_bytes(32));
        $this->store->dropLogin($nonce);
        $this->log?->info('MCP sign-in done', ['client' => $login['clientId'], 'principal' => $principal, 'fingerprint' => (string) $login['fingerprint']]);
        $this->store->useClient($login['clientId']);
        $this->store->addCode(self::hash($code), [
            'clientId' => $login['clientId'],
            'principal' => $principal,
            'fingerprint' => (string) $login['fingerprint'],
            'redirect' => $login['redirect'],
            'challenge' => $login['challenge'],
            'resource' => $login['resource'],
            'expiresAt' => ($this->now)() + self::CODE_TTL,
        ]);
        return self::step('redirect', url: self::withQuery($login['redirect'], ['code' => $code] + ($login['state'] === '' ? [] : ['state' => $login['state']])));
    }

    /** @return array{int, array<string, mixed>} */
    private function pair(string $clientId, int $principal, string $fingerprint): array {
        $now = ($this->now)();
        $access = bin2hex(random_bytes(32));
        $refresh = bin2hex(random_bytes(32));
        $token = ['clientId' => $clientId, 'principal' => $principal, 'fingerprint' => $fingerprint, 'resource' => $this->resource];
        $this->store->addToken(self::hash($access), 'access', $token + ['expiresAt' => $now + self::ACCESS_TTL]);
        $this->store->addToken(self::hash($refresh), 'refresh', $token + ['expiresAt' => $now + self::REFRESH_TTL]);
        return [200, ['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => self::ACCESS_TTL, 'refresh_token' => $refresh, 'scope' => self::SCOPE]];
    }

    /** Ten tries a minute from an address, and a pause after five wrong entrance tokens. */
    private function paused(string $address, int $now): bool {
        if (count($this->tries) > self::ADDRESSES_MAX || count($this->bad) > self::ADDRESSES_MAX) {
            $this->tries = [];
            $this->bad = array_filter($this->bad, static fn(array $b): bool => $b['until'] > $now);
        }
        $bad = $this->bad[$address] ?? null;
        if ($bad !== null && $bad['until'] > $now) {
            return true;
        }
        if ($bad !== null && $bad['until'] !== 0) {
            unset($this->bad[$address]);
        }
        $tries = array_values(array_filter($this->tries[$address] ?? [], static fn(int $t): bool => $t > $now - 60));
        $tries[] = $now;
        $this->tries[$address] = $tries;
        return count($tries) > self::TRIES_PER_MINUTE;
    }

    private function wrongToken(string $address, int $now): void {
        $bad = ($this->bad[$address] ?? ['bad' => 0, 'until' => 0])['bad'] + 1;
        $this->bad[$address] = ['bad' => $bad, 'until' => $bad >= self::BAD_TOKENS ? $now + self::PAUSE : 0];
    }

    /**
     * A web client's callback over https (Claude, Grok and others), or a loopback address of this computer (Claude Code
     * listens there on any port). Any https host is taken: the owner chose it, the page names the host the code goes to,
     * and a new key still waits for the owner.
     *
     * spec: brief/network.md#требования-клиентов-claude-к-входу — any https callback, not only Claude's
     */
    private static function allowedRedirect(string $uri): bool {
        return self::loopback($uri) !== null || self::httpsHost($uri) !== null;
    }

    /** The host of an https redirect without a user, a fragment, spaces or control characters; null otherwise. */
    private static function httpsHost(string $uri): ?string {
        if (strlen($uri) > 512 || preg_match('~[\x00-\x20\x7f]~', $uri) === 1) {
            return null;
        }
        $parts = parse_url($uri);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['fragment'])) {
            return null;
        }
        $host = $parts['host'] ?? '';
        return $host === '' ? null : $host . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /**
     * A loopback redirect without its port, or null when the address is not one. A redirect goes into a header, so
     * control characters and spaces are not taken.
     */
    private static function loopback(string $uri): ?string {
        if (strlen($uri) > 512 || preg_match('~[\x00-\x20\x7f]~', $uri) === 1) {
            return null;
        }
        $parts = parse_url($uri);
        $host = is_array($parts) ? ($parts['host'] ?? '') : '';
        if (
            !is_array($parts)
            || ($parts['scheme'] ?? '') !== 'http'
            || !in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)
            || isset($parts['user'])
            || isset($parts['fragment'])
        ) {
            return null;
        }
        return 'http://' . $host . ($parts['path'] ?? '') . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    /**
     * Whether a redirect is one the client registered: exactly, or for a loopback address on any port (RFC 8252 §7.3).
     *
     * @param list<string> $redirects
     */
    private static function registered(string $redirect, array $redirects): bool {
        if (in_array($redirect, $redirects, true)) {
            return true;
        }
        $bare = self::loopback($redirect);
        if ($bare === null) {
            return false;
        }
        foreach ($redirects as $known) {
            if (self::loopback($known) === $bare) {
                return true;
            }
        }
        return false;
    }

    /**
     * One shape for every answer of a sign-in: what does not apply is empty.
     *
     * @param 'login'|'redirect'|'wait'|'error' $status
     * @return Step
     */
    private static function step(string $status, string $nonce = '', string $client = '', string $url = '', string $error = ''): array {
        return ['status' => $status, 'nonce' => $nonce, 'client' => $client, 'url' => $url, 'error' => $error];
    }

    /** @return array{int, array<string, mixed>} */
    private function invalidGrant(string $grant, string $clientId): array {
        $this->log?->notice('MCP token refused', ['grant' => $grant, 'client' => $clientId]);
        return [400, ['error' => 'invalid_grant']];
    }

    /** @param array<array-key, mixed> $from */
    private static function field(array $from, string $key): string {
        return isset($from[$key]) && is_string($from[$key]) ? $from[$key] : '';
    }

    private static function s256(string $verifier): string {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    private static function hash(string $secret): string {
        return hash('sha256', $secret);
    }

    /** A name to show: no control characters, at most 64 characters. */
    private static function clean(string $name): string {
        return mb_substr(trim((string) preg_replace('~[\p{C}]+~u', ' ', $name)), 0, 64);
    }

    /** @param array<string, string> $params */
    private static function withQuery(string $url, array $params): string {
        return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }
}
