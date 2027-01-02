<?php

declare(strict_types=1);

namespace OpenCCK\App\Job;

use Amp\Cancellation;
use OpenCCK\App\Agent\GrantKeys;
use OpenCCK\App\Agent\Sandbox\Sandbox;
use OpenCCK\App\Agent\Tool\GrantKeyed;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Agent\Tool\PreparesCall;
use OpenCCK\App\Agent\Tool\Sandbox\RunCommandTool;
use OpenCCK\App\Agent\Tool\Sandbox\SandboxTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolRegistry;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Job\Job;
use OpenCCK\Domain\Repository\ApprovalRepository;

use function Mercurius\I18n\t;

/**
 * The check of a job before its run: a command in the sandbox of the job's context, without the model. An empty
 * output means there is no work and the run does not start; an output goes into the run as data; a failure (an exit
 * code other than zero, the time or the size of the output over the bound) is a result with an error, never a quiet
 * skip — a broken check must not look like "no work".
 *
 * The command is a call of run_command in the job: its danger and its grant key are the tool's own, an irreversible
 * one runs only by a saved grant, and a lacking grant joins the list the owner gets after the run.
 *
 * spec: brief/scheduler.md#проверка-перед-запуском-и-лимит-задания
 * ref: references/hermes-agent/cron/jobs.py@e96221fa:L1788-L1811 (create_job, script, monitor_script) — a script before the
 *      agent whose output becomes the context of the run; references/hermes-agent/cron/scheduler.py@e96221fa:L1505
 *      (_run_no_agent_job) — a run without the model. Here the command runs in the sandbox of the job, not on the host, and
 *      goes through the grants of the job.
 */
final class JobCheck {
    public const TIMEOUT = 60;
    public const OUTPUT_MAX = 20_000;

    public function __construct(
        private readonly Sandbox $sandbox,
        private readonly ToolRegistry $registry,
        private readonly ?ApprovalRepository $approvals = null,
    ) {}

    /**
     * @param list<string> $scopes the scopes the run works in: job:<id>, project:<id>
     * @param bool $outside the job is marked by outside data: only a grant given for that applies
     * @return array{skip: bool, output: string, error: ?string, hash: string} hash — the fingerprint of the output as it was
     */
    public function run(Job $job, Member $runner, MemberPolicy $policy, array $scopes, bool $outside, Cancellation $cancellation): array {
        $tool = $this->registry->get(RunCommandTool::NAME, $policy);
        if ($tool === null || $policy->sandbox === null) {
            return self::failed(t('job.check.no_command'));
        }
        $args = ['command' => $job->check];
        if ($tool instanceof PreparesCall) {
            $prepared = $tool->prepare($args, $runner, $policy, $cancellation);
            if (is_string($prepared)) {
                return self::failed($prepared);
            }
            $args = $prepared;
        }
        if ($tool->danger($args) === DangerClass::Irreversible) {
            $keys = GrantKeys::of($tool, $args, RunCommandTool::NAME);
            $approvals = $this->approvals;
            $grant = $approvals?->grantFor($runner->id, $keys->candidates(RunCommandTool::NAME, $scopes), null, $outside);
            if ($approvals === null || $grant === null) {
                $label = SecretMasker::mask($tool instanceof GrantKeyed ? $tool->describe($args) : RunCommandTool::NAME);
                $approvals?->noteNeed('job:' . $job->id, $runner->id, $keys->exact, mb_substr($label, 0, 300));
                return self::failed(sprintf(t('agent.grants.lacking'), GrantKeys::label($keys->exact)));
            }
            $approvals->useGrant($grant->id);
        }
        $holder = SandboxTool::holderOf(new ToolContext(0, 0, $runner, $cancellation, $policy));
        $outcome = $this->sandbox->exec($holder, $policy->sandbox, 'check-' . $job->id, $job->check, '.', self::TIMEOUT, $cancellation);
        if ($outcome->timedOut) {
            return self::failed(sprintf(t('job.check.timed_out'), self::TIMEOUT));
        }
        if ($outcome->exitCode !== 0) {
            $tail = mb_substr(trim($outcome->stderr !== '' ? $outcome->stderr : $outcome->stdout), -400);
            return self::failed(sprintf(t('job.check.exit'), $outcome->exitCode, SecretMasker::mask($tail)));
        }
        if (strlen($outcome->stdout) > self::OUTPUT_MAX) {
            return self::failed(sprintf(t('job.check.too_long'), self::OUTPUT_MAX));
        }
        $output = trim($outcome->stdout);
        return ['skip' => $output === '', 'output' => SecretMasker::maskOutput($output), 'error' => null, 'hash' => hash('sha256', $output)];
    }

    /** @return array{skip: bool, output: string, error: string, hash: string} */
    private static function failed(string $why): array {
        return ['skip' => false, 'output' => '', 'error' => $why, 'hash' => ''];
    }
}
