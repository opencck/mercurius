<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Llm\Kilo;

use Amp\Cancellation;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\Request;
use Closure;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\LlmException;
use OpenCCK\App\Vault\Vault;
use OpenCCK\Domain\Entity\Member;
use Throwable;

use function Amp\delay;

/**
 * The owner's Kilo Code account without a key in the settings: a sign-in by a code — the agent asks Kilo for a code,
 * the owner opens the page of Kilo and confirms it, the agent never sees a password; the token Kilo gives is kept in
 * the vault and goes to the gateway as a key would. Kilo has no refresh: when the token ends, the owner signs in again.
 *
 * Hermes takes Kilo by a key only (KILOCODE_API_KEY); the sign-in follows the Kilo CLI (package kilo-gateway of
 * github.com/Kilo-Org/kilocode, auth/device.ts and auth/polling.ts): POST /api/device-auth/codes gives the code, the
 * page and its life in seconds; GET /api/device-auth/codes/<code> answers 202 while it waits, 403 when the owner
 * refused, 410 when the code ended, 200 with the token. The CLI asks every 3 seconds; no client id is sent.
 *
 * spec: brief/models.md#вход-в-kilo-code
 */
final class KiloSubscription {
    public const VAULT_NAME = 'kilocode-oauth';
    public const API = 'https://api.kilo.ai';
    private const MAX_WAIT = 900;

    /**
     * @param Closure(): ?Member $agentOwner the owner holds the token in the vault
     * @param int $pollEvery seconds between the questions while the owner confirms
     */
    public function __construct(
        private readonly HttpClient $http,
        private readonly Vault $vault,
        private readonly Closure $agentOwner,
        private readonly int $pollEvery = 3,
    ) {}

    public function signedIn(): bool {
        return $this->stored() !== null;
    }

    /** The token of the sign-in, or an error that tells the owner what to do. */
    public function token(): string {
        return $this->stored() ?? throw new LlmException(ErrorKind::Auth, 'Kilo Code is not signed in: the owner runs /kilo login or sets KILOCODE_API_KEY');
    }

    /**
     * The first step: a page of Kilo and a code for the owner.
     *
     * @return array{url: string, code: string, until: int}
     */
    public function start(?Cancellation $cancellation = null): array {
        [$status, $data] = $this->call('POST', '/api/device-auth/codes', $cancellation);
        $code = self::text($data, 'code');
        $url = self::text($data, 'verificationUrl');
        if ($status !== 200 || preg_match('/^[A-Za-z0-9-]{2,64}$/', $code) !== 1 || !self::kiloPage($url)) {
            throw new LlmException(ErrorKind::Auth, sprintf('Kilo did not give a code of the sign-in (HTTP %d)', $status), $status);
        }
        $expires = self::number($data, 'expiresIn');
        return ['url' => $url, 'code' => $code, 'until' => time() + min(self::MAX_WAIT, $expires > 0 ? $expires : self::MAX_WAIT)];
    }

    /**
     * Waits until the owner confirms the code, then keeps the token.
     *
     * @param array{url: string, code: string, until: int} $device
     */
    public function finish(array $device, ?Cancellation $cancellation = null): void {
        do {
            [$status, $data] = $this->call('GET', '/api/device-auth/codes/' . rawurlencode($device['code']), $cancellation);
            $token = self::text($data, 'token');
            if ($status === 200 && $token !== '') {
                $agentOwner = ($this->agentOwner)() ?? throw new LlmException(ErrorKind::Auth, 'No owner to keep the token of Kilo');
                $this->vault->remove(self::VAULT_NAME, $agentOwner);
                $this->vault->put(self::VAULT_NAME, 'token', $token, $agentOwner);
                return;
            }
            if ($status === 403 || $status === 410 || in_array(self::text($data, 'status'), ['denied', 'expired'], true)) {
                throw new LlmException(ErrorKind::Auth, $status === 403 ? 'The sign-in to Kilo was refused' : 'The code of Kilo ended');
            }
            if ($status !== 202 && $status !== 200) {
                throw new LlmException(ErrorKind::Server, sprintf('Kilo answered HTTP %d while waiting for the sign-in', $status), $status);
            }
            if ($this->pollEvery > 0) {
                delay($this->pollEvery, cancellation: $cancellation);
            }
        } while (time() < $device['until']);
        throw new LlmException(ErrorKind::Auth, 'The sign-in to Kilo was not finished in time');
    }

    public function signOut(): bool {
        $agentOwner = ($this->agentOwner)();
        return $agentOwner !== null && $this->vault->remove(self::VAULT_NAME, $agentOwner);
    }

    /** The page the owner is sent to: HTTPS on kilo.ai or a name under it. */
    public static function kiloPage(string $url): bool {
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['port'])) {
            return false;
        }
        $host = strtolower($parts['host'] ?? '');
        return $host === 'kilo.ai' || str_ends_with($host, '.kilo.ai');
    }

    private function stored(): ?string {
        $agentOwner = ($this->agentOwner)();
        $kept = $agentOwner === null ? null : $this->vault->reveal(self::VAULT_NAME, $agentOwner);
        return $kept === null || $kept === '' ? null : $kept;
    }

    /**
     * @param 'GET'|'POST' $method
     * @return array{int, array<array-key, mixed>}
     */
    private function call(string $method, string $path, ?Cancellation $cancellation): array {
        $request = new Request(self::API . $path, $method);
        $request->setHeader('content-type', 'application/json');
        $request->setHeader('accept', 'application/json');
        $request->setTransferTimeout(30);
        try {
            $response = $this->http->request($request, $cancellation);
            $text = $response->getBody()->buffer($cancellation, 64 * 1024);
        } catch (Throwable $e) {
            throw new LlmException(ErrorKind::Network, 'Kilo is not reachable: ' . (new \ReflectionClass($e))->getShortName());
        }
        try {
            /** @var mixed $data */
            $data = json_decode($text, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $data = [];
        }
        return [$response->getStatus(), is_array($data) ? $data : []];
    }

    /** @param array<array-key, mixed> $data */
    private static function text(array $data, string $key): string {
        /** @var mixed $value */
        $value = $data[$key] ?? null;
        return is_string($value) ? $value : '';
    }

    /** @param array<array-key, mixed> $data */
    private static function number(array $data, string $key): int {
        /** @var mixed $value */
        $value = $data[$key] ?? null;
        return is_numeric($value) ? (int) $value : 0;
    }
}
