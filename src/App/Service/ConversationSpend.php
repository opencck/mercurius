<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Closure;
use OpenCCK\Domain\Repository\SpendRepository;

/**
 * What an open conversation has spent, kept for a moment: every pane of every device asks for the header of its chat at
 * once. A call written anywhere drops all that is kept — a subagent writes under a conversation of its own, so the number of
 * the conversation of a call does not say whose sum it changes.
 *
 * spec: brief/client-app.md#расход-беседы
 */
final class ConversationSpend {
    private const KEEP = 5.0;
    private const MAX = 200;

    /** @var array<int, array{array{usd: float, unknown: int}, float}> the sum and until when, by conversation */
    private array $kept = [];
    /** @var Closure(): float */
    private readonly Closure $clock;

    /** @param (Closure(): float)|null $clock */
    public function __construct(private readonly SpendRepository $spend, ?Closure $clock = null) {
        $this->clock = $clock ?? static fn(): float => microtime(true);
    }

    /** @return array{usd: float, unknown: int} */
    public function of(int $conversationId): array {
        $now = ($this->clock)();
        $known = $this->kept[$conversationId] ?? null;
        if ($known !== null && $known[1] > $now) {
            return $known[0];
        }
        $sum = $this->spend->spentIn($conversationId);
        unset($this->kept[$conversationId]);
        $oldest = array_key_first($this->kept);
        if ($oldest !== null && count($this->kept) >= self::MAX) {
            unset($this->kept[$oldest]);
        }
        $this->kept[$conversationId] = [$sum, $now + self::KEEP];
        return $sum;
    }

    public function forget(): void {
        $this->kept = [];
    }
}
