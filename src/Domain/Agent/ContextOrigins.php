<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Agent;

/**
 * Where the text a conversation carries came from: whose words are in it and which outside sources its runs read.
 *
 * spec: brief/agent-loop.md#происхождение-контекста
 */
final class ContextOrigins {
    /** The mark every run of a group had before: its people narrow the rights instead. Kept for the runs that carry it. */
    public const GROUP = 'group chat';
    /**
     * Somebody who is no active member of the agent wrote here, or a text was forwarded, or a bot answered.
     *
     * spec: brief/agent-loop.md#чужое-сообщение-в-группе
     */
    public const OUTSIDER = 'group outsider';
    /** a mark names its sources, and a long conversation reads many pages */
    private const SOURCES = 20;

    /**
     * @param list<int> $members 0 - someone the agent does not know
     * @param list<string> $outside
     */
    private function __construct(public readonly array $members, public readonly array $outside) {}

    /**
     * @param list<int> $members
     * @param list<string> $marks marks of runs as they are stored: sources through a comma
     */
    public static function of(array $members, array $marks): self {
        $sources = array_filter(explode(', ', implode(', ', $marks)), static fn(string $source): bool => $source !== '' && $source !== self::GROUP);
        return new self(array_values(array_unique($members)), array_slice(array_values(array_unique($sources)), 0, self::SOURCES));
    }
}
