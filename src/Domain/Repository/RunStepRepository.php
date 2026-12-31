<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use OpenCCK\Domain\Agent\RunStep;

/**
 * The finished steps of runs: of the chats of the client app under the address of the chat, of another messenger under
 * the address the app gives its place (`telegram:-100…#7`, `telegram:42`).
 *
 * spec: brief/client-app.md#подробности-шага
 */
interface RunStepRepository {
    /** actions of one run kept, and as many words (thoughts, the report of a subagent); the rest are seen only while the run goes on */
    public const OF_RUN_MAX = 500;

    /**
     * @param array<string, mixed> $info
     * @param array<string, mixed>|null $detail
     * @param bool $inFeed it takes the next place among the messages of the chat; false — no feed shows it
     * @return int|null the number of the step; null — the run has its fill
     */
    public function add(int $runId, string $callId, string $chatId, string $streamId, bool $failed, array $info, ?string $scope, ?array $detail, bool $inFeed = true): ?int;

    /** A step with its detail, of this chat only. */
    public function find(string $chatId, int $id): ?RunStep;

    /**
     * The steps of a chat placed from the row `$after` of a message to the row `$before` (null — to the end), in their order, without
     * details; of too many — the last ones.
     *
     * spec: brief/client-app.md#порядок-ленты
     *
     * @return list<RunStep>
     */
    public function between(string $chatId, int $after, ?int $before): array;

    /**
     * The steps of a run in their order, without details; the number of a step is in its info while there is one behind it.
     *
     * @return list<RunStep>
     */
    public function ofRun(int $runId): array;

    /**
     * The steps of the last week by which runs of the conversations of a context (`member:5`, `project:3`, `global`)
     * gave work to subagents and waited for them, newest first, without details. Background delegations have a list of their own.
     *
     * spec: brief/client-app.md#задания-и-службы-в-приложении
     *
     * @return list<RunStep>
     */
    public function givenInContext(string $context, int $limit): array;

    /** A step of a run with its detail. */
    public function findOfRun(int $runId, int $id): ?RunStep;

    /**
     * The steps of a run that changed files, with their details, in their order.
     *
     * @return list<RunStep>
     */
    public function changedOfRun(int $runId, int $limit): array;

    /** The last run of the feed of a chat that changed files and whose details are still kept; null — there is none. */
    public function lastChanged(string $chatId): ?int;

    public function forget(string $chatId): void;

    /**
     * The parts a call gave to subagents, kept with its step; false — no such step.
     *
     * spec: brief/client-app.md#ход-субагента
     *
     * @param list<array{run: ?int, goal: string, state: string}> $parts
     */
    public function setParts(int $runId, string $callId, array $parts): bool;

    /** Drops the steps of the subagents a call gave work to: every try of a part, its reviewer. */
    public function forgetParts(int $runId, string $callId): void;

    /** Drops the steps `between` gives, and with a call that gave work away the steps of its subagents. */
    public function forgetBetween(string $chatId, int $after, int $before): void;

    /** Details older than this many days go, the lines of the steps stay; how many went. */
    public function prune(int $days): int;
}
