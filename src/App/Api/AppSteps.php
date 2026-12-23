<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Closure;
use OpenCCK\App\Agent\Step\RunningSteps;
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
        return $this->told($m, $this->steps->find($chatId, $id), $full);
    }

    /** @var (Closure(int): ?int)|null the member a run works for; null — no such run */
    private ?Closure $memberOfRun = null;
    /** @var (Closure(Member, string): bool)|null whether a member reads a chat of the app or a place */
    private ?Closure $reads = null;

    /**
     * Lets runs be read by their number: a run of another messenger has no chat of the app to be asked through.
     *
     * @param Closure(int): ?int $memberOfRun
     * @param Closure(Member, string): bool $reads
     */
    public function useRuns(Closure $memberOfRun, Closure $reads): void {
        $this->memberOfRun = $memberOfRun;
        $this->reads = $reads;
    }

    private ?RunningSteps $running = null;
    /** @var (Closure(int): bool)|null whether a run goes on */
    private ?Closure $goes = null;

    /**
     * Lets a run that goes on be watched: whether it does, and the steps that have begun and not ended.
     *
     * @param Closure(int): bool $goes
     */
    public function useRunning(RunningSteps $running, Closure $goes): void {
        $this->running = $running;
        $this->goes = $goes;
    }

    public function readsRuns(): bool {
        return $this->memberOfRun !== null;
    }

    /**
     * The steps of a run, wherever it went: for an owner of the agent; in a chat only the member reads — for the member
     * the run worked for; in a chat others read — for who reads it, and then without paths, commands and errors, as in
     * the history of such a chat. `chat` — the address to open it by in the app, null when the member has no such chat
     * there. `going` — the run goes on: more steps may come, and those that run now stand at the end without details.
     * Null — no such run or not theirs to see: the two are not told apart.
     *
     * @return array{chat: ?string, going: bool, steps: list<array<string, mixed>>}|null
     */
    public function ofRun(Member $m, int $runId): ?array {
        // before the kept ones: a step that ends in between is told twice at worst, never lost
        $going = $this->goes !== null && ($this->goes)($runId);
        $running = $going ? $this->running?->of($runId) ?? [] : [];
        $seen = $this->seen($m, $runId, $running[0]['chat'] ?? null);
        if ($seen === null) {
            return null;
        }
        [$chat, $steps] = $seen;
        $hide = self::shared($chat) ? ['target' => '', 'reason' => ''] : [];
        return [
            'chat' => $this->reads !== null && ($this->reads)($m, $chat) ? $chat : null,
            'going' => $going,
            'steps' => [
                ...array_map(static fn(RunStep $s): array => ['step' => 's' . $s->id, 'state' => $s->failed ? 'failed' : 'done'] + $hide + $s->info, $steps),
                ...array_map(static fn(array $s): array => ['step' => $s['id'], 'state' => 'running'] + $hide + $s['info']->toArray(), $running),
            ],
        ];
    }

    /**
     * What is behind a step of a run; null — as `detail`.
     *
     * @return array<string, mixed>|null
     */
    public function detailOfRun(Member $m, int $runId, int $id, bool $full = false): ?array {
        return $this->seen($m, $runId) === null ? null : $this->told($m, $this->steps->findOfRun($runId, $id), $full);
    }

    /**
     * @param string|null $chat where the run works, when none of its steps has ended yet
     * @return array{string, list<RunStep>}|null the chat of a run and its finished steps, when the member may see them
     */
    private function seen(Member $m, int $runId, ?string $chat = null): ?array {
        $of = $this->memberOfRun === null || $m->status !== MemberStatus::Active ? null : ($this->memberOfRun)($runId);
        $steps = $of === null ? [] : $this->steps->ofRun($runId);
        $chat = $steps === [] ? $chat : $steps[0]->chatId;
        if ($of === null || $chat === null) {
            return null;
        }
        $sees = $m->isAgentOwner() || (self::shared($chat) ? $this->reads !== null && ($this->reads)($m, $chat) : $of === $m->id);
        return $sees ? [$chat, $steps] : null;
    }

    /** A chat others read: a shared chat of the app, a group, a channel or a topic of another messenger. */
    private static function shared(string $chat): bool {
        return AppPlaces::parse($chat) !== null || (AppChat::idOf($chat) !== null && PlaceKind::shared($chat));
    }

    /** @return array<string, mixed>|null */
    private function told(Member $m, ?RunStep $step, bool $full): ?array {
        if ($step === null || $step->scope === null || $step->detail === null || !$this->may($m, $step->chatId, $step->scope)) {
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
     * everywhere; the files of a project — who writes in it, and only in a chat or a place of that very project (in one's own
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
        if (!self::shared($chatId)) {
            return true;
        }
        $place = AppPlaces::parse($chatId);
        $number = AppChat::idOf($chatId);
        $of = $place !== null ? $this->projects->boundTo($place->messenger, $place->chatId, $place->threadId)?->id : ($number === null ? null : $this->chats->find($number)?->projectId);
        return $of === $project->id && $level->atLeast(ProjectLevel::Write);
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
