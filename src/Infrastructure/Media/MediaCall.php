<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Media;

use Amp\Cancellation;
use Closure;

/**
 * Where a media model call is counted: the conversation and the run (null — before a run), and its cancellation.
 * $spent hears what the call cost when it is recorded (null — unknown) and its tokens: a call made for a neighbour
 * tells it its price and counts its tokens against its limit.
 */
final class MediaCall {
    /** @param (Closure(?float, int, int): void)|null $spent the cost, the tokens in and out */
    public function __construct(
        public readonly ?int $conversationId,
        public readonly ?int $runId,
        public readonly Cancellation $cancellation,
        public readonly ?Closure $spent = null,
    ) {}
}
