<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Closure;
use OpenCCK\App\Agent\Delegation\BackgroundDelegations;
use OpenCCK\App\Agent\Step\StepKey;
use OpenCCK\Domain\Agent\BackgroundDelegation;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\DelegationRepository;

use function Mercurius\I18n\t;

/**
 * The subagents of a context for the client app: the background delegations of its conversations — running ones and
 * those of the last week — with their parts (the goal, the state, the summary of the report), and the actions on them:
 * stop the whole delegation, stop a part, give a running part a word. Among them the parts a turn gave away and waited
 * for: these stop with their turn, so they have no actions here. Who sees a context is the rule of jobs; who acts
 * is the member who started the delegation, or an owner of the agent.
 *
 * spec: brief/client-app.md#задания-и-службы-в-приложении
 */
final class AppSubagents {
    public const ACTIONS = ['stop', 'stop_part', 'steer'];
    private const ROWS_MAX = 30;
    private const TEXT_MAX = 600;

    /** @param Closure(Member, string): bool $sees whether a member sees a context */
    public function __construct(
        private readonly DelegationRepository $delegations,
        private readonly BackgroundDelegations $background,
        private readonly Closure $sees,
    ) {}

    /** @var (Closure(Member, string): list<array{run: int, call: string, parts: list<array{run: ?int, goal: string, state: string}>, going: bool}>)|null */
    private ?Closure $given = null;

    /**
     * The parts turns gave away and waited for, as the member may see them.
     *
     * @param Closure(Member, string): list<array{run: int, call: string, parts: list<array{run: ?int, goal: string, state: string}>, going: bool}> $given
     */
    public function useGiven(Closure $given): void {
        $this->given = $given;
    }

    /**
     * @return list<array<string, mixed>>
     * @throws AppChatError not_found — a context the member does not see
     */
    public function list(Member $m, string $context): array {
        if (preg_match('/^(member:\d{1,10}|project:\d{1,10}|global)$/D', $context) !== 1 || !($this->sees)($m, $context)) {
            throw new AppChatError(AppChatError::NOT_FOUND);
        }
        $rows = $known = [];
        foreach ($this->delegations->inContext($context, self::ROWS_MAX) as $d) {
            $known[StepKey::of($d->runId, $d->callId)] = true;
            $running = $d->status === BackgroundDelegation::RUNNING;
            $may = $running && $this->acts($m, $d);
            $parts = [];
            foreach ($this->delegations->parts($d->id) as $part) {
                $report = $part->report;
                $state = $report === null ? ($running ? ($this->background->partRuns($part) ? 'running' : 'waiting') : 'stopped') : (self::field($report, 'status') ?: 'done');
                /** @var mixed $tokens */
                $tokens = $report['tokens'] ?? null;
                $parts[] = [
                    'position' => $part->position,
                    // spec: brief/client-app.md#ход-субагента — the run it is opened by
                    'run' => $part->retryRunId ?? $part->runId,
                    'goal' => mb_substr(self::field($part->part, 'goal'), 0, 300),
                    'state' => mb_substr($state, 0, 20),
                    'summary' => mb_substr($report === null ? '' : self::field($report, 'summary'), 0, self::TEXT_MAX),
                    'tokens' => is_int($tokens) ? $tokens : 0,
                    'actions' => $may && $report === null ? ['stop_part', 'steer'] : [],
                ];
            }
            $rows[] = [
                'run' => $d->runId,
                'id' => $d->id,
                'status' => $d->status,
                'stopping' => $d->stopRequested,
                'secondsLeft' => $running ? max(0, $d->secondsLeft) : 0,
                'report' => mb_substr($d->report ?? '', 0, self::TEXT_MAX),
                'parts' => $parts,
                'actions' => $may ? ['stop'] : [],
            ];
        }
        foreach ($this->given === null ? [] : ($this->given)($m, $context) as $g) {
            $key = StepKey::of($g['run'], $g['call']);
            if (isset($known[$key])) {
                continue;
            }
            $known[$key] = true;
            $rows[] = self::turn($key, $g['run'], $g['parts'], $g['going']);
        }
        // of one run — the later one first, as they come
        usort($rows, static fn(array $a, array $b): int => $b['run'] <=> $a['run']);
        return array_slice($rows, 0, self::ROWS_MAX);
    }

    /**
     * @param list<array{run: ?int, goal: string, state: string}> $parts
     * @return array{run: int, ...<string, mixed>}
     */
    private static function turn(string $key, int $run, array $parts, bool $going): array {
        $out = [];
        $states = [];
        foreach ($parts as $i => $part) {
            // the process that ran them is gone: nobody will end them
            $states[] = $state = !$going && in_array($part['state'], ['waiting', 'running'], true) ? 'stopped' : $part['state'];
            $out[] = ['position' => $i + 1, 'run' => $part['run'], 'goal' => $part['goal'], 'state' => $state, 'summary' => '', 'tokens' => 0, 'actions' => []];
        }
        $status = array_intersect($states, ['waiting', 'running']) !== [] ? 'running' : (array_diff($states, ['stopped']) === [] ? 'stopped' : 'done');
        return ['run' => $run, 'id' => 0, 'key' => $key, 'status' => $status, 'stopping' => false, 'secondsLeft' => 0, 'report' => '', 'parts' => $out, 'actions' => []];
    }

    /**
     * @return array{ok: bool, text: string}
     * @throws AppChatError not_found — no such delegation the member may act on
     */
    public function act(Member $m, int $id, string $action, int $position, string $text): array {
        $d = $this->delegations->find($id);
        if ($d === null || !in_array($action, self::ACTIONS, true) || !$this->acts($m, $d)) {
            throw new AppChatError(AppChatError::NOT_FOUND);
        }
        $ok = match ($action) {
            'stop' => $this->background->stopDelegation($id),
            'stop_part' => $this->background->stopPart($d->conversationId, $id, $position),
            default => trim($text) !== '' && $this->background->steerPart($d->conversationId, $id, $position, mb_substr(trim($text), 0, 2000)),
        };
        return ['ok' => $ok, 'text' => t($ok ? 'app.subagents.' . $action : 'app.subagents.not_running')];
    }

    /** @param array<array-key, mixed> $data */
    private static function field(array $data, string $key): string {
        /** @var mixed $value */
        $value = $data[$key] ?? null;
        return is_string($value) ? $value : '';
    }

    private function acts(Member $m, BackgroundDelegation $d): bool {
        return $m->isAgentOwner() || $d->memberId === $m->id;
    }
}
