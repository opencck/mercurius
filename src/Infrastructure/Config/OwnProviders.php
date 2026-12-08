<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Config;

use Mercurius\Llm\Provider\Providers;
use SensitiveParameter;

/**
 * The owner's own addresses of models — a local llama.cpp, Ollama or LM Studio, a gateway of his — as providers:
 * `LLM_OWN_PROVIDERS` lists `name|address|protocol` separated by `;` (protocol `chat` — Chat Completions, the default;
 * `responses`; `messages`), `LLM_OWN_PROVIDER_KEYS` (secret) gives `name=key` separated by `;`.
 *
 * An address is the owner's word, but it is still checked: HTTPS, no user, no query; plain HTTP and an address inside
 * the network (a private or loopback IP, a bare service name) only for a host of `LLM_OWN_PROVIDER_LOCAL_HOSTS` —
 * otherwise a line of a chat could send requests of the server into its own network. A name of the table of providers
 * or a service word of other agents is not taken.
 *
 * spec: brief/models.md#свой-адрес-владельца-агента
 *
 * ref: references/hermes-agent/hermes_cli/config_providers.py@e96221fa:L85-L311 (find_provider_entry,
 *      _normalize_custom_provider_entry) — a named provider with its address, its protocol and its key; `key_cmd`
 *      (a command that prints the key) is not taken: a command run for a key
 */
final class OwnProviders {
    public const PROTOCOLS = ['chat', 'responses', 'messages'];
    private const MAX = 10;
    /** The service of local models in the delivery is inside the network by its name. */
    public const DEFAULT_LOCAL = ['llama'];

    /**
     * @param list<array{name: non-empty-string, url: non-empty-string, protocol: 'chat'|'responses'|'messages', key: string, local: bool}> $entries
     */
    public function __construct(public readonly array $entries) {}

    public static function none(): self {
        return new self([]);
    }

    /**
     * @param array<array-key, mixed> $env
     * @throws ConfigException
     */
    public static function fromEnv(array $env): self {
        $spec = Env::raw($env, 'LLM_OWN_PROVIDERS') ?? '';
        if (trim($spec) === '') {
            return new self(self::llama($env));
        }
        $local = array_values(array_filter(array_map(static fn(string $h): string => strtolower(trim($h)), explode(',', Env::raw($env, 'LLM_OWN_PROVIDER_LOCAL_HOSTS') ?? implode(',', self::DEFAULT_LOCAL))), static fn(string $h): bool => $h !== ''));
        $keys = self::keys(Env::raw($env, 'LLM_OWN_PROVIDER_KEYS') ?? '');
        $entries = [];
        foreach (explode(';', $spec) as $item) {
            if (trim($item) === '') {
                continue;
            }
            $parts = array_map('trim', explode('|', $item));
            $name = strtolower($parts[0]);
            $url = rtrim($parts[1] ?? '', '/');
            $protocol = strtolower($parts[2] ?? '') ?: 'chat';
            if ($name === '' || preg_match('/^[a-z][a-z0-9-]{1,29}$/', $name) !== 1) {
                throw ConfigException::invalid('LLM_OWN_PROVIDERS', sprintf('name|address|protocol; «%s» is not a name of 2–30 letters, digits and dashes', $name));
            }
            if (Providers::taken($name) || isset($entries[$name])) {
                throw ConfigException::invalid('LLM_OWN_PROVIDERS', sprintf('a name of its own: «%s» is taken by a provider or another entry', $name));
            }
            if (!in_array($protocol, self::PROTOCOLS, true)) {
                throw ConfigException::invalid('LLM_OWN_PROVIDERS', sprintf('a protocol of %s, not «%s»', implode(', ', self::PROTOCOLS), $protocol));
            }
            $problem = self::problem($url, $local);
            if ($problem !== null || $url === '') {
                throw ConfigException::invalid('LLM_OWN_PROVIDERS', sprintf('«%s»: %s', $name, $problem ?? 'an address'));
            }
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            $entries[$name] = ['name' => $name, 'url' => $url, 'protocol' => $protocol, 'key' => $keys[$name] ?? '', 'local' => in_array($host, $local, true)];
        }
        if (count($entries) > self::MAX) {
            throw ConfigException::invalid('LLM_OWN_PROVIDERS', sprintf('at most %d addresses', self::MAX));
        }
        return new self([...array_values($entries), ...self::llama($env)]);
    }

    /**
     * The module of local models of the delivery (profile llama): the provider llamacpp, at the service by its name.
     *
     * spec: brief/models.md#локальные-модели
     *
     * @param array<array-key, mixed> $env
     * @return list<array{name: non-empty-string, url: non-empty-string, protocol: 'chat', key: string, local: true}>
     * @throws ConfigException
     */
    private static function llama(array $env): array {
        $token = Env::raw($env, 'LLAMA_TOKEN');
        if ($token === null) {
            return [];
        }
        $url = rtrim(Env::raw($env, 'LLAMA_URL') ?? 'http://llama:8080/v1', '/');
        $problem = self::problem($url, self::DEFAULT_LOCAL);
        if ($problem !== null || $url === '') {
            throw ConfigException::invalid('LLAMA_URL', 'http://llama:8080/v1 or ' . ($problem ?? 'an address'));
        }
        return [['name' => 'llamacpp', 'url' => $url, 'protocol' => 'chat', 'key' => $token, 'local' => true]];
    }

    /** @return list<string> the names */
    public function names(): array {
        return array_map(static fn(array $e): string => $e['name'], $this->entries);
    }

    /**
     * What is wrong with an address; null — it is fine.
     *
     * @param list<string> $local the hosts that may be inside the network and plain HTTP
     */
    public static function problem(string $url, array $local): ?string {
        $parts = parse_url($url);
        if ($url === '' || !is_array($parts) || !isset($parts['host'], $parts['scheme'])) {
            return 'an address like https://host/v1';
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return 'an address without a user, a query or a fragment';
        }
        $host = strtolower(trim($parts['host'], '[]'));
        $isLocal = in_array($host, $local, true);
        if ($parts['scheme'] !== 'https' && !($parts['scheme'] === 'http' && $isLocal)) {
            return 'HTTPS, or plain HTTP to a host of LLM_OWN_PROVIDER_LOCAL_HOSTS';
        }
        if (!$isLocal && self::inside($host)) {
            return 'an address outside the network, or a host of LLM_OWN_PROVIDER_LOCAL_HOSTS';
        }
        return null;
    }

    /** A host inside the network: a private, loopback or link-local address, or a name without a dot. */
    private static function inside(string $host): bool {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
                || str_starts_with($host, '100.64.') || str_starts_with($host, 'fe80:') || $host === '::1';
        }
        return !str_contains($host, '.') || str_ends_with($host, '.local') || str_ends_with($host, '.internal') || $host === 'localhost';
    }

    /** @return array<string, string> name => key */
    private static function keys(#[SensitiveParameter] string $spec): array {
        $keys = [];
        foreach (explode(';', $spec) as $pair) {
            $at = strpos($pair, '=');
            if ($at !== false) {
                $keys[strtolower(trim(substr($pair, 0, $at)))] = trim(substr($pair, $at + 1));
            }
        }
        return $keys;
    }

    /** @return array<string, string> */
    public function __debugInfo(): array {
        return ['providers' => implode(', ', array_map(static fn(array $e): string => $e['name'] . '=' . $e['url'], $this->entries))];
    }
}
