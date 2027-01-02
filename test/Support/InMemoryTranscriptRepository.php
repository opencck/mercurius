<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use Closure;
use Mercurius\Llm\Message;
use Mercurius\Llm\MessageRole;
use Mercurius\Llm\ToolCall;
use OpenCCK\Domain\Agent\MessageView;
use OpenCCK\Domain\Agent\StoredToolCall;
use OpenCCK\Domain\Agent\TranscriptEntry;
use OpenCCK\Domain\Agent\ToolCallStatus;
use OpenCCK\Domain\Repository\TranscriptRepository;

final class InMemoryTranscriptRepository implements TranscriptRepository {
    /** @var list<array{conversation: int, run: ?int, message: Message}> */
    public array $messages = [];
    /** @var array<int, array<string, StoredToolCall>> */
    public array $calls = [];
    /** @var array<int, list<\OpenCCK\Domain\Agent\SteeringNote>> */
    public array $inboxes = [];
    /** @var array<int, string> message id => text the model gets instead */
    public array $compact = [];
    /** @var (Closure(): void)|null called first in appendAssistant; throw from it to test save-before-execute */
    public ?Closure $beforeAssistant = null;
    /** @var (Closure(): void)|null called first in appendToolResult */
    public ?Closure $beforeToolResult = null;
    /** @var (Closure(): void)|null called first in appendUser */
    public ?Closure $beforeUser = null;
    /** @var list<MessageView|null> of the user messages, in order */
    public array $views = [];
    /** @var array<int, ?string> message id => what people said in it */
    public array $words = [];
    /** @var list<array{int, string, int}> lines with a channel message id: conversation, text, unix seconds */
    private array $spoken = [];
    /** @var array<int, int> conversation => its person; a conversation not here belongs to the person of its number */
    public array $agentOwners = [];

    public function appendUser(int $conversationId, ?int $runId, string $content, ?string $externalId = null, ?MessageView $view = null, ?string $words = null): int {
        if ($this->beforeUser !== null) {
            ($this->beforeUser)();
        }
        $this->messages[] = ['conversation' => $conversationId, 'run' => $runId, 'message' => Message::user($content)];
        if ($externalId !== null) {
            $this->spoken[] = [$conversationId, $words ?? $content, time()];
        }
        $this->views[] = $view;
        $this->words[count($this->messages)] = $words;
        return count($this->messages);
    }

    public function spokenBy(int $memberId, int $since, int $limit): array {
        $lines = [];
        foreach (array_reverse($this->spoken) as [$conversation, $content, $at]) {
            if (($this->agentOwners[$conversation] ?? $conversation) === $memberId && $at >= $since && count($lines) < $limit) {
                $lines[] = [$content, $at];
            }
        }
        return $lines;
    }

    public function appendAssistant(int $conversationId, int $runId, string $text, array $calls, string $reasoning = ''): void {
        if ($this->beforeAssistant !== null) {
            ($this->beforeAssistant)();
        }
        $toolCalls = array_map(static fn(StoredToolCall $c): ToolCall => new ToolCall($c->callId, $c->name, $c->argumentsJson, $c->signature), $calls);
        $this->messages[] = ['conversation' => $conversationId, 'run' => $runId, 'message' => Message::assistant($text, $toolCalls, $calls === [] ? '' : $reasoning)];
        foreach ($calls as $call) {
            $this->calls[$runId][$call->callId] = $call;
        }
    }

    public function startCall(int $runId, string $callId): void {
        $this->setStatus($runId, $callId, ToolCallStatus::Running, true);
        $this->began[$runId][$callId] = count($this->began[$runId] ?? []);
    }

    public function setCallStatus(int $runId, string $callId, ToolCallStatus $status): void {
        $this->setStatus($runId, $callId, $status);
    }

    /** @var list<string> ids of calls the policy refused */
    public array $refused = [];

    /** @var array<string, int|null> milliseconds each call took by itself; null — it did not run */
    public array $durations = [];

    public function appendToolResult(int $conversationId, int $runId, string $callId, ToolCallStatus $status, string $content, bool $refused = false, ?int $durationMs = null, ?string $resultPath = null, ?string $preview = null): void {
        $this->durations[$callId] = $durationMs;
        if ($refused) {
            $this->refused[] = $callId;
        }
        if ($this->beforeToolResult !== null) {
            ($this->beforeToolResult)();
        }
        $this->messages[] = ['conversation' => $conversationId, 'run' => $runId, 'message' => Message::toolResult($callId, $content)];
        $this->previews[$callId] = mb_substr($preview ?? $content, 0, 300);
        $this->setStatus($runId, $callId, $status);
    }

    public function runMessages(int $runId): array {
        return array_map(static fn(TranscriptEntry $e): Message => $e->message, $this->runEntries($runId));
    }

    public function runEntries(int $runId, int $afterId = 0): array {
        $entries = [];
        foreach ($this->messages as $index => $row) {
            $id = $index + 1;
            if ($row['run'] === $runId && $id > $afterId) {
                $entries[] = $this->entry($id, $row['message'], $row['run']);
            }
        }
        return $entries;
    }

    public function historyEntries(int $conversationId, int $beforeRunId, int $limit, int $afterId = 0): array {
        $entries = [];
        foreach ($this->messages as $index => $row) {
            $message = $row['message'];
            if ($row['conversation'] !== $conversationId || ($row['run'] !== null && $row['run'] >= $beforeRunId) || $index + 1 <= $afterId) {
                continue;
            }
            if ($message->role === MessageRole::User || ($message->role === MessageRole::Assistant && $message->toolCalls === [] && $message->content !== '')) {
                $entries[] = $this->entry($index + 1, $message, null);
            }
        }
        return array_slice($entries, -$limit);
    }

    public ?InMemoryRunRepository $runs = null;

    public function contextOrigins(int $conversationId, int $afterId): \OpenCCK\Domain\Agent\ContextOrigins {
        $members = [];
        $marks = [];
        $user = -1;
        foreach ($this->messages as $index => $row) {
            $user += $row['message']->role === MessageRole::User ? 1 : 0;
            $run = $row['run'] === null ? null : $this->runs?->find($row['run']);
            if ($row['conversation'] === $conversationId && $index + 1 > $afterId && $run !== null && $run->parentRunId === null) {
                array_push($members, $run->memberId, ...$run->narrowedBy);
                if ($row['message']->role === MessageRole::User) {
                    array_push($members, ...($this->views[$user]->authors ?? []));
                }
                $marks[] = $run->outside ?? '';
            }
        }
        return \OpenCCK\Domain\Agent\ContextOrigins::of($members, $marks);
    }

    public function compactContent(int $messageId, string $content): void {
        $this->compact[$messageId] = $content;
    }

    public function originals(array $ids): array {
        $texts = [];
        foreach ($ids as $id) {
            $row = $this->messages[$id - 1] ?? null;
            if ($row !== null) {
                $texts[$id] = $row['message']->content;
            }
        }
        return $texts;
    }

    public function redactCalls(string $text, string $replacement): int {
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        $from = substr(json_encode($text, $flags), 1, -1);
        $to = substr(json_encode($replacement, $flags), 1, -1);
        $changed = 0;
        $rows = [];
        foreach ($this->messages as $row) {
            $m = $row['message'];
            $calls = [];
            $touched = false;
            foreach ($m->toolCalls as $call) {
                if ($text !== '' && str_contains($call->argumentsJson, $from)) {
                    $call = new \Mercurius\Llm\ToolCall($call->id, $call->name, str_replace($from, $to, $call->argumentsJson), $call->signature);
                    $touched = true;
                }
                $calls[] = $call;
            }
            if ($touched) {
                $row['message'] = new Message($m->role, $m->content, $calls, $m->toolCallId);
                $changed++;
            }
            $rows[] = $row;
        }
        $this->messages = $rows;
        return $changed;
    }

    /** @var array<string, string> the beginnings of the results, by the id of the call */
    public array $previews = [];

    public function redactPreviews(string $text, string $replacement): int {
        $changed = 0;
        foreach ($this->previews as $call => $preview) {
            if ($text !== '' && str_contains($preview, $text)) {
                $this->previews[$call] = str_replace($text, $replacement, $preview);
                $changed++;
            }
        }
        return $changed;
    }

    public function redact(string $text, string $replacement): int {
        $changed = 0;
        $messages = [];
        foreach ($this->messages as $row) {
            $m = $row['message'];
            if ($text !== '' && str_contains($m->content, $text)) {
                $row['message'] = new Message($m->role, str_replace($text, $replacement, $m->content), $m->toolCalls, $m->toolCallId);
                $changed++;
            }
            $messages[] = $row;
        }
        $this->messages = $messages;
        foreach ($this->words as $id => $words) {
            $this->words[$id] = $words === null ? null : str_replace($text, $replacement, $words);
        }
        foreach ($this->spoken as $i => [$conversation, $words, $at]) {
            $this->spoken[$i] = [$conversation, str_replace($text, $replacement, $words), $at];
        }
        foreach ($this->compact as $id => $content) {
            $this->compact[$id] = str_replace($text, $replacement, $content);
        }
        return $changed;
    }

    public function userMessagesOfRun(int $runId, int $uptoId): array {
        $texts = [];
        foreach ($this->messages as $index => $row) {
            if ($row['run'] === $runId && $row['message']->role === MessageRole::User && $index + 1 <= $uptoId) {
                $texts[] = $row['message']->content;
            }
        }
        return $texts;
    }

    public function userMessages(int $conversationId, int $afterId, int $uptoId): array {
        $lines = [];
        $user = -1;
        foreach ($this->messages as $index => $row) {
            $user += $row['message']->role === MessageRole::User ? 1 : 0;
            if ($row['conversation'] === $conversationId && $row['message']->role === MessageRole::User && $index + 1 > $afterId && $index + 1 <= $uptoId) {
                $lines[] = new \OpenCCK\Domain\Agent\UserLine($row['message']->content, $this->words[$index + 1] ?? null, ($this->views[$user] ?? null)?->kind);
            }
        }
        return $lines;
    }

    private function entry(int $id, Message $message, ?int $runId): TranscriptEntry {
        $content = $this->compact[$id] ?? null;
        if ($content !== null) {
            $message = match ($message->role) {
                MessageRole::Tool => Message::toolResult($message->toolCallId ?? '', $content),
                MessageRole::User => Message::user($content),
                default => Message::assistant($content, $message->toolCalls),
            };
        }
        $tool = null;
        if ($message->role === MessageRole::Tool && $runId !== null) {
            $tool = ($this->calls[$runId][$message->toolCallId ?? ''] ?? null)?->name;
        }
        return new TranscriptEntry($id, $message, $tool, $content !== null);
    }

    public function history(int $conversationId, int $beforeRunId, int $limit): array {
        $history = [];
        foreach ($this->messages as $row) {
            $message = $row['message'];
            if ($row['conversation'] !== $conversationId || ($row['run'] !== null && $row['run'] >= $beforeRunId)) {
                continue;
            }
            if ($message->role === MessageRole::User || ($message->role === MessageRole::Assistant && $message->toolCalls === [] && $message->content !== '')) {
                $history[] = $message;
            }
        }
        return array_slice($history, -$limit);
    }

    public function pendingCalls(int $runId): array {
        $pending = [];
        foreach ($this->calls[$runId] ?? [] as $call) {
            if (in_array($call->status, [ToolCallStatus::Pending, ToolCallStatus::Running, ToolCallStatus::AwaitingApproval], true)) {
                $pending[] = $call;
            }
        }
        usort($pending, static fn(StoredToolCall $a, StoredToolCall $b): int => $a->position <=> $b->position);
        return $pending;
    }

    /** @var array<int, array<string, int>> run => call => its place among those that began */
    private array $began = [];

    public function calls(int $runId): array {
        $calls = array_values($this->calls[$runId] ?? []);
        $place = fn(StoredToolCall $c): int => $this->began[$runId][$c->callId] ?? PHP_INT_MAX;
        usort($calls, static fn(StoredToolCall $a, StoredToolCall $b): int => [$place($a), $a->position] <=> [$place($b), $b->position]);
        return $calls;
    }

    public function callsOfTree(int $runId): array {
        $calls = $this->calls($runId);
        foreach ($this->runs->runs ?? [] as $run) {
            if ($run->parentRunId === $runId) {
                array_push($calls, ...$this->callsOfTree($run->id));
            }
        }
        return $calls;
    }

    public function callIds(int $runId): array {
        $ids = [];
        foreach ($this->calls[$runId] ?? [] as $call) {
            $ids[] = $call->callId;
        }
        return $ids;
    }

    public function inbox(int $runId, \OpenCCK\Domain\Agent\SteeringNote $note): void {
        $this->inboxes[$runId][] = $note;
    }

    public function consumeInbox(int $runId): array {
        $messages = $this->inboxes[$runId] ?? [];
        $this->inboxes[$runId] = [];
        return $messages;
    }

    public function withdrawNote(int $runId, string $messageId): bool {
        foreach ($this->inboxes[$runId] ?? [] as $i => $note) {
            if ($note->messageId === $messageId) {
                $this->inboxes[$runId] = array_values(array_diff_key($this->inboxes[$runId], [$i => true]));
                return true;
            }
        }
        return false;
    }

    public function waitingNotes(int $runId): array {
        return array_values(array_filter(array_map(static fn(\OpenCCK\Domain\Agent\SteeringNote $n): ?string => $n->messageId, $this->inboxes[$runId] ?? []), static fn(?string $id): bool => $id !== null));
    }

    public function status(int $runId, string $callId): ToolCallStatus {
        return $this->calls[$runId][$callId]->status;
    }

    private function setStatus(int $runId, string $callId, ToolCallStatus $status, bool $started = false): void {
        $call = $this->calls[$runId][$callId];
        $this->calls[$runId][$callId] = new StoredToolCall($call->callId, $call->position, $call->name, $call->args, $call->argumentsJson, $call->danger, $status, $call->signature, $started || $call->started);
    }
}
