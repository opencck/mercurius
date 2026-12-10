<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Api\TelegramIdTokens;
use OpenCCK\Test\Support\MutableHttp;

/**
 * The id_token of Telegram OpenID Connect: an RS256 signature by a key of Telegram's key set, the issuer, the audience
 * (the bot's number), the times and the nonce. Keys are made in the test; the key set is served by a fake.
 *
 * spec: brief/client-app.md#вход-в-клиентское-приложение
 */
final class TelegramIdTokensTest extends AsyncTestCase {
    private const AUD = '123456';

    private MutableHttp $http;
    private TelegramIdTokens $tokens;
    private int $now = 1_800_000_000;

    protected function setUp(): void {
        parent::setUp();
        $this->http = new MutableHttp();
        $this->tokens = new TelegramIdTokens($this->http->client(), fn(): int => $this->now);
    }

    /** An RSA key pair; PHP on Windows finds the OpenSSL config next to itself. */
    public static function rsaKey(): \OpenSSLAsymmetricKey {
        $options = ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048];
        $env = getenv('OPENSSL_CONF');
        $configs = array_filter([is_string($env) ? $env : '', dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf'], static fn(string $f): bool => $f !== '' && is_file($f));
        foreach ([null, ...$configs] as $config) {
            $key = openssl_pkey_new($config === null ? $options : $options + ['config' => $config]);
            if ($key !== false) {
                return $key;
            }
        }
        self::fail('no RSA key');
    }

    /** @return array<string, string> */
    public static function jwk(\OpenSSLAsymmetricKey $key, string $kid): array {
        $details = openssl_pkey_get_details($key);
        $rsa = is_array($details) ? $details['rsa'] ?? null : null;
        self::assertIsArray($rsa);
        self::assertIsString($rsa['n']);
        self::assertIsString($rsa['e']);
        return ['kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => $kid, 'n' => self::b64($rsa['n']), 'e' => self::b64($rsa['e'])];
    }

    /**
     * @param array<string, mixed> $claims
     * @param array<string, mixed> $header
     */
    public static function sign(\OpenSSLAsymmetricKey $key, array $claims, array $header = ['alg' => 'RS256', 'kid' => 'k1', 'typ' => 'JWT']): string {
        $input = self::b64(json_encode($header, JSON_THROW_ON_ERROR)) . '.' . self::b64(json_encode($claims, JSON_THROW_ON_ERROR));
        $signature = '';
        self::assertTrue(openssl_sign($input, $signature, $key, OPENSSL_ALGO_SHA256));
        /** @var string $signature openssl_sign writes the signature here */
        return $input . '.' . self::b64($signature);
    }

    public static function b64(string $bytes): string {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * @param array<string, mixed> $over
     * @return array<string, mixed>
     */
    private function claims(array $over = []): array {
        return $over + ['iss' => 'https://oauth.telegram.org', 'aud' => self::AUD, 'sub' => 'abc', 'id' => 77, 'iat' => $this->now - 5, 'exp' => $this->now + 300, 'nonce' => 'n1'];
    }

    /** @param list<array<string, string>> $keys */
    private function serve(array $keys): void {
        $this->http->responses[TelegramIdTokens::JWKS] = [200, json_encode(['keys' => $keys], JSON_THROW_ON_ERROR)];
    }

    public function testAValidTokenGivesItsClaims(): void {
        $key = self::rsaKey();
        $this->serve([self::jwk($key, 'k1')]);
        $claims = $this->tokens->verify(self::sign($key, $this->claims()), self::AUD, 'n1');
        self::assertSame(77, $claims['id'] ?? null);
        // the key set is cached
        $this->tokens->verify(self::sign($key, $this->claims()), self::AUD, 'n1');
        self::assertCount(1, $this->http->requests);
    }

    public function testAWrongSignatureAudienceTimeOrNonceIsRefused(): void {
        $key = self::rsaKey();
        $other = self::rsaKey();
        $this->serve([self::jwk($key, 'k1')]);
        self::assertNull($this->tokens->verify(self::sign($other, $this->claims()), self::AUD, 'n1'), 'signed by another key');
        $token = self::sign($key, $this->claims());
        self::assertNull($this->tokens->verify(substr($token, 0, -4) . 'AAAA', self::AUD, 'n1'), 'a changed signature');
        self::assertNull($this->tokens->verify(self::sign($key, $this->claims(['aud' => '999'])), self::AUD, 'n1'), 'another bot');
        self::assertNull($this->tokens->verify(self::sign($key, $this->claims(['iss' => 'https://evil.example'])), self::AUD, 'n1'));
        self::assertNull($this->tokens->verify(self::sign($key, $this->claims(['exp' => $this->now - 61])), self::AUD, 'n1'), 'expired');
        self::assertNotNull($this->tokens->verify(self::sign($key, $this->claims(['exp' => $this->now - 30])), self::AUD, 'n1'), 'within the leeway');
        self::assertNull($this->tokens->verify(self::sign($key, $this->claims(['iat' => $this->now + 120])), self::AUD, 'n1'), 'issued in the future');
        self::assertNull($this->tokens->verify(self::sign($key, $this->claims(['nonce' => 'n2'])), self::AUD, 'n1'), 'another nonce');
        $noNonce = $this->claims();
        unset($noNonce['nonce']);
        self::assertNotNull($this->tokens->verify(self::sign($key, $noNonce), self::AUD, 'n1'), 'a token without a nonce');
        self::assertNotNull($this->tokens->verify(self::sign($key, $this->claims(['aud' => [self::AUD]])), self::AUD, 'n1'), 'audience as a list');
    }

    public function testOnlyRs256IsTaken(): void {
        $key = self::rsaKey();
        $this->serve([self::jwk($key, 'k1')]);
        $claims = self::b64(json_encode($this->claims(), JSON_THROW_ON_ERROR));
        self::assertNull($this->tokens->verify(self::b64('{"alg":"none","kid":"k1"}') . '.' . $claims . '.', self::AUD, 'n1'));
        $hs = self::b64('{"alg":"HS256","kid":"k1"}') . '.' . $claims;
        self::assertNull($this->tokens->verify($hs . '.' . self::b64(hash_hmac('sha256', $hs, 'secret', true)), self::AUD, 'n1'));
        self::assertNull($this->tokens->verify('not.a.token', self::AUD, 'n1'));
        self::assertNull($this->tokens->verify('', self::AUD, 'n1'));
    }

    public function testAnUnknownKeyIdFetchesTheKeySetOnceMore(): void {
        $old = self::rsaKey();
        $new = self::rsaKey();
        $this->serve([self::jwk($old, 'k1')]);
        self::assertNotNull($this->tokens->verify(self::sign($old, $this->claims()), self::AUD, 'n1'));
        $this->serve([self::jwk($old, 'k1'), self::jwk($new, 'k2')]);

        self::assertNotNull($this->tokens->verify(self::sign($new, $this->claims(), ['alg' => 'RS256', 'kid' => 'k2']), self::AUD, 'n1'));
        self::assertCount(2, $this->http->requests);
        self::assertNull($this->tokens->verify(self::sign($new, $this->claims(), ['alg' => 'RS256', 'kid' => 'k9']), self::AUD, 'n1'));
        self::assertCount(3, $this->http->requests, 'one fetch more for an unknown key, not a loop');
    }

    public function testAKeyOfAnotherKindIsNotUsed(): void {
        $key = self::rsaKey();
        $jwk = self::jwk($key, 'k1');
        $jwk['kty'] = 'EC';
        $this->serve([$jwk]);
        self::assertNull($this->tokens->verify(self::sign($key, $this->claims()), self::AUD, 'n1'));
    }

    public function testTheKeySetIsFetchedAgainAfterAnHour(): void {
        $key = self::rsaKey();
        $this->serve([self::jwk($key, 'k1')]);
        $this->tokens->verify(self::sign($key, $this->claims()), self::AUD, 'n1');
        $this->now += 3601;
        $this->tokens->verify(self::sign($key, $this->claims()), self::AUD, 'n1');
        self::assertCount(2, $this->http->requests);
    }

    public function testAFailedFetchOfTheKeySetWaitsAMinuteBeforeTheNext(): void {
        $key = self::rsaKey();
        $this->http->responses[TelegramIdTokens::JWKS] = [500, 'down'];
        self::assertNull($this->tokens->verify(self::sign($key, $this->claims()), self::AUD, 'n1'));
        self::assertNull($this->tokens->verify(self::sign($key, $this->claims()), self::AUD, 'n1'));
        self::assertCount(1, $this->http->requests, 'no fetch on every sign-in while Telegram fails');
        $this->serve([self::jwk($key, 'k1')]);
        $this->now += 61;
        self::assertNotNull($this->tokens->verify(self::sign($key, $this->claims()), self::AUD, 'n1'));
        self::assertCount(2, $this->http->requests);
    }
}
