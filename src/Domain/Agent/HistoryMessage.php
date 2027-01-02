<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Agent;

use DateTimeImmutable;

/**
 * A message of a past conversation, as history search returns it.
 *
 * spec: brief/memory.md#как-сделано-история-бесед-и-поиск
 */
final class HistoryMessage {
    public function __construct(
        public readonly int $id,
        public readonly int $conversationId,
        /** user, assistant or — in the reader's own conversation — tool */
        public readonly string $role,
        public readonly string $content,
        public readonly DateTimeImmutable $createdAt,
        public readonly string $messenger,
        public readonly string $chatId,
        /** it belongs to a run that read outside data: its words may repeat them */
        public readonly bool $outside = false,
        /** the tool whose result it is */
        public readonly ?string $toolName = null,
    ) {}
}
