<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Llm\Copilot;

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
 * The owner's GitHub Copilot subscription as a model provider: a GitHub sign-in by a device code — the owner opens
 * github.com/login/device and types a code, the agent never sees a password — or a GitHub token in the setting
 * COPILOT_GITHUB_TOKEN; the GitHub token is exchanged for a short-lived Copilot token, which also says the address of
 * the account's API. The OAuth app, the editor and the integration are the ones Hermes uses (the app of VS Code's
 * Copilot: the owner's rule takes the identifiers Hermes takes from another client); requests to the model name the
 * agent by its user agent.
 *
 * spec: brief/models.md#github-copilot
 *
 * ref: references/hermes-labs-plugins/github-copilot/copilot/credentials.py@9ab596a:L31 (COPILOT_OAUTH_CLIENT_ID),
 *      L118-L168 (copilot_device_code_login) — the device code on github.com, `slow_down` adds five seconds
 * ref: references/hermes-labs-plugins/github-copilot/copilot/credentials.py@9ab596a:L175, L194-L196, L426-L486
 *      (exchange_copilot_token) — the exchange, its headers, `endpoints.api` or the `proxy-ep` of the token as the
 *      address; refreshed two minutes before it ends
 */
final class CopilotSubscription {
    public const CLIENT_ID = 'Iv1.b507a08c87ecfe98';
    public const VAULT_NAME = 'copilot-oauth';
    public const DEFAULT_API = 'https://api.githubcopilot.com';
    public const EDITOR_VERSION = 'vscode/1.104.1';
    public const EXCHANGE_USER_AGENT = 'GitHubCopilotChat/0.26.7';
    private const EXCHANGE_URL = 'https://api.github.com/copilot_internal/v2/token';
    private const REFRESH_MARGIN = 120;
    private const MAX_WAIT = 900;

    /** @var array{token: string, until: int, api: non-empty-string, from: string}|null the Copilot token of the GitHub token "from" */
    private ?array $copilot = null;

    /**
     * @param Closure(): ?Member $agentOwner the owner holds the GitHub token in the vault
     * @param Closure(): ?string $setting the GitHub token of the setting COPILOT_GITHUB_TOKEN, which wins
     */
    public function __construct(
        private readonly HttpClient $http,
        private readonly Vault $vault,
        private readonly Closure $agentOwner,
        private readonly Closure $setting,
        /** the share of a polling interval that is waited: 1 in use, less where the clock of a test must not be held */
        private readonly float $pace = 1.0,
    ) {}

    public function signedIn(): bool {
        return $this->githubToken() !== null;
    }

    /**
     * The first step: a page and a code for the owner.
     *
     * @return array{url: string, code: string, device: string, interval: int, until: int}
     */
    public function start(?Cancellation $cancellation = null): array {
        [$status, $data] = $this->form('https://github.com/login/device/code', ['client_id' => self::CLIENT_ID, 'scope' => 'read:user'], $cancellation);
        $code = self::text($data, 'user_code');
        $device = self::text($data, 'device_code');
        if ($status !== 200 || $code === '' || $device === '') {
            throw new LlmException(ErrorKind::Auth, sprintf('GitHub did not give a device code (HTTP %d)', $status), $status);
        }
        $expires = self::number($data, 'expires_in');
        return [
            'url' => 'https://github.com/login/device',
            'code' => $code,
            'device' => $device,
            'interval' => max(1, self::number($data, 'interval') ?: 5),
            'until' => time() + min(self::MAX_WAIT, $expires > 0 ? $expires : self::MAX_WAIT),
        ];
    }

    /**
     * Waits until the owner types the code, then keeps the GitHub token.
     *
     * @param array{url: string, code: string, device: string, interval: int, until: int} $device
     */
    public function finish(array $device, ?Cancellation $cancellation = null): void {
        $interval = $device['interval'];
        while (time() < $device['until']) {
            delay((float) $interval * $this->pace, cancellation: $cancellation);
            [, $data] = $this->form('https://github.com/login/oauth/access_token', ['client_id' => self::CLIENT_ID, 'device_code' => $device['device'], 'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code'], $cancellation);
            $token = self::text($data, 'access_token');
            if ($token !== '') {
                $agentOwner = ($this->agentOwner)() ?? throw new LlmException(ErrorKind::Auth, 'No owner to keep the GitHub token');
                $this->vault->remove(self::VAULT_NAME, $agentOwner);
                $this->vault->put(self::VAULT_NAME, 'token', $token, $agentOwner);
                $this->copilot = null;
                return;
            }
            $error = self::text($data, 'error');
            if ($error === 'slow_down') {
                $interval = self::number($data, 'interval') ?: $interval + 5;
                continue;
            }
            if ($error !== '' && $error !== 'authorization_pending') {
                throw new LlmException(ErrorKind::Auth, 'GitHub sign-in answered ' . $error);
            }
        }
        throw new LlmException(ErrorKind::Auth, 'GitHub sign-in was not finished in time');
    }

    public function signOut(): bool {
        $agentOwner = ($this->agentOwner)();
        $this->copilot = null;
        return $agentOwner !== null && $this->vault->remove(self::VAULT_NAME, $agentOwner);
    }

    /**
     * The Copilot token and the address of the account's API, exchanged again two minutes before the token ends.
     *
     * @return array{token: string, api: non-empty-string}
     */
    public function copilotToken(?Cancellation $cancellation = null): array {
        $github = $this->githubToken() ?? throw new LlmException(ErrorKind::Auth, 'GitHub Copilot is not signed in: the owner runs /copilot login');
        $of = hash('sha256', $github);
        if ($this->copilot !== null && $this->copilot['from'] === $of && $this->copilot['until'] > time() + self::REFRESH_MARGIN) {
            return ['token' => $this->copilot['token'], 'api' => $this->copilot['api']];
        }
        // a fine-grained token goes to the API as it is: the exchange does not know it
        if (str_starts_with($github, 'github_pat_')) {
            return ['token' => $github, 'api' => self::DEFAULT_API];
        }
        $request = new Request(self::EXCHANGE_URL, 'GET');
        $request->setHeader('authorization', 'token ' . $github);
        $request->setHeader('user-agent', self::EXCHANGE_USER_AGENT);
        $request->setHeader('editor-version', self::EDITOR_VERSION);
        $request->setHeader('accept', 'application/json');
        try {
            $response = $this->http->request($request, $cancellation);
            $data = self::json($response->getBody()->buffer($cancellation, 64 * 1024));
        } catch (Throwable $e) {
            throw new LlmException(ErrorKind::Network, 'GitHub is not reachable: ' . (new \ReflectionClass($e))->getShortName());
        }
        $token = self::text($data, 'token');
        if ($response->getStatus() !== 200 || $token === '') {
            $kind = in_array($response->getStatus(), [401, 403, 404], true) ? ErrorKind::Auth : ErrorKind::Server;
            throw new LlmException($kind, sprintf('GitHub gave no Copilot token (HTTP %d): the account has no Copilot, or the owner runs /copilot login again', $response->getStatus()), $response->getStatus());
        }
        /** @var mixed $endpoints */
        $endpoints = $data['endpoints'] ?? null;
        $api = is_array($endpoints) ? self::text($endpoints, 'api') : '';
        $api = self::apiAddress($api !== '' ? $api : self::proxyAddress($token));
        $until = self::number($data, 'expires_at') ?: time() + 1800;
        $this->copilot = ['token' => $token, 'until' => $until, 'api' => $api, 'from' => $of];
        return ['token' => $token, 'api' => $api];
    }

    /**
     * The address of the API: HTTPS on githubcopilot.com or a subdomain of it; anything else is the default, so the
     * token does not go to a host GitHub did not name.
     *
     * @return non-empty-string
     */
    public static function apiAddress(string $url): string {
        $url = rtrim(trim($url), '/');
        $parts = parse_url($url);
        $host = is_array($parts) ? strtolower($parts['host'] ?? '') : '';
        $ok = is_array($parts) && ($parts['scheme'] ?? '') === 'https' && !isset($parts['user']) && !isset($parts['port'])
            && ($host === 'githubcopilot.com' || str_ends_with($host, '.githubcopilot.com'));
        return $ok && $url !== '' ? $url : self::DEFAULT_API;
    }

    /** The address in the `proxy-ep` of a Copilot token: proxy.<host> becomes api.<host>. */
    public static function proxyAddress(#[SensitiveParameter] string $token): string {
        if (preg_match('/(?:^|;)\s*proxy-ep=([^;\s]+)/', $token, $m) !== 1) {
            return '';
        }
        $host = (string) preg_replace(['~^https?://~', '~^proxy\.~'], ['', 'api.'], rtrim($m[1], '/'));
        return 'https://' . $host;
    }

    private function githubToken(): ?string {
        $set = ($this->setting)();
        if ($set !== null && trim($set) !== '') {
            return trim($set);
        }
        $agentOwner = ($this->agentOwner)();
        $kept = $agentOwner === null ? null : $this->vault->reveal(self::VAULT_NAME, $agentOwner);
        return $kept === null || $kept === '' ? null : $kept;
    }

    /**
     * @param array<string, string> $form
     * @return array{int, array<array-key, mixed>}
     */
    private function form(string $url, #[SensitiveParameter] array $form, ?Cancellation $cancellation): array {
        $request = new Request($url, 'POST', http_build_query($form));
        $request->setHeader('content-type', 'application/x-www-form-urlencoded');
        $request->setHeader('accept', 'application/json');
        try {
            $response = $this->http->request($request, $cancellation);
            $text = $response->getBody()->buffer($cancellation, 64 * 1024);
        } catch (Throwable $e) {
            throw new LlmException(ErrorKind::Network, 'GitHub sign-in is not reachable: ' . (new \ReflectionClass($e))->getShortName());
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
