<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Closure;
use DomainException;
use OpenCCK\Domain\Entity\Member;
use SensitiveParameter;
use Throwable;

use function Mercurius\I18n\t;

/**
 * /gemini — the models of Google by a key of Google AI Studio, in one command of an owner of the agent. /gemini says
 * what is connected; /gemini <key> asks Google for the list of models with the key, and only a key that works is
 * kept: as the setting of the provider `gemini` (the models of a conversation, on after a restart) and as the secret
 * of the agent the MCP `gemini-api` takes (images, speech, music, video), which is then connected in the shared
 * context. The message with the key leaves the chat; no answer repeats the key.
 *
 * spec: brief/models.md#команда-gemini
 */
final class GeminiCommands {
    /** what a key may look like: one word of the alphabet Google's keys use */
    private const KEY = '~^[A-Za-z0-9._-]{20,256}$~';

    /**
     * @param Closure(string): int $check the number of chat models the key opens; throws when Google refuses it
     * @param Closure(Member, string): mixed $keep keeps the key as the setting of the provider; throws DomainException
     * @param Closure(Member, string): mixed $share keeps the key as the secret of the agent the MCP takes
     * @param (Closure(Member): string)|null $connect connects the MCP of media and says how it went; null — no MCP here
     * @param Closure(): array{connected: bool, stored: bool, mcp: ?string} $state the provider is on, a key is kept, the state of the MCP
     */
    public function __construct(
        private readonly Closure $check,
        private readonly Closure $keep,
        private readonly Closure $share,
        private readonly ?Closure $connect,
        private readonly Closure $state,
    ) {}

    /** Whether the message carried a key, so it must leave the chat: anything after the command, a mistyped key too. */
    public static function carriesSecret(string $argument): bool {
        return trim($argument) !== '';
    }

    public function handle(Member $sender, #[SensitiveParameter] string $argument): string {
        $key = trim($argument);
        if ($key === '') {
            return $this->show();
        }
        if (preg_match(self::KEY, $key) !== 1) {
            return t('gemini.key_shape');
        }
        try {
            $models = ($this->check)($key);
        } catch (Throwable $e) {
            return sprintf(t('gemini.key_refused'), mb_substr(str_replace($key, '***', $e->getMessage()), 0, 300));
        }
        try {
            ($this->keep)($sender, $key);
            ($this->share)($sender, $key);
        } catch (DomainException $e) {
            return str_replace($key, '***', $e->getMessage());
        }
        $lines = [sprintf(t('gemini.saved'), $models), t(($this->state)()['connected'] ? 'gemini.restart_new_key' : 'gemini.restart')];
        if ($this->connect !== null) {
            try {
                $lines[] = sprintf(t('gemini.mcp'), ($this->connect)($sender));
            } catch (Throwable $e) {
                $lines[] = sprintf(t('gemini.mcp'), mb_substr(str_replace($key, '***', $e->getMessage()), 0, 300));
            }
        }
        return implode("\n", $lines);
    }

    private function show(): string {
        $state = ($this->state)();
        $lines = [match (true) {
            $state['connected'] => t('gemini.connected'),
            $state['stored'] => t('gemini.waits_restart'),
            default => t('gemini.no_key'),
        }];
        $lines[] = $state['mcp'] === null ? t('gemini.mcp_none') : sprintf(t('gemini.mcp'), $state['mcp']);
        return implode("\n", $lines);
    }
}
