<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Llm\Quota;

use Amp\Cancellation;
use Amp\Http\Client\HttpClient;
use Closure;
use Mercurius\Llm\Moonshot\KimiCodeUsage;
use OpenCCK\App\Service\AntigravityCommands;
use OpenCCK\App\Service\ClaudeCommands;
use OpenCCK\App\Service\KimiCommands;
use OpenCCK\Domain\Agent\ModelRef;
use OpenCCK\Infrastructure\Config\LlmSettings;
use OpenCCK\Infrastructure\Llm\Antigravity\AntigravitySubscription;
use OpenCCK\Infrastructure\Llm\ChatGpt\CodexAccount;
use OpenCCK\Infrastructure\Llm\Claude\ClaudeSubscription;

/**
 * Who of the connected providers tells what is left, and how: a source for each one that tells, the names of the ones
 * that do not. Providers of an MCP are neither.
 *
 * spec: brief/models.md#остатки-подписок-и-ключей
 */
final class QuotaSources {
    /** the providers by a key or a plan that have no request of what is left */
    private const SILENT = [ModelRef::OPENAI, ModelRef::CODEX, ModelRef::ANTHROPIC, ModelRef::BEDROCK, ModelRef::GEMINI, ModelRef::VERTEX];

    /**
     * @param list<string> $providers the connected ones
     * @return array{array<string, Closure(Cancellation): list<string>>, list<string>}
     */
    public static function build(
        HttpClient $http,
        LlmSettings $settings,
        array $providers,
        string $version,
        ?ClaudeSubscription $claude = null,
        ?AntigravitySubscription $antigravity = null,
        ?CodexAccount $chatgpt = null,
    ): array {
        $sources = [];
        $silent = [];
        foreach ($providers as $provider) {
            $source = self::source($provider, $http, $settings, $version, $claude, $antigravity, $chatgpt);
            if ($source !== null) {
                $sources[$provider] = $source;
            } elseif (in_array($provider, self::SILENT, true) || in_array($provider, ModelRef::SUBSCRIPTIONS, true)) {
                $silent[] = $provider;
            }
        }
        return [$sources, $silent];
    }

    /** @return (Closure(Cancellation): list<string>)|null */
    private static function source(string $provider, HttpClient $http, LlmSettings $settings, string $version, ?ClaudeSubscription $claude, ?AntigravitySubscription $antigravity, ?CodexAccount $chatgpt): ?Closure {
        $key = $settings->key($provider);
        return match (true) {
            $provider === ModelRef::OPENROUTER && $key !== null => static fn(Cancellation $c): array => (new OpenRouterQuota($http, $key))->lines($c),
            $provider === ModelRef::MOONSHOT && $key !== null => static fn(Cancellation $c): array => (new MoonshotBalance($http, $key, $settings->moonshotBaseUrl))->lines($c),
            $provider === ModelRef::KIMI && $key !== null => static fn(Cancellation $c): array => self::split(KimiCommands::quota((new KimiCodeUsage($http, $key, $version, $settings->kimiCodeBaseUrl))->fetch($c))),
            $provider === ModelRef::CLAUDE && $claude !== null => static function (Cancellation $c) use ($claude): array {
                $usage = $claude->usage();
                return $usage === null ? [] : [ClaudeCommands::usage($usage)];
            },
            $provider === ModelRef::ANTIGRAVITY && $antigravity !== null => static function (Cancellation $c) use ($antigravity): array {
                $quota = $antigravity->quota();
                // the first line of the command is its heading
                return $quota === null ? [] : array_slice(self::split(AntigravityCommands::quota($quota)), 1);
            },
            $provider === ModelRef::CHATGPT && $chatgpt !== null => static fn(Cancellation $c): array => (new ChatGptUsage($http, $chatgpt->accessToken(...)))->lines($c),
            default => null,
        };
    }

    /** @return list<string> the lines of a command's text, without their bullets */
    private static function split(string $text): array {
        $lines = [];
        foreach (explode("\n", $text) as $line) {
            $line = trim(ltrim(trim($line), '•'));
            if ($line !== '') {
                $lines[] = $line;
            }
        }
        return $lines;
    }
}
