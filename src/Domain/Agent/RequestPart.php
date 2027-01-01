<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Agent;

/**
 * A part of a request that may differ from the request before, in the order a provider reads them.
 *
 * spec: brief/operations.md#наблюдение-запроса-и-причина-промаха-кеша
 */
enum RequestPart: string {
    case Effort = 'effort';
    case Tools = 'tools';
    case System = 'system';
    /** the messages before the run: the summary and the history */
    case Head = 'head';
    /** the messages after the head */
    case Tail = 'tail';
}
