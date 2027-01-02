<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Context;

use Closure;
use OpenCCK\Domain\Agent\ConversationMeta;
use OpenCCK\Domain\Repository\ContextLimitRepository;
use OpenCCK\Domain\Repository\ConversationRepository;

/**
 * The former pair a conversation goes by, where a level still has it: its project's, else in a private chat its member's,
 * else the agent's; each of the two values separately. New values are kept whole (ContextPoints).
 *
 * spec: brief/agent-loop.md#объём-беседы-и-порог-сжатия
 */
final class ContextLimits {
    /** a conversation holds at least this many tokens: below it the system prompt and a turn do not fit */
    public const MIN_TOKENS = 8000;
    public const MIN_PERCENT = 10;
    public const MAX_PERCENT = 95;

    /**
     * @param Closure(ConversationMeta): ?int $project the active project of the conversation's place
     * @param Closure(): array{?int, ?int} $agent the agent's own tokens and percent; null — the model's window, 75% (50% from 512K)
     */
    public function __construct(
        private readonly ContextLimitRepository $limits,
        private readonly ConversationRepository $conversations,
        private readonly Closure $project,
        private readonly Closure $agent,
    ) {}

    /** @return array{?int, ?int} tokens and percent */
    public function of(int $conversationId): array {
        [$tokens, $percent] = ($this->agent)();
        $meta = $this->conversations->meta($conversationId);
        if ($meta === null) {
            return [$tokens, $percent];
        }
        $project = ($this->project)($meta);
        $own = match (true) {
            $project !== null => $this->limits->get(ContextLimitRepository::PROJECT, $project),
            $this->conversations->privateChat($conversationId) === true => $this->limits->get(ContextLimitRepository::MEMBER, $meta->memberId),
            default => [null, null],
        };
        return [$own[0] ?? $tokens, $own[1] ?? $percent];
    }

    /** @return array{?int, ?int} the agent's own tokens and percent: what a place without its own goes by */
    public function agent(): array {
        return ($this->agent)();
    }
}
