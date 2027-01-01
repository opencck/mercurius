<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Agent;

/**
 * Where the text a conversation carries came from: whose words are in it and which outside sources its runs read.
 *
 * spec: brief/agent-loop.md#происхождение-контекста
 */
final class ContextOrigins {
    /** The mark of a group is about its people, and they narrow the rights instead (spec: brief/channels.md#права-запуска-в-группе). */
    public const GROUP = 'group chat';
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
