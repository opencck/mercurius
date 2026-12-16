<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use OpenCCK\App\Service\PlaceKind;
use OpenCCK\Domain\Agent\RunStep;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Messenger\AppChat;
use OpenCCK\Domain\Project\ProjectLevel;
use OpenCCK\Domain\Repository\AppChatRepository;
use OpenCCK\Domain\Repository\ProjectRepository;
use OpenCCK\Domain\Repository\RunStepRepository;

/**
 * What is behind the line of a step: the changed lines of files and the beginning of the output of a command. Asked one
 * by one, so the right is checked at every reading: a member taken out of a project loses it at once. Everybody who
 * reads the chat sees the lines of the steps; what is behind them — who may see the place it is about.
 *
 * spec: brief/client-app.md#подробности-шага
 */
final class AppSteps {
    public function __construct(
        private readonly RunStepRepository $steps,
        private readonly AppChatRepository $chats,
        private readonly ProjectRepository $projects,
    ) {}

    /**
     * Null — no such step here or no right to see it: the two are not told apart. The end of what a command printed
     * (`tail`) is told only when the whole is asked for: a client that does not know of it draws every line it gets.
     *
     * @return array<string, mixed>|null
     */
    public function detail(Member $m, string $chatId, int $id, bool $full = false): ?array {
        $step = $this->steps->find($chatId, $id);
        if ($step === null || $step->scope === null || $step->detail === null || !$this->may($m, $chatId, $step->scope)) {
            return null;
        }
        $detail = $step->detail;
        $tail = [];
        /** @psalm-suppress MixedAssignment what was kept is checked line by line */
        foreach (is_array($detail['tail'] ?? null) ? $detail['tail'] : [] as $line) {
            if (is_string($line)) {
                $tail[] = $line;
            }
        }
        unset($detail['tail']);
        return $full ? $detail + ['tail' => $tail] : $detail;
    }

    /**
     * Whose folder it is decides: the member of their own folder or machine, in any chat; an owner of the agent
     * everywhere; the files of a project — who writes in it, and only in a chat of that very project (in one's own
     * private chat — who reads it: the agent worked for them alone).
     */
    private function may(Member $m, string $chatId, string $scope): bool {
        if ($m->status !== MemberStatus::Active) {
            return false;
        }
        if ($m->isAgentOwner()) {
            return true;
        }
        if ($scope === 'member:' . $m->id) {
            return true;
        }
        if (preg_match('~^project:(\d+)$~D', $scope, $found) !== 1) {
            return false;
        }
        $project = $this->projects->find((int) $found[1]);
        $level = $project?->levelOf($m, $this->projects->memberLevel($project->id, $m->id));
        if ($project === null || $level === null) {
            return false;
        }
        if (!PlaceKind::shared($chatId)) {
            return true;
        }
        $number = AppChat::idOf($chatId);
        return $number !== null && $this->chats->find($number)?->projectId === $project->id && $level->atLeast(ProjectLevel::Write);
    }

    /**
     * The steps of messages for a page of the history: in a chat others read — without paths, commands and errors.
     *
     * @param list<string> $messageIds
     * @return array<string, list<array<string, mixed>>> message => its steps
     */
    public function ofMessages(string $chatId, array $messageIds): array {
        $hide = PlaceKind::shared($chatId) ? ['target' => '', 'reason' => ''] : [];
        return array_map(
            static fn(array $steps): array => array_map(static fn(RunStep $s): array => ['step' => 's' . $s->id, 'state' => $s->failed ? 'failed' : 'done'] + $hide + $s->info, $steps),
            $this->steps->ofMessages($chatId, $messageIds),
        );
    }

    /** The answer a stream became: the steps of its run belong to it from now on. */
    public function answered(string $chatId, string $streamId, string $messageId): void {
        $this->steps->answered($chatId, $streamId, $messageId);
    }

    public function forget(string $chatId): void {
        $this->steps->forget($chatId);
    }

    public function forgetMessage(string $chatId, string $messageId): void {
        $this->steps->forgetMessage($chatId, $messageId);
    }
}
