<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Agent;

use DateTimeImmutable;

/**
 * What spend to sum and how to split it: by topic, chat, project, member, model or day; for [from, to); for one
 * member and one place (a chat, a topic) or all.
 *
 * spec: brief/operations.md#расход-что-знает-агент — spend by topics, projects, members and periods
 */
final class SpendQuery {
    public const BY = ['topic', 'chat', 'project', 'member', 'model', 'day'];

    /**
     * @param value-of<self::BY>|string $by
     * @param ?array{string, string, string} $place channel, chat, topic ('' — the whole chat)
     */
    public function __construct(
        public readonly string $by,
        public readonly DateTimeImmutable $from,
        public readonly DateTimeImmutable $to,
        public readonly ?int $memberId = null,
        public readonly ?array $place = null,
    ) {}
}
