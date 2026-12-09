<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Project;

/**
 * A project of the owner: its goal, status and brief — the text about the project that goes into the context. Memory keeps no second copy: layer 2 is this entity.
 *
 * spec: brief/memory.md#проекты-и-отношение-участника-к-проекту
 */
final class Project {
    public const ACTIVE = 'active';
    public const PAUSED = 'paused';
    public const DONE = 'done';
    public const STATUSES = [self::ACTIVE, self::PAUSED, self::DONE];
    public const NAME_MAX = 100;
    public const GOAL_MAX = 1000;
    public const BRIEF_MAX = 2000;

    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly string $goal,
        public readonly string $status,
        public readonly string $brief,
        public readonly int $updatedAt,
        /** null — the agent's owner; otherwise the member the project belongs to */
        public readonly ?int $ownerId = null,
        /** an active skill loaded into the context of the project's chats and forum topics; '' — none */
        public readonly string $skill = '',
    ) {}

    /** The owner of the agent sees every project; a member only their own. */
    public function visibleTo(\OpenCCK\Domain\Entity\Member $member): bool {
        return $member->isAgentOwner() || $this->ownerId === $member->id;
    }

    /**
     * How far a member goes in the project: the owner of the agent and the owner of the project own it, a member
     * has the level they were given, anyone else has none.
     *
     * spec: brief/participants.md#доступ-к-проектам-и-передача
     */
    public function levelOf(\OpenCCK\Domain\Entity\Member $member, ?string $given): ?ProjectLevel {
        if ($this->visibleTo($member)) {
            return ProjectLevel::Owner;
        }
        return $given === null ? null : ProjectLevel::given($given);
    }

    /** The filter for a member: null — the owner, who sees everything. */
    public static function scopeOf(\OpenCCK\Domain\Entity\Member $member): ?int {
        return $member->isAgentOwner() ? null : $member->id;
    }
}
