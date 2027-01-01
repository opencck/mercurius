<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Agent;

/**
 * Why a call read less from the prompt cache than the call before it left there.
 *
 * ref: references/hermes-agent/hermes_cli/observability/shared_metrics_contract.py@e96221fa:L657-L662
 *      (CACHE_BREAK_CAUSES) — a closed list; here the places where the request stopped repeating are named apart
 * spec: brief/operations.md#наблюдение-запроса-и-причина-промаха-кеша
 */
enum CacheMissCause: string {
    /** the history was compacted: a summary took its place */
    case Compaction = 'compaction';
    /** old tool results were cut */
    case Prune = 'prune';
    /** the model is new to the conversation */
    case Model = 'model';
    /** the thinking effort is another one */
    case Effort = 'effort';
    /** the tools or their descriptions changed */
    case Tools = 'tools';
    /** the system text changed */
    case System = 'system';
    /** the summary at the head of the history changed */
    case Summary = 'summary';
    /** the history of earlier runs begins or reads differently */
    case Window = 'window';
    /** a message of the run that was already sent changed */
    case Tail = 'tail';
    /** a closing call goes without tools */
    case Closing = 'closing';
    /** nothing changed, the cache was idle for longer than it is kept */
    case Expired = 'expired';
    /** nothing changed and the cache was fresh: the provider did not read it */
    case Provider = 'provider';
    /** the first call of the conversation */
    case First = 'first';
    /** the call before is not known */
    case Unknown = 'unknown';
}
