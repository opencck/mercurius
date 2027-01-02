<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use OpenCCK\Domain\Agent\HistoryMessage;
use OpenCCK\Domain\Agent\HistoryScope;

/**
 * Past conversations as episodes: the messages themselves, searched by words. Subagents' conversations and tool
 * results are not searched; the reader's own conversation is, where it left the context.
 *
 * spec: brief/memory.md#как-сделано-история-бесед-и-поиск — layer 6
 */
interface EpisodeRepository {
    /**
     * Messages matching any of the words, best first, at most $perConversation from one conversation. The
     * conversation $except is skipped: the reader has it in its context, and its own question would match first.
     *
     * @param list<string> $words
     * @return list<HistoryMessage>
     */
    public function search(array $words, HistoryScope $scope, int $limit, int $perConversation, int $except = 0): array;

    /**
     * The message and up to $window messages before and after it in its conversation; [] when the reader may not see it.
     *
     * With $runId, a run of this very conversation, the results of tools are read too: those of runs of the same member
     * only, the agent owner's included — a result may have been got with rights of its own.
     *
     * @return list<HistoryMessage>
     */
    public function around(int $conversationId, int $messageId, HistoryScope $scope, int $window, ?int $runId = null): array;

    /**
     * What the conversation of the run holds and its request no longer does: messages before $visibleFrom, results that
     * were cut, results of its earlier runs. The text is looked for as it is, without regard to case, the newest first.
     * The second value counts the matches the request still shows. Results of tools are of runs of the same member only.
     *
     * spec: brief/memory.md#ушедшее-из-контекста
     *
     * @return array{list<HistoryMessage>, int}
     */
    public function here(int $runId, string $needle, int $visibleFrom, int $limit): array;
}
