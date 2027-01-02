<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Context;

use Closure;
use OpenCCK\Domain\Agent\ConversationMeta;
use OpenCCK\Domain\Repository\ChatCompactionPointRepository;
use OpenCCK\Domain\Repository\ContextLimitRepository;
use OpenCCK\Domain\Repository\ConversationRepository;

/**
 * The compaction point of a conversation by its levels: the chat, its project, in a private chat without a project its
 * member, the agent. The nearest level that has a value wins whole. A level that only has the former volume and percent
 * is counted the former way until a new value is set there.
 *
 * spec: brief/agent-loop.md#уровни-точки-сжатия
 * No counterpart in the references: hermes has one threshold of the installation and its overrides by model.
 */
final class ContextPoints {
    /** What holds where nothing is set: null — the former count, 'auto' — the share of the window. */
    private const BUILT_IN = null;

    /**
     * @param Closure(ConversationMeta): ?int $project the active project of the conversation's place
     * @param Closure(): array{?CompactionPoint, ?int} $agent the agent's own point and the ceiling of every level but the chat
     */
    public function __construct(
        private readonly ContextLimits $former,
        private readonly ContextLimitRepository $limits,
        private readonly ConversationRepository $conversations,
        private readonly Closure $project,
        private readonly Closure $agent,
        private readonly ?ChatCompactionPointRepository $chats = null,
    ) {}

    public function of(int $conversationId): PointInForce {
        [$own, $ceiling] = ($this->agent)();
        $meta = $this->conversations->meta($conversationId);
        if ($meta === null) {
            return $this->agentLevel($own, $ceiling, $conversationId);
        }
        $chat = $this->chats?->find($meta->messenger, $meta->chatId, $meta->threadId);
        $point = $chat === null || $chat['point'] === null ? null : CompactionPoint::parse($chat['point']);
        $moved = $chat['moved'] ?? null;
        if ($point !== null) {
            return new PointInForce($point, PointInForce::CHAT, moved: $moved);
        }
        $above = $this->aboveTheChat($meta, $own, $ceiling);
        return $above->isAuto() && $moved !== null ? new PointInForce($above->value, $above->source, moved: $moved, ceiling: $above->ceiling) : $above;
    }

    private function aboveTheChat(ConversationMeta $meta, ?CompactionPoint $own, ?int $ceiling): PointInForce {
        $project = ($this->project)($meta);
        [$kind, $id, $source] = match (true) {
            $project !== null => [ContextLimitRepository::PROJECT, $project, PointInForce::PROJECT],
            $this->conversations->privateChat($meta->id) === true => [ContextLimitRepository::MEMBER, $meta->memberId, PointInForce::MEMBER],
            default => [null, 0, ''],
        };
        if ($kind !== null) {
            $stored = $this->limits->point($kind, $id);
            $point = $stored === null ? null : CompactionPoint::parse($stored);
            if ($point !== null) {
                return new PointInForce($point, $source, ceiling: $ceiling);
            }
            if ($this->limits->get($kind, $id) !== [null, null]) {
                return $this->formerly($source, $meta->id);
            }
        }
        return $this->agentLevel($own, $ceiling, $meta->id);
    }

    private function agentLevel(?CompactionPoint $own, ?int $ceiling, int $conversationId): PointInForce {
        if ($own !== null) {
            return new PointInForce($own, PointInForce::AGENT, ceiling: $ceiling);
        }
        if ($this->former->agent() !== [null, null]) {
            return $this->formerly(PointInForce::AGENT, $conversationId);
        }
        /** @var ?string $builtIn */
        $builtIn = self::BUILT_IN;
        return new PointInForce($builtIn === null ? null : CompactionPoint::parse($builtIn), PointInForce::BUILT_IN, ceiling: $builtIn === null ? null : $ceiling);
    }

    private function formerly(string $source, int $conversationId): PointInForce {
        [$tokens, $percent] = $this->former->of($conversationId);
        return new PointInForce(null, $source, $tokens, $percent);
    }
}
