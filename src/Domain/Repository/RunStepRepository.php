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
    /** steps of one run kept; the rest are seen only while the run goes on */
    public const OF_RUN_MAX = 500;

    /**
     * @param array<string, mixed> $info
     * @param array<string, mixed>|null $detail
     * @return int|null the number of the step; null — the run has its fill
     */
    public function add(int $runId, string $callId, string $chatId, string $streamId, bool $failed, array $info, ?string $scope, ?array $detail): ?int;

    /** The answer the stream became: the steps of its run that wait for one belong to it. */
    public function answered(string $chatId, string $streamId, string $messageId): void;

    /** A step with its detail, of this chat only. */
    public function find(string $chatId, int $id): ?RunStep;

    /**
     * The steps of messages of a chat, in their order, without details.
     *
     * @param list<string> $messageIds
     * @return array<string, list<RunStep>> message => its steps
     */
    public function ofMessages(string $chatId, array $messageIds): array;

    /**
     * The steps of a run in their order, without details; the number of a step is in its info while there is one behind it.
     *
     * @return list<RunStep>
     */
    public function ofRun(int $runId): array;

    /** A step of a run with its detail. */
    public function findOfRun(int $runId, int $id): ?RunStep;

    /**
     * The steps of a run that changed files, with their details, in their order.
     *
     * @return list<RunStep>
     */
    public function changedOfRun(int $runId, int $limit): array;

    /** The last run of a chat that changed files and whose details are still kept; null — there is none. */
    public function lastChanged(string $chatId): ?int;

    public function forget(string $chatId): void;

    public function forgetMessage(string $chatId, string $messageId): void;

    /** Details older than this many days go, the lines of the steps stay; how many went. */
    public function prune(int $days): int;
}
