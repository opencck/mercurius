<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Context;

/** The compaction point of a conversation as it is counted now. */
final class PointNow {
    /** the value asked for less than the prompt with the tools takes */
    public const FLOOR = 'floor';
    public const CEILING = 'ceiling';

    /**
     * @param int $window the real window of the model
     * @param bool $known whether the catalog gave it
     * @param int|null $used tokens of the last request; null — there was none yet
     * @param self::FLOOR|self::CEILING|null $held what kept the point from being what the value says
     */
    public function __construct(
        public readonly PointInForce $in,
        public readonly string $model,
        public readonly int $window,
        public readonly bool $known,
        public readonly int $point,
        public readonly ?int $used,
        public readonly ?string $held,
    ) {}

    /** percent of the window */
    public function share(): int {
        return (int) round($this->point * 100 / max(1, $this->window));
    }
}
