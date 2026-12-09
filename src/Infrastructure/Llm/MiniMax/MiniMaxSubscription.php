<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Llm\MiniMax;

use Amp\Cancellation;
use Amp\DeferredFuture;
use Amp\Future;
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
 * The owner's MiniMax Coding Plan as a model provider: a sign-in by a user code with PKCE at the portal of MiniMax —
 * the owner opens a page and confirms a code, the agent never sees a password — the tokens kept in the vault and
 * refreshed a minute before they end. The client id and the scope are the ones Hermes uses (the owner's rule); the
 * agent names itself by its user agent. A refresh token of MiniMax is single-use: concurrent callers share one
 * refresh, or the second would replay a used token.
 *
 * spec: brief/models.md#minimax-coding-plan
 *
 * ref: references/hermes-agent/hermes_cli/auth_constants.py@e96221fa:L76-L84 (MINIMAX_OAUTH_*) — the client id, the
 *      scope, the grant, the portal, the refresh skew
 * ref: references/hermes-agent/hermes_cli/auth_minimax.py@e96221fa:L61-L94 (_minimax_pkce_pair,
 *      _minimax_request_user_code) — S256 and the check of the state
 * ref: references/hermes-agent/hermes_cli/auth_minimax.py@e96221fa:L98-L173 — `expired_in` is a unix time in
 *      milliseconds or seconds to live; the polling answers `status` pending, success or error
 * ref: references/hermes-agent/hermes_cli/auth_minimax.py@e96221fa:L236-L276 (_refresh_minimax_oauth_state) — the
 *      refresh; invalid_grant or a reused token means signing in again
 */
final class MiniMaxSubscription {
    public const PORTAL = 'https://api.minimax.io';
    public const CLIENT_ID = '78257093-7e40-4613-99e0-527b14b39113';
    public const SCOPE = 'group_id profile model.completion';
    public const VAULT_NAME = 'minimax-oauth';
    private const GRANT = 'urn:ietf:params:oauth:grant-type:user_code';
    private const REFRESH_SKEW = 60;
    private const MAX_WAIT = 900;

    /** @var ?Future<string> the refresh in flight, shared by everyone who asks meanwhile */
    private ?Future $refreshing = null;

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
     * @return array{url: string, code: string, verifier: string, interval: int, until: int}
     */
    public function start(?Cancellation $cancellation = null): array {
        $verifier = substr(rtrim(strtr(base64_encode(random_bytes(72)), '+/', '-_'), '='), 0, 96);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $state = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
        [$status, $data] = $this->form('/oauth/code', [
            'response_type' => 'code', 'client_id' => self::CLIENT_ID, 'scope' => self::SCOPE,
            'code_challenge' => $challenge, 'code_challenge_method' => 'S256', 'state' => $state,
        ], $cancellation);
        $code = self::text($data, 'user_code');
        $url = self::text($data, 'verification_uri');
        if ($status !== 200 || $code === '' || !str_starts_with($url, 'https://')) {
            throw new LlmException(ErrorKind::Auth, sprintf('MiniMax did not give a user code (HTTP %d)', $status), $status);
        }
        if (!hash_equals($state, self::text($data, 'state'))) {
            throw new LlmException(ErrorKind::Auth, 'MiniMax sign-in answered with another state');
        }
        $interval = self::number($data, 'interval');
        return [
            'url' => $url,
            'code' => $code,
            'verifier' => $verifier,
            'interval' => max(2, intdiv($interval > 0 ? $interval : 2000, 1000)),
            'until' => min(time() + self::MAX_WAIT, self::until(self::number($data, 'expired_in'))),
        ];
    }

    /**
     * Waits until the owner confirms the code, then keeps the tokens.
     *
     * @param array{url: string, code: string, verifier: string, interval: int, until: int} $device
     */
    public function finish(array $device, ?Cancellation $cancellation = null): void {
        while (time() < $device['until']) {
            delay((float) $device['interval'] * $this->pace, cancellation: $cancellation);
            [$status, $data] = $this->form('/oauth/token', ['grant_type' => self::GRANT, 'client_id' => self::CLIENT_ID, 'user_code' => $device['code'], 'code_verifier' => $device['verifier']], $cancellation);
            if ($status !== 200) {
                throw new LlmException(ErrorKind::Auth, sprintf('MiniMax sign-in answered HTTP %d', $status), $status);
            }
            $answer = self::text($data, 'status');
            if ($answer === 'error') {
                throw new LlmException(ErrorKind::Auth, 'MiniMax sign-in was declined');
            }
            if ($answer === 'success') {
                $this->keep($data, null);
                return;
            }
        }
        throw new LlmException(ErrorKind::Auth, 'MiniMax sign-in was not finished in time');
    }

    public function signOut(): bool {
        $agentOwner = ($this->agentOwner)();
        return $agentOwner !== null && $this->vault->remove(self::VAULT_NAME, $agentOwner);
    }

    /** The access token, refreshed when it ends within a minute; one refresh at a time. */
    public function accessToken(?Cancellation $cancellation = null): string {
        $tokens = $this->tokens() ?? throw new LlmException(ErrorKind::Auth, 'MiniMax Coding Plan is not signed in: the owner runs /minimax login');
        if ($tokens['until'] > time() + self::REFRESH_SKEW) {
            return $tokens['access'];
        }
        if ($this->refreshing !== null) {
            return $this->refreshing->await($cancellation);
        }
        $deferred = new DeferredFuture();
        $this->refreshing = $deferred->getFuture();
        $this->refreshing->ignore();
        try {
            $access = $this->refresh($tokens['refresh'], $cancellation);
            $deferred->complete($access);
            return $access;
        } catch (Throwable $e) {
            $deferred->error($e);
            throw $e;
        } finally {
            $this->refreshing = null;
        }
    }

    /**
     * The end of a token: MiniMax gives a unix time in milliseconds or the seconds it lives.
     */
    public static function until(int $expiredIn, ?int $now = null): int {
        $now ??= time();
        if ($expiredIn > intdiv($now * 1000, 2)) {
            return intdiv($expiredIn, 1000);
        }
        return $now + max(1, $expiredIn);
    }

    private function refresh(#[SensitiveParameter] string $refresh, ?Cancellation $cancellation): string {
        [$status, $data] = $this->form('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => self::CLIENT_ID, 'refresh_token' => $refresh], $cancellation);
        if ($status !== 200 || self::text($data, 'status') !== 'success') {
            throw new LlmException(ErrorKind::Auth, sprintf('MiniMax token refresh answered HTTP %d: the owner runs /minimax login again', $status), $status);
        }
        return $this->keep($data, $refresh);
    }

    /** @return array{access: string, refresh: string, until: int}|null */
    private function tokens(): ?array {
        $agentOwner = ($this->agentOwner)();
        $kept = $agentOwner === null ? null : $this->vault->reveal(self::VAULT_NAME, $agentOwner);
        $data = $kept === null ? [] : self::json($kept);
        $access = self::text($data, 'access');
        $refresh = self::text($data, 'refresh');
        return $access === '' || $refresh === '' ? null : ['access' => $access, 'refresh' => $refresh, 'until' => self::number($data, 'until')];
    }

    /**
     * @param array<array-key, mixed> $tokens
     * @return string the access token kept
     */
    private function keep(array $tokens, ?string $refresh): string {
        $access = self::text($tokens, 'access_token');
        $next = self::text($tokens, 'refresh_token') ?: ($refresh ?? '');
        if ($access === '' || $next === '') {
            throw new LlmException(ErrorKind::Auth, 'MiniMax gave no token');
        }
        $agentOwner = ($this->agentOwner)() ?? throw new LlmException(ErrorKind::Auth, 'No owner to keep the MiniMax tokens');
        $this->vault->remove(self::VAULT_NAME, $agentOwner);
        $this->vault->put(self::VAULT_NAME, 'token', json_encode(['access' => $access, 'refresh' => $next, 'until' => self::until(self::number($tokens, 'expired_in'))], JSON_THROW_ON_ERROR), $agentOwner);
        return $access;
    }

    /**
     * A form posted to the portal; the status and the JSON of the answer.
     *
     * @param array<string, string> $form
     * @return array{int, array<array-key, mixed>}
     */
    private function form(string $path, #[SensitiveParameter] array $form, ?Cancellation $cancellation): array {
        $request = new Request(self::PORTAL . $path, 'POST', http_build_query($form));
        $request->setHeader('content-type', 'application/x-www-form-urlencoded');
        $request->setHeader('accept', 'application/json');
        $request->setHeader('x-request-id', bin2hex(random_bytes(16)));
        try {
            $response = $this->http->request($request, $cancellation);
            $text = $response->getBody()->buffer($cancellation, 64 * 1024);
        } catch (Throwable $e) {
            throw new LlmException(ErrorKind::Network, 'MiniMax sign-in is not reachable: ' . (new \ReflectionClass($e))->getShortName());
        }
        return [$response->getStatus(), self::json($text)];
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
