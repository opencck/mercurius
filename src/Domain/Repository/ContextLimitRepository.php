<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

/**
 * The compaction point of a project or of a member's private chats; null — the agent's. A row of before may have the
 * former pair instead: tokens a conversation holds in the context and the percent of them at which compaction starts.
 *
 * spec: brief/agent-loop.md#уровни-точки-сжатия
 */
interface ContextLimitRepository {
    public const PROJECT = 'project';
    public const MEMBER = 'member';

    /** @return array{?int, ?int} the former tokens and percent */
    public function get(string $kind, int $id): array;

    /** The value as it is written: "auto", "40%", "400000"; null — none. */
    public function point(string $kind, int $id): ?string;

    /** Keeps the value in place of the former pair; null — the level has nothing of its own any more. */
    public function setPoint(string $kind, int $id, ?string $point): void;
}
