<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use function Mercurius\I18n\t;

/**
 * What the agent tells about its modules: the ones that run, the ones that do not answer and the ones that are switched
 * off — with who switches them on and how. A module that is off is still a module: without this line a model takes it
 * for one that does not exist.
 *
 * spec: brief/agent-loop.md#знания-агента-о-себе — the state is counted at the call
 * spec: brief/skills-mcp.md#сервис-профиль-и-инструмент — a module is switched on in .env by its profile and token
 */
final class ServiceReport {
    /** the modules of an installation: name (the compose profile) => the variable of .env with its token */
    public const KNOWN = [
        'browser' => 'BROWSER_TOKEN',
        'media-video' => 'MEDIA_VIDEO_TOKEN',
        'media-docs' => 'MEDIA_DOCS_TOKEN',
        // spec: brief/models.md#сервис-claude-code-и-шлюз-допуска — Claude by the owner's subscription
        'claude-code' => 'CLAUDE_CODE_TOKEN',
        // spec: brief/models.md#google-по-подписке — models of the owner's Google Antigravity plan
        'antigravity' => 'ANTIGRAVITY_TOKEN',
        // spec: brief/internet.md#сервис-whisper-без-настройки — speech recognition on this host
        'whisper' => 'WHISPER_TOKEN',
        // spec: brief/internet.md#сервис-nemotron-без-настройки — speech recognised while it is spoken, on this host
        'nemotron' => 'NEMOTRON_TOKEN',
        // spec: brief/internet.md#сервис-parakeet-без-настройки — Parakeet and Nemotron models on this host
        'parakeet' => 'PARAKEET_TOKEN',
        // spec: brief/internet.md#сервис-voiceprint-без-настройки — who speaks and whose voice, on this host
        'voiceprint' => 'VOICEPRINT_TOKEN',
        // spec: brief/models.md#локальные-модели — local models of the owner, the provider llamacpp
        'llama' => 'LLAMA_TOKEN',
        // spec: brief/channels.md#здоровье-локального-сервера-bot-api — up while the bot answers through it
        'telegram-api' => 'TELEGRAM_API_URL',
    ];

    /**
     * What a running module gives the agent, when it is more than its name says.
     * spec: brief/internet.md#монтаж-видео — media-video edits videos
     */
    private const GIVES = ['media-video' => 'self.modules.media_video'];

    /**
     * @param array<string, bool> $states the modules that are set up: whether each is up
     * @return list<string>
     */
    public static function lines(array $states): array {
        $lines = [];
        foreach (self::KNOWN as $name => $variable) {
            $lines[] = '- ' . $name . ': ' . match ($states[$name] ?? null) {
                true => t('self.modules.up') . (isset(self::GIVES[$name]) ? ' — ' . t(self::GIVES[$name]) : ''),
                false => t('self.modules.down'),
                null => sprintf(t('self.modules.off'), $name, $variable),
            };
        }
        foreach ($states as $name => $up) {
            if (!isset(self::KNOWN[$name])) {
                $lines[] = '- ' . $name . ': ' . ($up ? t('self.modules.up') : t('self.modules.down'));
            }
        }
        return $lines;
    }
}
