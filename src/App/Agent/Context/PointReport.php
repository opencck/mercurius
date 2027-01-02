<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Context;

use Closure;

use function Mercurius\I18n\t;

/**
 * What the compaction point of a conversation comes to now: for the header of a chat in the client app, the command and
 * the tools — one count for all of them, the one the compactor goes by.
 *
 * spec: brief/agent-loop.md#точка-сжатия
 */
final class PointReport {
    /**
     * @param Closure(int): string $modelOf the model the conversation is led by now
     * @param Closure(string): int $formerWindow the window of a model the former count goes by
     * @param Closure(string): int $window the real window of a model
     * @param Closure(string): bool $known whether the catalog knows it
     * @param Closure(int): ?array{model: string, tokens: int, fixed: ?int} $lastPrompt the last request of a conversation
     */
    public function __construct(
        private readonly ContextPoints $points,
        private readonly Closure $modelOf,
        private readonly Closure $formerWindow,
        private readonly Closure $window,
        private readonly Closure $known,
        private readonly Closure $lastPrompt,
    ) {}

    public function of(int $conversationId): PointNow {
        $in = $this->points->of($conversationId);
        $last = ($this->lastPrompt)($conversationId);
        $model = ($this->modelOf)($conversationId);
        $window = max(1, ($this->window)($model));
        $fixed = $last['fixed'] ?? 0;
        $former = max(1, ($this->formerWindow)($model));
        return new PointNow($in, $model, $window, ($this->known)($model), ContextBudget::point($in, $window, $former, $fixed), $last['tokens'] ?? null, ContextBudget::held($in, $window, $fixed));
    }

    /** What holds in a conversation, in words: the point, its share of the window, the value and the level it is set at. */
    public function line(int $conversationId): string {
        $now = $this->of($conversationId);
        $in = $now->in;
        $value = $in->value === null
            ? ($in->source === PointInForce::BUILT_IN ? t('agent.context_point.unset') : sprintf(t('agent.context_point.former'), $in->tokens === null ? '—' : self::number($in->tokens), $in->percent === null ? '—' : $in->percent . '%'))
            : (string) $in->value;
        return sprintf(t('agent.context_point.in_force'), self::number($now->point), $now->share(), $now->model, self::number($now->window), $value, t('agent.context_point.source.' . $in->source))
            . ($in->isAuto() && $in->moved !== null ? sprintf(t('agent.context_point.moved'), min(CompactionPoint::AUTO_MAX, max(CompactionPoint::AUTO_MIN, $in->moved))) : '')
            . ($in->isAuto() && $now->window < CompactionPoint::BIG_WINDOW ? t('agent.context_point.small_window') : '')
            . match ($now->held) {
                PointNow::FLOOR => t('agent.context_point.floor'),
                PointNow::CEILING => sprintf(t('agent.context_point.ceiling'), self::number($in->ceiling ?? 0)),
                default => '',
            }
            . ($now->known ? '' : sprintf(t('agent.context_point.unknown_window'), $now->model));
    }

    private static function number(int $n): string {
        return number_format($n, 0, '.', ' ');
    }
}
