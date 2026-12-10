<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Amp\Http\Client\HttpClient;
use Amp\Http\Client\Request;
use Closure;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Checks the id_token Telegram OpenID Connect returns: a JWS signed RS256 by a key of Telegram's key set, the issuer
 * Telegram, the audience the bot's number, not expired (60 seconds of clock skew), not issued in the future, and the
 * nonce of the sign-in when the token carries one. Only RS256 and RSA keys are taken: `none`, HMAC and any other
 * algorithm are refused. The key set is kept for an hour and fetched once more when a token names an unknown key;
 * after a failed fetch the next waits a minute, so a Telegram outage does not cost a request on every sign-in.
 *
 * spec: brief/client-app.md#вход-в-клиентское-приложение
 * ref: references/hermes-agent/plugins/dashboard_auth/_shared.py@e96221fa:L225-L265 (verify_jwt) — pinned algorithm,
 *      audience and issuer, 60 seconds of leeway, a cached key set with a fetch for an unknown kid; here without a JWT
 *      library: the RSA key is built from n and e and checked with openssl_verify
 */
final class TelegramIdTokens {
    public const ISSUER = 'https://oauth.telegram.org';
    public const JWKS = 'https://oauth.telegram.org/.well-known/jwks.json';
    private const KEYS_TTL = 3600;
    private const LEEWAY = 60;
    private const MAX_TOKEN = 16_384;
    private const MAX_BODY = 65_536;
    private const TIMEOUT = 10.0;
    private const RETRY_AFTER = 60;

    /** @var array<string, string> kid => PEM of the public key */
    private array $keys = [];
    private ?int $fetchedAt = null;
    private ?int $failedAt = null;

    /** @param Closure(): int $now */
    public function __construct(
        private readonly HttpClient $http,
        private readonly Closure $now,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {}

    /**
     * The claims of a valid token, null for anything else.
     *
     * @return array<string, mixed>|null
     */
    public function verify(string $jwt, string $audience, ?string $nonce): ?array {
        if ($jwt === '' || strlen($jwt) > self::MAX_TOKEN) {
            return null;
        }
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return null;
        }
        $header = self::part($parts[0]);
        $claims = self::part($parts[1]);
        $signature = self::decode($parts[2]);
        if ($header === null || $claims === null || $signature === null || $signature === '') {
            return null;
        }
        // the algorithm is pinned: a token cannot choose a weaker one or none
        $kid = $header['kid'] ?? null;
        if (($header['alg'] ?? null) !== 'RS256' || !is_string($kid) || $kid === '' || strlen($kid) > 256) {
            return null;
        }
        $now = ($this->now)();
        $pem = $this->key($kid, $now);
        if ($pem === null || openssl_verify($parts[0] . '.' . $parts[1], $signature, $pem, OPENSSL_ALGO_SHA256) !== 1) {
            return null;
        }
        return self::claimsValid($claims, $audience, $nonce, $now) ? $claims : null;
    }

    /** @param array<string, mixed> $claims */
    private static function claimsValid(array $claims, string $audience, ?string $nonce, int $now): bool {
        if (($claims['iss'] ?? null) !== self::ISSUER) {
            return false;
        }
        /** @var mixed $aud */
        $aud = $claims['aud'] ?? null;
        $audiences = is_array($aud) ? $aud : [$aud];
        if (!in_array($audience, array_map(static fn(mixed $a): string => is_string($a) || is_int($a) ? (string) $a : '', $audiences), true)) {
            return false;
        }
        $exp = $claims['exp'] ?? null;
        $iat = $claims['iat'] ?? null;
        if (!is_int($exp) && !is_float($exp) || $exp < $now - self::LEEWAY) {
            return false;
        }
        if (!is_int($iat) && !is_float($iat) || $iat > $now + self::LEEWAY) {
            return false;
        }
        if (array_key_exists('nonce', $claims) && ($nonce === null || !is_string($claims['nonce']) || !hash_equals($nonce, $claims['nonce']))) {
            return false;
        }
        return true;
    }

    private function key(string $kid, int $now): ?string {
        if ($this->fetchedAt === null || $this->fetchedAt <= $now - self::KEYS_TTL) {
            $this->fetch($now);
            return $this->keys[$kid] ?? null;
        }
        if (!isset($this->keys[$kid])) {
            // Telegram may have rotated its keys: one fetch more, not a loop
            $this->fetch($now);
        }
        return $this->keys[$kid] ?? null;
    }

    private function fetch(int $now): void {
        if ($this->failedAt !== null && $this->failedAt > $now - self::RETRY_AFTER) {
            return;
        }
        $this->failedAt = $now;
        try {
            $request = new Request(self::JWKS);
            $request->setHeader('accept', 'application/json');
            $request->setTransferTimeout(self::TIMEOUT);
            $request->setInactivityTimeout(self::TIMEOUT);
            $request->setBodySizeLimit(self::MAX_BODY);
            $response = $this->http->request($request);
            $body = $response->getBody()->buffer(limit: self::MAX_BODY);
            if ($response->getStatus() !== 200) {
                $this->logger->warning('Telegram key set not fetched', ['status' => $response->getStatus()]);
                return;
            }
            /** @var mixed $set */
            $set = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            $this->logger->warning('Telegram key set not fetched', ['error' => $e::class]);
            return;
        }
        $keys = [];
        /** @var mixed $list */
        $list = is_array($set) ? ($set['keys'] ?? null) : null;
        /** @var mixed $jwk */
        foreach (is_array($list) ? array_slice($list, 0, 32) : [] as $jwk) {
            /** @var mixed $kid */
            $kid = is_array($jwk) ? ($jwk['kid'] ?? null) : null;
            if (!is_array($jwk) || !is_string($kid)) {
                continue;
            }
            $pem = self::publicKeyPem($jwk);
            if ($pem !== null) {
                $keys[$kid] = $pem;
            }
        }
        $this->keys = $keys;
        $this->fetchedAt = $now;
        $this->failedAt = null;
    }

    /**
     * The PEM of an RSA public key of a JWK: a DER SubjectPublicKeyInfo built from `n` and `e`. A key of another kind,
     * another algorithm or not for signatures — null.
     *
     * @param array<array-key, mixed> $jwk
     */
    public static function publicKeyPem(array $jwk): ?string {
        if (($jwk['kty'] ?? null) !== 'RSA' || (isset($jwk['alg']) && $jwk['alg'] !== 'RS256') || (isset($jwk['use']) && $jwk['use'] !== 'sig')) {
            return null;
        }
        /** @var mixed $rawN */
        $rawN = $jwk['n'] ?? null;
        /** @var mixed $rawE */
        $rawE = $jwk['e'] ?? null;
        $n = is_string($rawN) ? self::decode($rawN) : null;
        $e = is_string($rawE) ? self::decode($rawE) : null;
        $n = $n === null ? '' : ltrim($n, "\0");
        $e = $e === null ? '' : ltrim($e, "\0");
        // at least 2048 bits, at most 8192; the exponent is short
        if (strlen($n) < 256 || strlen($n) > 1024 || $e === '' || strlen($e) > 8) {
            return null;
        }
        $rsaKey = self::der(0x30, self::integer($n) . self::integer($e));
        $algorithm = self::der(0x30, "\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00");
        $info = self::der(0x30, $algorithm . self::der(0x03, "\0" . $rsaKey));
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($info), 64, "\n") . "-----END PUBLIC KEY-----\n";
        return openssl_pkey_get_public($pem) === false ? null : $pem;
    }

    private static function integer(string $bytes): string {
        return self::der(0x02, (ord($bytes[0]) & 0x80) !== 0 ? "\0" . $bytes : $bytes);
    }

    private static function der(int $tag, string $content): string {
        $length = strlen($content);
        if ($length < 0x80) {
            return chr($tag) . chr($length) . $content;
        }
        $bytes = ltrim(pack('N', $length), "\0");
        return chr($tag) . chr(0x80 | strlen($bytes)) . $bytes . $content;
    }

    /** @return array<string, mixed>|null */
    private static function part(string $part): ?array {
        $json = self::decode($part);
        if ($json === null) {
            return null;
        }
        try {
            /** @var mixed $data */
            $data = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($data) || array_is_list($data) && $data !== []) {
            return null;
        }
        /** @var array<string, mixed> $data */
        return $data;
    }

    private static function decode(string $text): ?string {
        if (preg_match('/^[A-Za-z0-9_-]*$/', $text) !== 1) {
            return null;
        }
        $bytes = base64_decode(strtr($text, '-_', '+/'), true);
        return $bytes === false ? null : $bytes;
    }
}
