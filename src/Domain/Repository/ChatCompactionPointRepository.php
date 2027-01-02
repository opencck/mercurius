<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

/**
 * The compaction point chosen for a chat and the share the agent moved it to, by the place of the chat.
 *
 * spec: brief/agent-loop.md#точка-сжатия-чата
 */
interface ChatCompactionPointRepository {
    /** @return array{point: ?string, moved: ?int, run: ?int}|null null — the chat goes by its project, its member, the agent */
    public function find(string $messenger, string $chatId, string $threadId = ''): ?array;

    /** The value of a person; what the agent moved goes with any change of it. */
    public function set(string $messenger, string $chatId, string $threadId, string $point, int $by): void;

    /** The value and the move are gone. */
    public function reset(string $messenger, string $chatId, string $threadId = ''): bool;

    public function move(string $messenger, string $chatId, string $threadId, int $percent, string $reason, int $runId): void;

    /** The move was made for a conversation that is over; the value of a person stays. */
    public function forgetMove(string $messenger, string $chatId, string $threadId = ''): void;
}
