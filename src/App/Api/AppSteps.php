<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Closure;
use Mercurius\Messenger\StepInfo;
use OpenCCK\App\Agent\Step\RunningSteps;
use OpenCCK\App\Agent\Step\StepKey;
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

    /** @var (Closure(list<int>): array<int, array{began: string, ended: ?string}>)|null */
    private ?Closure $spans = null;

    /**
     * Lets a turn say when it began and ended.
     *
     * @param Closure(list<int>): array<int, array{began: string, ended: ?string}> $spans
     */
    public function useSpans(Closure $spans): void {
        $this->spans = $spans;
    }

    /**
     * When the turns of the answers of a page began and ended; a turn that goes on is not among them.
     *
     * @param array<int, list<array<string, mixed>>> $steps the steps above each message
     * @return array<int, array{began: string, ended: string}> by message
     */
    public function turns(array $steps): array {
        $runs = [];
        foreach ($steps as $message => $of) {
            /** @var mixed $run */
            $run = $of === [] ? null : $of[count($of) - 1]['run'] ?? null;
            if (is_int($run)) {
                $runs[$message] = $run;
            }
        }
        $spans = $this->spans === null || $runs === [] ? [] : ($this->spans)(array_values(array_unique($runs)));
        $told = [];
        foreach ($runs as $message => $run) {
            $ended = $spans[$run]['ended'] ?? null;
            if ($ended !== null) {
                $told[$message] = ['began' => $spans[$run]['began'], 'ended' => $ended];
            }
        }
        return $told;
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
     * @return array{chat: ?string, going: bool, steps: list<array<string, mixed>>, began?: string, ended?: ?string}|null
     */
    public function ofRun(Member $m, int $runId): ?array {
        // before the kept ones: a step that ends in between is told twice at worst, never lost
        $going = $this->running?->isOpened($runId) === true || ($this->goes !== null && ($this->goes)($runId));
        $running = $going ? $this->running?->of($runId) ?? [] : [];
        $seen = $this->seen($m, $runId, $going ? $this->running?->chatOf($runId) : null);
        if ($seen === null) {
            return null;
        }
        [$chat, $steps] = $seen;
        $hide = self::shared($chat);
        $theirs = $m->isAgentOwner() || $m->id === ($this->memberOfRun === null ? null : ($this->memberOfRun)($runId));
        $told = [];
        foreach ($steps as $s) {
            // spec: brief/client-app.md#ход-субагента — the words of a subagent are for its orchestrator, not for a chat
            //      others read: there only the member it works for sees them
            if ($hide && !$theirs && $s->pos === null && $s->isWords()) {
                continue;
            }
            // `row` — the number a link to a step names
            $told[StepKey::of($s->runId, $s->callId)] = self::line($s, $hide) + ['row' => $s->id];
        }
        foreach ($running as $s) {
            $told[$s['id']] ??= self::now($s['id'], $runId, $s['info'], $hide);
        }
        $span = $this->spans === null ? null : ($this->spans)([$runId])[$runId] ?? null;
        return [
            'chat' => $this->reads !== null && ($this->reads)($m, $chat) ? $chat : null,
            'going' => $going,
            'steps' => self::fitted(array_values($told), AppHistory::PAGE_BYTES)[0],
        ] + ($span === null ? [] : ['began' => $span['began'], 'ended' => $going ? null : $span['ended']]);
    }

    /**
     * The parts a run gave to subagents as a list of subagents shows them to the member; null — not theirs to see. In a
     * chat others read the goals are for the member the run works for and an owner of the agent.
     *
     * spec: brief/client-app.md#ход-субагента
     *
     * @param list<array{run: ?int, goal: string, state: string}> $parts
     * @return list<array{run: ?int, goal: string, state: string}>|null
     */
    public function given(Member $m, int $runId, string $chat, array $parts): ?array {
        $of = $this->memberOfRun === null || $m->status !== MemberStatus::Active ? null : ($this->memberOfRun)($runId);
        if ($of === null || !$this->seesChat($m, $of, $chat)) {
            return null;
        }
        return $m->isAgentOwner() || $m->id === $of ? $parts : StepInfo::partsForEveryone($parts);
    }

    /** @param int $of the member the run works for */
    private function seesChat(Member $m, int $of, string $chat): bool {
        return $m->isAgentOwner() || (self::shared($chat) ? $this->reads !== null && ($this->reads)($m, $chat) : $of === $m->id);
    }

    /** @return array<string, mixed> a finished step as the client gets it; `$hide` — others read the chat */
    private static function line(RunStep $s, bool $hide): array {
        return ['step' => StepKey::of($s->runId, $s->callId), 'state' => $s->failed ? 'failed' : 'done', 'run' => $s->runId] + ($hide ? self::hidden($s->info) : []) + $s->info;
    }

    /**
     * What stands in a chat others read in the place of paths, commands and errors.
     *
     * @param array<string, mixed> $info
     * @return array<string, mixed>
     */
    private static function hidden(array $info): array {
        /** @var list<array{run: ?int, goal: string, state: string}> $parts */
        $parts = is_array($info['parts'] ?? null) ? $info['parts'] : [];
        return ['target' => '', 'reason' => ''] + ($parts === [] ? [] : ['parts' => StepInfo::partsForEveryone($parts)]);
    }

    /** @return array<string, mixed> a step that runs now */
    private static function now(string $id, int $run, StepInfo $info, bool $hide): array {
        return ['step' => $id, 'state' => 'running', 'run' => $run] + ($hide ? self::hidden($info->toArray()) : []) + $info->toArray();
    }

    /**
     * The last of the steps that fit in so many bytes of JSON, and how many bytes they take.
     *
     * @param list<array<string, mixed>> $steps
     * @return array{list<array<string, mixed>>, int}
     */
    private static function fitted(array $steps, int $bytes): array {
        $kept = [];
        $size = 0;
        foreach (array_reverse($steps) as $step) {
            $takes = strlen((string) json_encode($step, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)) + 1;
            if ($size + $takes > $bytes) {
                break;
            }
            $size += $takes;
            $kept[] = $step;
        }
        return [array_reverse($kept), $size];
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
        return $this->seesChat($m, $of, $chat) ? [$chat, $steps] : null;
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
     * The steps of a page of the history under the messages they stand above: each above the first of `$rows` after it.
     * In a chat others read — without paths, commands and errors. The last steps of a message, when they are too many.
     *
     * spec: brief/client-app.md#порядок-ленты
     *
     * @param int $after the row of the message before the page
     * @param list<int> $rows the rows of the messages of the page, oldest first
     * @return array<int, list<array<string, mixed>>> row => the steps above it
     */
    public function above(string $chatId, int $after, array $rows, int $bytes): array {
        if ($rows === []) {
            return [];
        }
        $hide = PlaceKind::shared($chatId);
        $out = [];
        $at = 0;
        foreach ($this->steps->between($chatId, $after, $rows[count($rows) - 1]) as $step) {
            while ($at < count($rows) - 1 && $rows[$at] <= (int) $step->pos) {
                $at++;
            }
            $out[$rows[$at]][] = self::line($step, $hide);
        }
        return array_map(static fn(array $steps): array => self::fitted($steps, $bytes)[0], $out);
    }

    /**
     * The steps after the last message of a chat, those that run now at the end; and how many bytes they take.
     *
     * spec: brief/client-app.md#порядок-ленты
     *
     * @return array{list<array<string, mixed>>, int}
     */
    public function tail(string $chatId, int $after, int $bytes): array {
        $hide = PlaceKind::shared($chatId);
        // the running ones are read first: a step that ends in between is told as it ended, never lost
        $running = $this->running?->inChat($chatId) ?? [];
        $out = [];
        foreach ($this->steps->between($chatId, $after, null) as $step) {
            $out[StepKey::of($step->runId, $step->callId)] = self::line($step, $hide);
        }
        foreach ($running as $step) {
            $out[$step['id']] ??= self::now($step['id'], $step['run'], $step['info'], $hide);
        }
        return self::fitted(array_values($out), $bytes);
    }

    public function forget(string $chatId): void {
        $this->steps->forget($chatId);
    }

    /** The steps above a message go with it. */
    public function forgetBetween(string $chatId, int $after, int $before): void {
        $this->steps->forgetBetween($chatId, $after, $before);
    }
}
