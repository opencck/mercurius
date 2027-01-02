<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Context;

use DomainException;
use OpenCCK\App\Service\ChatChoices;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\ContextLimitRepository;

use function Mercurius\I18n\t;

/**
 * The compaction point of a project and of a member's private chats, set through the agent. A point raised over the
 * former window makes every step cost the owner of the agent more, so it takes the right to choose models; whether the
 * member owns the project is the tool's check.
 *
 * spec: brief/agent-loop.md#уровни-точки-сжатия
 */
final class LevelPoints {
    /** a word that takes the value of a level away */
    public const RESET = 'reset';

    /** @param int $former tokens anyone may set: LLM_CONTEXT_WINDOW */
    public function __construct(
        private readonly ContextLimitRepository $limits,
        private readonly PointReport $report,
        private readonly int $former,
    ) {}

    /**
     * @param ContextLimitRepository::PROJECT|ContextLimitRepository::MEMBER $kind
     * @throws DomainException not a value, or no right to one so high
     */
    public function set(Member $by, string $kind, int $id, string $value): void {
        $point = self::read($value);
        if ($point !== null && $point->above($this->former) && !ChatChoices::may($by)) {
            throw new DomainException(sprintf(t('agent.context_point.needs_right'), number_format($this->former, 0, '.', ' ')));
        }
        $this->limits->setPoint($kind, $id, $point === null ? null : (string) $point);
    }

    /** What is set at a level; null — nothing. */
    public function value(string $kind, int $id): ?string {
        return $this->limits->point($kind, $id);
    }

    /** What holds in the conversation the member asks in. */
    public function line(int $conversationId): string {
        return $this->report->line($conversationId);
    }

    /**
     * A value as a person or a model writes it; null — back to the level above.
     *
     * @throws DomainException not a value
     */
    public static function read(string $value): ?CompactionPoint {
        $value = trim($value);
        if ($value === '' || in_array(strtolower($value), [self::RESET, 'default'], true)) {
            return null;
        }
        return CompactionPoint::parse($value) ?? throw new DomainException(t('agent.context_point.bad'));
    }
}
