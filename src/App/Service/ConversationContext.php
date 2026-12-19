<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use OpenCCK\Domain\Project\Project;

use function Mercurius\I18n\t;

/**
 * Where a private conversation works: the member's own context, the shared one of the owners, or a project.
 *
 * spec: brief/members.md#контекст-беседы-в-личном-чате
 */
final class ConversationContext {
    public const PERSONAL = 'personal';
    public const GLOBAL = \OpenCCK\Domain\Agent\WorkContext::GLOBAL;
    public const PROJECT = 'project';

    private function __construct(
        /** personal, global or project */
        public readonly string $kind,
        public readonly ?Project $project = null,
    ) {}

    public static function personal(): self {
        return new self(self::PERSONAL);
    }

    public static function global(): self {
        return new self(self::GLOBAL);
    }

    public static function project(Project $project): self {
        return new self(self::PROJECT, $project);
    }

    /** The value kept in the conversation: null — the member's own. */
    public function context(): ?string {
        return match ($this->kind) {
            self::GLOBAL => self::GLOBAL,
            self::PROJECT => \OpenCCK\Domain\Agent\WorkContext::project($this->project->id ?? 0),
            default => null,
        };
    }

    /**
     * The first line of each answer outside the member's own context. The client app shows the context of a chat in
     * its own header and status line: its answers carry no such line (decision of the owner of the agent 2026-12-19).
     *
     * spec: brief/client-app.md#контекст-беседы-в-клиентском-приложении
     */
    public function mark(string $messenger = ''): string {
        if ($messenger === \Mercurius\Messenger\Websocket\WebsocketMessenger::NAME) {
            return '';
        }
        return match ($this->kind) {
            self::GLOBAL => '🌐 global',
            self::PROJECT => '📁 ' . ($this->project->name ?? ''),
            default => '',
        };
    }

    /** The place in words, for the answers of /context and the tool. */
    public function title(): string {
        return match ($this->kind) {
            self::GLOBAL => t('place.name_global'),
            self::PROJECT => sprintf(t('place.name_project'), $this->project->name ?? ''),
            default => t('place.name_personal'),
        };
    }
}
