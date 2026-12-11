<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Amp\Http\Client\HttpClient;
use Amp\Http\Client\Request;
use Closure;
use Mercurius\Device\DeviceKey;
use OpenCCK\App\Machine\EnrollCode;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\MachineRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Sign-in of the web app through Telegram OpenID Connect, as plain navigation: no script of Telegram on the page.
 * The start binds a random one-time state to the browser's device key and to an HttpOnly cookie it sets; the return
 * from Telegram is taken only with the same cookie, so a sign-in link of someone else confirmed by a victim gives the
 * victim's account to nobody. The code is exchanged with PKCE (S256) and the bot's secret, the id_token is checked
 * (TelegramIdTokens), and the Telegram account is its `id` claim. A known active member gets a one-time code of a
 * desktop client bound to the browser's key; the browser takes it once, with the same cookie, by the id of the result
 * the return redirected it to.
 *
 * spec: brief/client-app.md#вход-в-клиентское-приложение
 * ref: references/hermes-agent/plugins/dashboard_auth/_shared.py@e96221fa:L136-L149 (pkce_login_start) — state and a
 *      S256 verifier of random bytes in base64url; here kept on the server, the cookie only names the browser
 * ref: references/hermes-agent/plugins/dashboard_auth/_shared.py@e96221fa:L163-L190 (exchange_token) — a 400 of the
 *      token endpoint is a refused code, anything else not 200 is the provider's failure; the secret goes in Basic auth
 */
final class TelegramOidc {
    public const AUTH = 'https://oauth.telegram.org/auth';
    public const TOKEN = 'https://oauth.telegram.org/token';
    public const COOKIE = 'mk_oidc';
    public const SOURCE = 'oidc';
    public const TTL = 600;
    public const MAX_LIVE = 1000;
    public const CALLBACK_PATH = '/web/telegram/callback';
    private const MAX_BODY = 4096;
    private const MAX_ANSWER = 65_536;
    private const TIMEOUT = 10.0;
    private const START_PER_ADDRESS = 10;
    private const RETURN_PER_ADDRESS = 30;
    private const PER_PERSON = 5;

    /**
     * @var array<string, array{verifier: string, nonce: string, fingerprint: string, cookie: string, created: int}>
     *      by state
     */
    private array $states = [];
    /** @var array<string, array{cookie: string, status: int, answer: array<string, mixed>, created: int}> by result id */
    private array $results = [];
    private LoginLimits $limits;

    /** @param Closure(): int $now */
    public function __construct(
        /** the bot's number: the client id of Telegram OpenID Connect */
        private readonly string $clientId,
        #[\SensitiveParameter] private readonly string $secret,
        private readonly string $appUrl,
        private readonly MemberRepository $members,
        private readonly EnrollCode $codes,
        private readonly MachineRepository $machines,
        /** the fingerprint of the server's device key: the browser pins it */
        private readonly string $instanceKey,
        private readonly TelegramIdTokens $tokens,
        private readonly HttpClient $http,
        private readonly Closure $now,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
        $this->limits = new LoginLimits();
    }

    private function redirectUri(): string {
        return rtrim($this->appUrl, '/') . self::CALLBACK_PATH;
    }

    /**
     * POST /web/telegram/oidc/start {key} → {url} and the value of the cookie to set.
     *
     * @return array{0: int, 1: array<string, mixed>, 2: ?string}
     */
    public function start(string $body, string $address): array {
        $now = ($this->now)();
        if (!$this->limits->allowed('s:' . LoginLimits::network($address), self::START_PER_ADDRESS, $now)) {
            return [429, ['error' => 'too_many'], null];
        }
        $key = self::json($body)['key'] ?? null;
        if (!is_string($key) || strlen($key) > 1000) {
            return [400, ['error' => 'bad_request'], null];
        }
        $fingerprint = DeviceKey::fingerprintOf($key);
        if ($fingerprint === null) {
            return [400, ['error' => 'bad_key'], null];
        }
        $this->forgetOld($now);
        // full: a new sign-in waits, the live ones of other people are not pushed out
        if (count($this->states) >= self::MAX_LIVE) {
            return [503, ['error' => 'busy'], null];
        }
        $state = self::random(32);
        $verifier = self::random(32);
        $nonce = self::random(16);
        $cookie = self::random(32);
        $this->states[$state] = ['verifier' => $verifier, 'nonce' => $nonce, 'fingerprint' => $fingerprint, 'cookie' => hash('sha256', $cookie), 'created' => $now];
        $url = self::AUTH . '?' . http_build_query([
            'client_id' => $this->clientId,
            'redirect_uri' => $this->redirectUri(),
            'response_type' => 'code',
            'scope' => 'openid profile',
            'state' => $state,
            'code_challenge' => self::b64(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
            'nonce' => $nonce,
        ], '', '&', PHP_QUERY_RFC3986);
        return [200, ['url' => $url], $cookie];
    }

    /**
     * GET /web/telegram/callback?code&state — the browser comes back from Telegram. A live state with the cookie of
     * its start: 303 to the web app with the id of the result; anything else: 400, and the state is burnt.
     *
     * @param array<array-key, mixed> $query
     * @return array{0: int, 1: ?string} the status and, for 303, the location
     */
    public function callback(array $query, ?string $cookie, string $address): array {
        $now = ($this->now)();
        if (!$this->limits->allowed('r:' . LoginLimits::network($address), self::RETURN_PER_ADDRESS, $now)) {
            return [429, null];
        }
        $this->forgetOld($now);
        $state = $query['state'] ?? null;
        $login = is_string($state) && preg_match('/^[A-Za-z0-9_-]{43}$/', $state) === 1 ? ($this->states[$state] ?? null) : null;
        if (!is_string($state) || $login === null) {
            return [400, null];
        }
        // one use: whatever comes next, this state is spent
        unset($this->states[$state]);
        if ($cookie === null || !hash_equals($login['cookie'], hash('sha256', $cookie))) {
            $this->logger->notice('Telegram sign-in returned without the cookie of its start');
            return [400, null];
        }
        [$status, $answer] = $this->finish($query, $login, $now);
        while (count($this->results) >= self::MAX_LIVE) {
            unset($this->results[(string) array_key_first($this->results)]);
        }
        $result = self::random(32);
        $this->results[$result] = ['cookie' => $login['cookie'], 'status' => $status, 'answer' => $answer, 'created' => $now];
        return [303, rtrim($this->appUrl, '/') . '/?login=' . $result];
    }

    /**
     * POST /web/telegram/oidc/result {result} with the cookie → {code, server_key, owner} or {error}; once. The third
     * value says whether the result was taken by this browser: only then has its cookie done its work.
     *
     * @return array{0: int, 1: array<string, mixed>, 2: bool}
     */
    public function result(string $body, ?string $cookie, string $address): array {
        $now = ($this->now)();
        if (!$this->limits->allowed('r:' . LoginLimits::network($address), self::RETURN_PER_ADDRESS, $now)) {
            return [429, ['error' => 'too_many'], false];
        }
        $this->forgetOld($now);
        $id = self::json($body)['result'] ?? null;
        $result = is_string($id) && preg_match('/^[A-Za-z0-9_-]{43}$/', $id) === 1 ? ($this->results[$id] ?? null) : null;
        if (!is_string($id) || $result === null) {
            return [400, ['error' => 'bad_request'], false];
        }
        unset($this->results[$id]);
        if ($cookie === null || !hash_equals($result['cookie'], hash('sha256', $cookie))) {
            return [400, ['error' => 'bad_request'], false];
        }
        return [$result['status'], $result['answer'], true];
    }

    /**
     * @param array<array-key, mixed> $query
     * @param array{verifier: string, nonce: string, fingerprint: string, cookie: string, created: int} $login
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function finish(array $query, array $login, int $now): array {
        $code = $query['code'] ?? null;
        if (isset($query['error']) || !is_string($code) || $code === '' || strlen($code) > 512) {
            return [401, ['error' => 'cancelled']];
        }
        $idToken = $this->exchange($code, $login['verifier']);
        if ($idToken === null) {
            return [502, ['error' => 'telegram']];
        }
        $claims = $this->tokens->verify($idToken, $this->clientId, $login['nonce']);
        /** @var mixed $id */
        $id = $claims['id'] ?? null;
        $userId = is_int($id) && $id > 0 ? (string) $id : (is_string($id) && preg_match('/^[1-9]\d{0,19}$/', $id) === 1 ? $id : null);
        if ($claims === null || $userId === null) {
            $this->logger->notice('Telegram sign-in token refused');
            return [401, ['error' => 'token']];
        }
        if (!$this->limits->allowed('u:' . $userId, self::PER_PERSON, $now)) {
            return [429, ['error' => 'too_many']];
        }
        $person = $this->members->findByMessengerAccount('telegram', $userId);
        if ($person === null || $person->type !== MemberType::Human || $person->status !== MemberStatus::Active) {
            // a short hash: enough to match repeated attempts, not the account itself
            $this->logger->notice('Telegram sign-in of an unknown person refused', ['telegram' => substr(hash('sha256', $userId), 0, 12)]);
            return [403, ['error' => 'unknown']];
        }
        $this->machines->dropCodes($person->id, Machine::TYPE_CHAT, self::SOURCE);
        try {
            $issued = $this->codes->issue($person->id, null, 'ws:p' . $person->id, null, Machine::TYPE_CHAT, $login['fingerprint'], self::SOURCE);
        } catch (\OverflowException) {
            return [429, ['error' => 'too_many']];
        }
        $this->logger->info('Telegram sign-in code issued', ['member' => $person->id, 'device' => $login['fingerprint']]);
        return [200, ['code' => $issued, 'server_key' => $this->instanceKey, 'owner' => $person->isAgentOwner()]];
    }

    /** The id_token for a code of Telegram, null when Telegram refused or failed. The secret is never logged. */
    private function exchange(string $code, string $verifier): ?string {
        try {
            $request = new Request(self::TOKEN, 'POST', http_build_query([
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => $this->redirectUri(),
                'code_verifier' => $verifier,
            ], '', '&', PHP_QUERY_RFC3986));
            $request->setHeader('content-type', 'application/x-www-form-urlencoded');
            $request->setHeader('accept', 'application/json');
            $request->setHeader('authorization', 'Basic ' . base64_encode($this->clientId . ':' . $this->secret));
            $request->setTransferTimeout(self::TIMEOUT);
            $request->setInactivityTimeout(self::TIMEOUT);
            $request->setBodySizeLimit(self::MAX_ANSWER);
            $response = $this->http->request($request);
            $body = $response->getBody()->buffer(limit: self::MAX_ANSWER);
            if ($response->getStatus() !== 200) {
                $this->logger->warning('Telegram refused the sign-in code', ['status' => $response->getStatus()]);
                return null;
            }
            /** @var mixed $answer */
            $answer = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            $this->logger->warning('Telegram token endpoint failed', ['error' => $e::class]);
            return null;
        }
        /** @var mixed $token */
        $token = is_array($answer) ? ($answer['id_token'] ?? null) : null;
        return is_string($token) && $token !== '' ? $token : null;
    }

    private function forgetOld(int $now): void {
        foreach ($this->states as $state => $login) {
            if ($login['created'] > $now - self::TTL) {
                break;
            }
            unset($this->states[$state]);
        }
        foreach ($this->results as $id => $result) {
            if ($result['created'] > $now - self::TTL) {
                break;
            }
            unset($this->results[$id]);
        }
    }

    /** @return array<array-key, mixed>|null */
    private static function json(string $body): ?array {
        if (strlen($body) > self::MAX_BODY) {
            return null;
        }
        try {
            /** @var mixed $data */
            $data = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        return is_array($data) ? $data : null;
    }

    /** @param positive-int $bytes */
    private static function random(int $bytes): string {
        return self::b64(random_bytes($bytes));
    }

    private static function b64(string $bytes): string {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
