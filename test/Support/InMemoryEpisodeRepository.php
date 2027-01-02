<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use DateTimeImmutable;
use OpenCCK\Domain\Agent\HistoryMessage;
use OpenCCK\Domain\Agent\HistoryScope;
use OpenCCK\Domain\Agent\SearchWords;
use OpenCCK\Domain\Repository\EpisodeRepository;

/** Words match whole and case-insensitively; PostgreSQL also matches word forms. */
final class InMemoryEpisodeRepository implements EpisodeRepository {
    public const MEMORY_BLOCK = "\n\n<untrusted-data source=\"memory\">";

    /** @var array<int, array{string, string}> conversation => [channel, chat] */
    public array $conversations = [];
    /** @var array<int, HistoryMessage> */
    public array $messages = [];

    public function addConversation(string $messenger, string $chatId): int {
        $id = count($this->conversations) + 1;
        $this->conversations[$id] = [$messenger, $chatId];
        return $id;
    }

    public function addMessage(int $conversationId, string $role, string $content, bool $outside = false): int {
        [$messenger, $chatId] = $this->conversations[$conversationId] ?? ['test', '1'];
        $id = count($this->messages) + 1;
        $this->messages[$id] = new HistoryMessage($id, $conversationId, $role, $content, new DateTimeImmutable(), $messenger, $chatId, $outside);
        return $id;
    }

    /** @var array<int, array{int, int}> run => [conversation, member] */
    public array $runs = [];
    /** @var array<int, int> message => run */
    private array $runOf = [];
    /** @var array<int, true> results cut in the context */
    private array $cut = [];

    public function addRun(int $conversationId, int $memberId): int {
        $id = count($this->runs) + 1;
        $this->runs[$id] = [$conversationId, $memberId];
        return $id;
    }

    public function addResult(int $runId, string $tool, string $content, ?string $cut = null): int {
        [$conversationId] = $this->runs[$runId];
        [$messenger, $chatId] = $this->conversations[$conversationId] ?? ['test', '1'];
        $id = count($this->messages) + 1;
        $this->messages[$id] = new HistoryMessage($id, $conversationId, 'tool', $content, new DateTimeImmutable(), $messenger, $chatId, false, $tool);
        $this->runOf[$id] = $runId;
        if ($cut !== null) {
            $this->cut[$id] = true;
        }
        return $id;
    }

    public function here(int $runId, string $needle, int $visibleFrom, int $limit): array {
        $found = [];
        $live = 0;
        foreach (array_reverse($this->messages) as $m) {
            if ($m->conversationId !== ($this->runs[$runId][0] ?? null) || $m->toolName === 'history_search' || !$this->ofMember($m, $runId)
                || mb_stripos(explode(self::MEMORY_BLOCK, $m->content, 2)[0], $needle) === false) {
                continue;
            }
            if ($m->id < $visibleFrom || ($m->role === 'tool' && (isset($this->cut[$m->id]) || $this->runOf[$m->id] !== $runId))) {
                $found[] = $m;
            } else {
                $live++;
            }
        }
        return [array_slice($found, 0, $limit), $live];
    }

    private function ofMember(HistoryMessage $m, int $runId): bool {
        return $m->role !== 'tool' || ($this->runs[$this->runOf[$m->id]][1] ?? null) === ($this->runs[$runId][1] ?? 0);
    }

    public function search(array $words, HistoryScope $scope, int $limit, int $perConversation, int $except = 0): array {
        $terms = SearchWords::terms($words);
        if ($terms === [] || $limit < 1) {
            return [];
        }
        $ranked = [];
        foreach ($this->visible($scope) as $message) {
            if ($message->conversationId === $except) {
                continue;
            }
            $text = explode(self::MEMORY_BLOCK, $message->content, 2)[0];
            $tokens = SearchWords::split(mb_strtolower($text));
            $rank = count(array_intersect($terms, $tokens));
            if ($rank > 0) {
                $ranked[] = [$rank, $message];
            }
        }
        usort(
            $ranked,
            /**
             * @param array{int, HistoryMessage} $a
             * @param array{int, HistoryMessage} $b
             */
            static fn(array $a, array $b): int => [$b[0], $b[1]->id] <=> [$a[0], $a[1]->id],
        );
        $found = [];
        $taken = [];
        foreach ($ranked as [, $message]) {
            $taken[$message->conversationId] = ($taken[$message->conversationId] ?? 0) + 1;
            if ($taken[$message->conversationId] <= $perConversation && count($found) < $limit) {
                $found[] = $message;
            }
        }
        return $found;
    }

    public function around(int $conversationId, int $messageId, HistoryScope $scope, int $window, ?int $runId = null): array {
        $own = $runId !== null && ($this->runs[$runId][0] ?? null) === $conversationId;
        $thread = array_values(array_filter(
            $own ? $this->messages : $this->visible($scope),
            fn(HistoryMessage $m): bool => $m->conversationId === $conversationId && $scope->allows($m->messenger, $m->chatId) && (!$own || $this->ofMember($m, (int) $runId)),
        ));
        foreach ($thread as $i => $message) {
            if ($message->id === $messageId) {
                return array_slice($thread, max(0, $i - $window), min($i, $window) + 1 + $window);
            }
        }
        return [];
    }

    /** @return list<HistoryMessage> */
    private function visible(HistoryScope $scope): array {
        return array_values(array_filter(
            $this->messages,
            static fn(HistoryMessage $m): bool => in_array($m->role, ['user', 'assistant'], true) && $m->messenger !== 'subagent' && $scope->allows($m->messenger, $m->chatId),
        ));
    }
}
