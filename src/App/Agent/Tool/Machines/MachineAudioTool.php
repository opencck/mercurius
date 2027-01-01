<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Machines;

use Amp\Cancellation;
use Amp\CancelledException;
use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Sandbox\Sandbox;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\NeedsMachine;
use OpenCCK\App\Agent\Tool\DecidedByMember;
use OpenCCK\App\Agent\Tool\GrantKeyed;
use OpenCCK\App\Agent\Tool\PreparesCall;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Machine\MachineAudio;
use OpenCCK\App\Machine\MachineFailure;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\App\Machine\MachineTarget;
use OpenCCK\CommandPolicy\CardText;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\CommandAuditRepository;
use OpenCCK\Domain\Repository\MachineRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use Psr\Log\LoggerInterface;
use Throwable;

use function Mercurius\I18n\t;

/**
 * The microphone of a connected machine shared with --audio: a recording of a few seconds into the caller's own
 * folder. The microphone hears the people near the machine, so every recording is the holder's card with the agent's
 * reason and length; only an own machine and only in a private chat, so a voice never lands where others see it.
 *
 * spec: brief/connections.md#звук-с-машины
 */
final class MachineAudioTool implements Tool, GrantKeyed, PreparesCall, DecidedByMember, NeedsMachine {
    public const NAME = 'machine_audio';

    public function __construct(
        private readonly MachineAudio $audio,
        private readonly MachineTarget $target,
        private readonly MachineRepository $machines,
        private readonly MachineHub $hub,
        private readonly MemberRepository $members,
        private readonly CommandAuditRepository $audit,
        private readonly ?Sandbox $sandbox,
        private readonly LoggerInterface $logger,
    ) {}

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.machine_audio.about'), [
            'type' => 'object',
            'properties' => [
                'machine' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'description' => t('tool.machine_run.machine')],
                'seconds' => ['type' => 'integer', 'minimum' => 1, 'maximum' => MachineAudio::MAX_SECONDS, 'description' => t('tool.machine_audio.seconds')],
                'reason' => ['type' => 'string', 'maxLength' => 300, 'description' => t('tool.machine_audio.reason')],
            ],
            'required' => ['machine', 'seconds', 'reason'],
            'additionalProperties' => false,
        ]);
    }

    public function available(): bool {
        return $this->hub->reachableMachineIds() !== [];
    }

    public function prepare(array $args, Member $member, MemberPolicy $policy, Cancellation $cancellation): array|string {
        $seconds = Args::int($args, 'seconds');
        if ($seconds === null || $seconds < 1 || $seconds > MachineAudio::MAX_SECONDS) {
            return t('tool.machine_audio.bad_seconds');
        }
        if (trim(Args::string($args, 'reason') ?? '') === '') {
            return t('tool.machine_audio.need_reason');
        }
        // a private chat: the member's own context, or the shared context of the agent owners an owner's chat may run in
        $context = $policy->mcpContext ?? '';
        if (!str_starts_with($context, 'member:') && $context !== \OpenCCK\Domain\Agent\WorkContext::GLOBAL) {
            return t('tool.machine_audio.private_only');
        }
        $fixed = $this->target->fix($args, Args::string($args, 'machine') ?? '', $member, $policy, $cancellation);
        if (is_string($fixed)) {
            return $fixed;
        }
        $machine = $this->machines->byId(Args::int($fixed, 'machine_id') ?? 0);
        if ($machine === null || $machine->memberId !== $member->id) {
            return sprintf(t('tool.machine_audio.own_only'), Args::string($fixed, 'machine_name') ?? '', Args::int($fixed, 'machine_id') ?? 0);
        }
        if (!in_array('audio', $machine->capabilities, true)) {
            return sprintf(t('tool.machine_audio.no_audio'), $machine->name, $machine->id);
        }
        return $fixed;
    }

    public function danger(array $args): DangerClass {
        return DangerClass::Irreversible;
    }

    public function grantKey(array $args): string {
        return sprintf('machine-audio:%d:record', Args::int($args, 'machine_id') ?? 0);
    }

    public function describe(array $args): string {
        $reason = trim(Args::string($args, 'reason') ?? '');
        return sprintf(t('tool.machine_audio.describe'), Args::string($args, 'machine_name') ?? '', Args::int($args, 'machine_id') ?? 0, Args::string($args, 'fingerprint') ?? '', Args::int($args, 'seconds') ?? 0)
            . ($reason === '' ? '' : "\n" . sprintf(t('tool.machine_audio.describe_reason'), CardText::command($reason)));
    }

    public function decider(array $args): ?Member {
        $holder = Args::int($args, 'holder');
        return $holder === null ? null : $this->members->find($holder);
    }

    public function untrusted(): bool {
        return false;
    }

    public function timeout(): int {
        return MachineAudio::MAX_SECONDS + 60;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        $machine = $this->machines->byId(Args::int($args, 'machine_id') ?? 0);
        $seconds = Args::int($args, 'seconds') ?? 0;
        $limits = $context->policy?->sandbox;
        if ($machine === null || $machine->type !== Machine::TYPE_MACHINE || $machine->memberId !== Args::int($args, 'holder') || $machine->memberId !== $context->member->id || $machine->status !== Machine::ACTIVE) {
            return ToolResult::error(sprintf(t('tool.machine_run.not_found'), Args::string($args, 'machine') ?? ''));
        }
        if ($this->sandbox === null || $limits === null) {
            return ToolResult::error(sprintf(t('tool.machine_audio.no_folder'), 'no sandbox'));
        }
        $record = ['member' => $context->member->id, 'run' => $context->runId, 'server' => 'machine:' . $machine->id, 'command' => sprintf('audio record %d s', $seconds), 'class' => 'change', 'exit' => null, 'ms' => null, 'error' => null];
        try {
            $this->audit->append(['event' => 'start'] + $record);
        } catch (Throwable $e) {
            $this->logger->error('Command journal is down; the recording did not run', ['machine' => $machine->id, 'error' => $e::class]);
            return ToolResult::error(t('server.server_console.zhurnal_komand_nedostupen_komanda_ne'));
        }
        $started = hrtime(true);
        try {
            $wav = $this->audio->record($machine, $seconds, $context->cancellation);
        } catch (MachineFailure $e) {
            $this->journal(['event' => $e->refused ? 'refused' : 'failed', 'error' => mb_substr($e->getMessage(), 0, 300)] + $record);
            return ToolResult::error($e->getMessage());
        } catch (CancelledException $e) {
            $this->journal(['event' => 'failed', 'error' => 'cancelled'] + $record);
            throw $e;
        }
        $this->journal(['event' => 'done', 'exit' => 0, 'ms' => (int) ((hrtime(true) - $started) / 1_000_000)] + $record);
        $path = 'machines/audio-' . date('Ymd-His') . '.wav';
        try {
            // spec: brief/agent-loop.md#папка-контекста — the folder of the run, where send_file reads it
            $this->sandbox->put(\OpenCCK\App\Agent\Tool\Sandbox\SandboxTool::holderOf($context), $limits, $path, $wav, $context->cancellation);
        } catch (Throwable $e) {
            if ($e instanceof CancelledException) {
                throw $e;
            }
            return ToolResult::error(sprintf(t('tool.machine_audio.no_folder'), mb_substr($e->getMessage(), 0, 200)));
        }
        $level = MachineAudio::level($wav);
        $db = static fn(?float $v): string => $v === null ? '−∞' : number_format($v, 1, '.', '');
        $text = sprintf(t('tool.machine_audio.done'), $seconds, $path, strlen($wav), $db($level['peak']), $db($level['rms']));
        return ToolResult::ok(MachineAudio::silent($level) ? $text . "\n" . t('tool.machine_audio.silence') : $text);
    }

    /** @param array{member: ?int, run: ?int, server: string, command: string, class: string, event: string, exit: ?int, ms: ?int, error: ?string} $record */
    private function journal(array $record): void {
        try {
            $this->audit->append($record);
        } catch (Throwable $e) {
            $this->logger->error('Command journal record lost', ['server' => $record['server'], 'event' => $record['event'], 'error' => $e::class]);
        }
    }
}
