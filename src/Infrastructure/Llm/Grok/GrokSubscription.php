<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Llm\Grok;

use Amp\Cancellation;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\Request;
use Closure;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\LlmException;
use OpenCCK\App\Vault\Vault;
use OpenCCK\Domain\Entity\Member;
use SensitiveParameter;
use Throwable;

use function Amp\delay;

/**
 * The owner's SuperGrok (X Premium+) subscription as a model provider: a sign-in by a device code at auth.x.ai — the
 * owner opens a page and confirms a code there, the agent never sees a password — its tokens kept in the vault, the
 * access token refreshed an hour before it ends. The client id and the scope are the ones Hermes uses (the owner's
 * rule: where Hermes takes the identifier of another client, the same is taken); the agent names itself by its user
 * agent.
 *
 * spec: brief/models.md#подписка-supergrok
 *
 * ref: references/hermes-agent/hermes_cli/auth_constants.py@e96221fa:L93-L101 (XAI_OAUTH_*) — issuer, discovery, client
 *      id, scope, device endpoint, the refresh an hour early
 * ref: references/hermes-agent/hermes_cli/auth_xai.py@e96221fa:L195-L232 (_xai_url_problem, _xai_validate_oauth_endpoint)
 *      — an endpoint of the discovery must be HTTPS on x.ai, or a planted one would receive the refresh token
 * ref: references/hermes-agent/hermes_cli/auth_xai.py@e96221fa:L300-L351 (refresh_xai_oauth_pure) — the refresh; a 403
 *      is a tier that is not allowed the API, not a lost sign-in
 * ref: references/hermes-agent/hermes_cli/auth_xai.py@e96221fa:L504-L584 and auth_device_flow.py@e96221fa:L349-L406
 *      (_poll_device_token_generic) — the device code and the polling: pending waits, slow_down adds a second
 */
final class GrokSubscription {
    public const ISSUER = 'https://auth.x.ai';
    public const CLIENT_ID = 'b1a00492-073a-47ea-816f-4c329264a828';
    public const SCOPE = 'openid profile email offline_access grok-cli:access api:access';
    public const VAULT_NAME = 'grok-oauth';
    private const DEVICE_GRANT = 'urn:ietf:params:oauth:grant-type:device_code';
    private const REFRESH_SKEW = 3600;
    private const MAX_WAIT = 900;

    /** @param Closure(): ?Member $agentOwner the owner holds the tokens in the vault */
    public function __construct(
        private readonly HttpClient $http,
        private readonly Vault $vault,
        private readonly Closure $agentOwner,
        /** the share of a polling interval that is waited: 1 in use, less where the clock of a test must not be held */
        private readonly float $pace = 1.0,
    ) {}

    public function signedIn(): bool {
        return $this->tokens() !== null;
    }

    /**
     * The first step: a page and a code for the owner.
     *
     * @return array{url: string, code: string, device: string, interval: int, expires: int, endpoint: string}
     */
    public function start(?Cancellation $cancellation = null): array {
        $endpoint = $this->discovery($cancellation);
        $data = $this->post(self::ISSUER . '/oauth2/device/code', ['client_id' => self::CLIENT_ID, 'scope' => self::SCOPE], $cancellation);
        $code = self::text($data, 'user_code');
        $device = self::text($data, 'device_code');
        $url = self::text($data, 'verification_uri_complete') ?: self::text($data, 'verification_uri');
        if ($code === '' || $device === '' || self::urlProblem($url) !== null) {
            throw new LlmException(ErrorKind::Auth, 'xAI did not give a device code');
        }
        return [
            'url' => $url,
            'code' => $code,
            'device' => $device,
            'interval' => max(1, self::number($data, 'interval', 5)),
            'expires' => min(self::MAX_WAIT, max(60, self::number($data, 'expires_in', self::MAX_WAIT))),
            'endpoint' => $endpoint,
        ];
    }

    /**
     * Waits until the owner confirms the code, then keeps the tokens.
     *
     * @param array{url: string, code: string, device: string, interval: int, expires: int, endpoint: string} $device
     */
    public function finish(array $device, ?Cancellation $cancellation = null): void {
        $deadline = time() + $device['expires'];
        $interval = $device['interval'];
        while (time() < $deadline) {
            delay((float) $interval * $this->pace, cancellation: $cancellation);
            [$status, $data] = $this->exchange($device['endpoint'], ['grant_type' => self::DEVICE_GRANT, 'client_id' => self::CLIENT_ID, 'device_code' => $device['device']], $cancellation);
            if ($status === 200) {
                $this->keep($data, null, $device['endpoint']);
                return;
            }
            $error = self::text($data, 'error');
            if ($error === 'authorization_pending') {
                continue;
            }
            if ($error === 'slow_down') {
                $interval = min(30, $interval + 1);
                continue;
            }
            if ($data === [] && ($status === 408 || $status === 429 || $status >= 500)) {
                // the edge of xAI is busy: the owner may still be confirming
                $interval = min(60, $interval * 2);
                continue;
            }
            throw new LlmException(ErrorKind::Auth, sprintf('xAI sign-in answered %s', $error !== '' ? $error : 'HTTP ' . $status), $status);
        }
        throw new LlmException(ErrorKind::Auth, 'xAI sign-in was not finished in time');
    }

    public function signOut(): bool {
        $agentOwner = ($this->agentOwner)();
        return $agentOwner !== null && $this->vault->remove(self::VAULT_NAME, $agentOwner);
    }

    /** The access token, refreshed when it ends within an hour. */
    public function accessToken(?Cancellation $cancellation = null): string {
        $tokens = $this->tokens() ?? throw new LlmException(ErrorKind::Auth, 'SuperGrok is not signed in: the owner runs /grok login');
        if (self::expires($tokens['access']) > time() + self::REFRESH_SKEW) {
            return $tokens['access'];
        }
        [$status, $data] = $this->exchange($tokens['endpoint'], ['grant_type' => 'refresh_token', 'client_id' => self::CLIENT_ID, 'refresh_token' => $tokens['refresh']], $cancellation);
        if ($status === 403) {
            // a tier the API is not allowed for: signing in again does not change it
            throw new LlmException(ErrorKind::Auth, 'xAI refused the API to this subscription (HTTP 403): its tier is not allowed the API', 403);
        }
        if ($status !== 200) {
            throw new LlmException(ErrorKind::Auth, sprintf('xAI token refresh answered HTTP %d: the owner runs /grok login again', $status), $status);
        }
        return $this->keep($data, $tokens['refresh'], $tokens['endpoint']);
    }

    /** The end of a token by its "exp" claim; 0 — unknown (an opaque token), so it is refreshed. */
    public static function expires(#[SensitiveParameter] string $token): int {
        $parts = explode('.', $token);
        $payload = count($parts) === 3 ? base64_decode(strtr($parts[1], '-_', '+/'), false) : false;
        /** @var mixed $exp */
        $exp = is_string($payload) ? (self::json($payload)['exp'] ?? null) : null;
        return is_int($exp) ? $exp : 0;
    }

    /**
     * What is wrong with an endpoint: null when it is HTTPS on x.ai or a subdomain of it.
     */
    public static function urlProblem(string $url): ?string {
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https') {
            return 'scheme';
        }
        $host = strtolower($parts['host'] ?? '');
        if ($host === '') {
            return 'host';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'userinfo';
        }
        return $host === 'x.ai' || str_ends_with($host, '.x.ai') ? null : 'origin';
    }

    /** The token endpoint, from the OpenID discovery of xAI, refused unless it is on x.ai. */
    private function discovery(?Cancellation $cancellation): string {
        $request = new Request(self::ISSUER . '/.well-known/openid-configuration', 'GET');
        $request->setHeader('accept', 'application/json');
        try {
            $response = $this->http->request($request, $cancellation);
            $data = self::json($response->getBody()->buffer($cancellation));
        } catch (Throwable $e) {
            throw new LlmException(ErrorKind::Network, 'xAI sign-in is not reachable: ' . (new \ReflectionClass($e))->getShortName());
        }
        $endpoint = self::text($data, 'token_endpoint');
        if ($response->getStatus() !== 200 || self::urlProblem($endpoint) !== null) {
            throw new LlmException(ErrorKind::Auth, 'xAI discovery gave no token endpoint on x.ai');
        }
        return $endpoint;
    }

    /** @return array{access: string, refresh: string, endpoint: string}|null */
    private function tokens(): ?array {
        $agentOwner = ($this->agentOwner)();
        $kept = $agentOwner === null ? null : $this->vault->reveal(self::VAULT_NAME, $agentOwner);
        $data = $kept === null ? [] : self::json($kept);
        $access = self::text($data, 'access');
        $refresh = self::text($data, 'refresh');
        $endpoint = self::text($data, 'endpoint');
        // a kept endpoint is checked again: a changed record must not send the refresh token elsewhere
        return $access === '' || $refresh === '' || self::urlProblem($endpoint) !== null ? null : ['access' => $access, 'refresh' => $refresh, 'endpoint' => $endpoint];
    }

    /**
     * @param array<array-key, mixed> $tokens
     * @return string the access token kept
     */
    private function keep(array $tokens, ?string $refresh, string $endpoint): string {
        $access = self::text($tokens, 'access_token');
        $next = self::text($tokens, 'refresh_token') ?: ($refresh ?? '');
        if ($access === '' || $next === '') {
            throw new LlmException(ErrorKind::Auth, 'xAI gave no token');
        }
        $agentOwner = ($this->agentOwner)() ?? throw new LlmException(ErrorKind::Auth, 'No owner to keep the SuperGrok tokens');
        $this->vault->remove(self::VAULT_NAME, $agentOwner);
        $this->vault->put(self::VAULT_NAME, 'token', json_encode(['access' => $access, 'refresh' => $next, 'endpoint' => $endpoint], JSON_THROW_ON_ERROR), $agentOwner);
        return $access;
    }

    /**
     * A form posted to an endpoint of xAI; the status and the JSON of the answer (empty when it is not JSON).
     *
     * @param array<string, string> $form
     * @return array{int, array<array-key, mixed>}
     */
    private function exchange(string $url, #[SensitiveParameter] array $form, ?Cancellation $cancellation): array {
        if (self::urlProblem($url) !== null) {
            throw new LlmException(ErrorKind::Auth, 'An endpoint of xAI sign-in is not on x.ai');
        }
        $request = new Request($url, 'POST', http_build_query($form));
        $request->setHeader('content-type', 'application/x-www-form-urlencoded');
        $request->setHeader('accept', 'application/json');
        try {
            $response = $this->http->request($request, $cancellation);
            $text = $response->getBody()->buffer($cancellation);
        } catch (Throwable $e) {
            throw new LlmException(ErrorKind::Network, 'xAI sign-in is not reachable: ' . (new \ReflectionClass($e))->getShortName());
        }
        return [$response->getStatus(), self::json($text)];
    }

    /**
     * @param array<string, string> $form
     * @return array<array-key, mixed>
     */
    private function post(string $url, array $form, ?Cancellation $cancellation): array {
        [$status, $data] = $this->exchange($url, $form, $cancellation);
        if ($status === 429) {
            throw new LlmException(ErrorKind::RateLimited, 'xAI limits sign-in requests now, try again in a minute', 429);
        }
        if ($status !== 200) {
            throw new LlmException(in_array($status, [400, 401, 403], true) ? ErrorKind::Auth : ErrorKind::Server, sprintf('xAI sign-in answered HTTP %d', $status), $status);
        }
        return $data;
    }

    /** @param array<array-key, mixed> $data */
    private static function text(array $data, string $key): string {
        /** @var mixed $value */
        $value = $data[$key] ?? null;
        return is_string($value) ? $value : '';
    }

    /** @param array<array-key, mixed> $data */
    private static function number(array $data, string $key, int $default): int {
        /** @var mixed $value */
        $value = $data[$key] ?? null;
        return is_numeric($value) ? (int) $value : $default;
    }

    /** @return array<array-key, mixed> */
    private static function json(string $text): array {
        try {
            /** @var mixed $data */
            $data = json_decode($text, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        return is_array($data) ? $data : [];
    }
}
