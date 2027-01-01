<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Agent;

/**
 * What a request of the loop was for: only a usual one leaves the cache the next one reads.
 *
 * spec: brief/operations.md#наблюдение-запроса-и-причина-промаха-кеша
 */
enum RequestKind: string {
    /** a usual turn: the next request repeats it */
    case Turn = 'turn';
    /** a repeat with a one-off note at the end or with less effort: nothing repeats it */
    case Once = 'once';
    /** the call after a limit, without tools */
    case Closing = 'closing';
}
