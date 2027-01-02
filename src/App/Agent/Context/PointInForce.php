<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Context;

/**
 * The compaction point a conversation goes by, and the level it is set at.
 *
 * spec: brief/agent-loop.md#уровни-точки-сжатия
 */
final class PointInForce {
    public const CHAT = 'chat';
    public const PROJECT = 'project';
    public const MEMBER = 'member';
    public const AGENT = 'agent';
    public const BUILT_IN = 'default';

    /**
     * @param CompactionPoint|null $value null — the former count: a volume and a percent of it over the prompt and the tools
     * @param int|null $tokens the former volume, $percent of it — the former threshold; null — their defaults
     * @param int|null $moved the percent the agent moved "auto" to
     * @param int|null $ceiling tokens a point that is not the chat's own never passes; null — no ceiling
     */
    public function __construct(
        public readonly ?CompactionPoint $value,
        public readonly string $source,
        public readonly ?int $tokens = null,
        public readonly ?int $percent = null,
        public readonly ?int $moved = null,
        public readonly ?int $ceiling = null,
    ) {}

    public function isAuto(): bool {
        return $this->value?->kind === CompactionPoint::AUTO;
    }
}
