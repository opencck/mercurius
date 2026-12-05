<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Machines;

use Amp\Cancellation;
use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\Available;
use OpenCCK\App\Agent\Tool\DecidedByParticipant;
use OpenCCK\App\Agent\Tool\GrantKeyed;
use OpenCCK\App\Agent\Tool\PreparesCall;
use OpenCCK\App\Agent\Tool\ReadsOutside;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Agent\Tool\WideGrant;
use OpenCCK\App\Machine\MachineConsole;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\CommandPolicy\Classification;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\ParticipantPolicy;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\MachineRepository;
use OpenCCK\Domain\Repository\MemberRepository;

use function Mercurius\I18n\t;

/**
 * A command on a connected machine of the run's context: bash, CMD or PowerShell. The class of the command in its
 * shell decides — a proven read runs at once; a change, raised rights and the "never" list wait for the card of the
 * holder of the machine. The machine is fixed by its number before the card (Б20); the folder, the environment and
 * stdin are part of what is allowed (Б17–Б19). The output of a machine that is not the caller's own marks the run as
 * having read outside data (Б7).
 *
 * spec: brief/connections.md#команды-на-машине
 * ref: references/hermes-agent/tools/approval_detection.py@e96221fa:L541-L558 — hermes asks before destructive
 *      Windows verbs on its own host; here every command not proven a read asks, on someone else's machine
 */
final class MachineRunTool implements Tool, GrantKeyed, WideGrant, PreparesCall, DecidedByParticipant, ReadsOutside, Available {
    public const NAME = 'machine_run';

    public function __construct(
        private readonly MachineConsole $console,
        private readonly MachineRepository $machines,
        private readonly MachineHub $hub,
        private readonly MemberRepository $principals,
    ) {}

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.machine_run.about'), [
            'type' => 'object',
            'properties' => [
                'machine' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'description' => t('tool.machine_run.machine')],
                'shell' => ['type' => 'string', 'enum' => MachineConsole::SHELLS],
                'command' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 5000],
                'cwd' => ['type' => 'string', 'maxLength' => 1024, 'description' => t('tool.machine_run.cwd')],
                'env' => ['type' => 'object', 'maxProperties' => 32, 'additionalProperties' => ['type' => 'string', 'maxLength' => 4096], 'description' => t('tool.machine_run.env')],
                'stdin' => ['type' => 'string', 'maxLength' => 65536, 'description' => t('tool.machine_run.stdin')],
                'timeout' => ['type' => 'integer', 'minimum' => 1, 'maximum' => MachineConsole::TIMEOUT_MAX],
            ],
            'required' => ['machine', 'shell', 'command'],
            'additionalProperties' => false,
        ]);
    }

    /** Offered while at least one machine is on the line; which one the run reaches is checked at the call. */
    public function available(): bool {
        return $this->hub->onlineIds() !== [];
    }

    /**
     * The machine of the run's context, by number or name, fixed before the card: its number, who holds it and who
     * calls go into the arguments the card shows and the grant is keyed by.
     */
    public function prepare(array $args, Member $principal, ParticipantPolicy $policy, Cancellation $cancellation): array|string {
        $place = $policy->mcpContext ?? '';
        $projectId = str_starts_with($place, 'project:') ? (int) substr($place, 8) : null;
        $asked = trim(Args::string($args, 'machine') ?? '');
        $found = array_values(array_filter(
            $this->machines->inContext($principal->id, $projectId),
            static fn(Machine $m): bool => (string) $m->id === $asked || strcasecmp($m->name, $asked) === 0,
        ));
        if ($found === []) {
            return sprintf(t('tool.machine_run.not_found'), $asked);
        }
        if (count($found) > 1) {
            return sprintf(t('tool.machine_run.ambiguous'), $asked, implode(', ', array_map(static fn(Machine $m): string => '#' . $m->id, $found)));
        }
        $m = $found[0];
        if ($m->status !== Machine::ACTIVE) {
            return sprintf(t('tool.machine_run.pending'), $m->name, $m->id);
        }
        if (!$this->hub->online($m->id)) {
            return sprintf(t('machine.console.not_online'), $m->name, $m->id);
        }
        return ['machine_id' => $m->id, 'machine_name' => $m->name, 'fingerprint' => $m->fingerprint, 'holder' => $m->principalId, 'caller' => $principal->id] + $args;
    }

    public function danger(array $args): DangerClass {
        return $this->classify($args)->isRead() ? DangerClass::Read : DangerClass::Irreversible;
    }

    /**
     * This exact command, in this folder, with this environment and stdin, on this machine, under this version of the
     * policy of its shell; raised rights and the "never" list have keys apart.
     */
    public function grantKey(array $args): ?string {
        $prefix = match ($this->classify($args)->class) {
            Classification::CHANGE => 'machine',
            Classification::PRIVILEGED => 'machine-sudo',
            Classification::NEVER => 'machine-never',
            default => null,
        };
        if ($prefix === null) {
            return null;
        }
        $shell = Args::string($args, 'shell') ?? '';
        $env = self::env($args);
        ksort($env);
        $what = hash('sha256', json_encode([Args::string($args, 'command') ?? '', Args::string($args, 'cwd'), $env, Args::string($args, 'stdin')], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $key = sprintf('%s:v%d:%s:%d:%s', $prefix, MachineConsole::version($shell), $shell, Args::int($args, 'machine_id') ?? 0, $what);
        // another holder's machine: only this exact call, granted by its holder, covers it — no tool or area grant
        return $this->readsOutside($args) ? \OpenCCK\App\Agent\GrantKeys::HELD_MACHINE . $key : $key;
    }

    /** Every changing command on this machine; raised rights and the "never" list stay apart. */
    public function wideGrant(array $args): ?array {
        if ($this->classify($args)->class !== Classification::CHANGE || $this->readsOutside($args)) {
            return null;
        }
        return ['machine-any:' . (Args::int($args, 'machine_id') ?? 0), sprintf(t('agent.grants.wide_machine'), Args::string($args, 'machine_name') ?? '', Args::int($args, 'machine_id') ?? 0)];
    }

    public function describe(array $args): string {
        $class = $this->classify($args);
        $danger = $class->class === Classification::NEVER ? sprintf(t('tool.ssh_run.never_warning'), $class->reason) . "\n" : '';
        $env = array_keys(self::env($args));
        $stdin = Args::string($args, 'stdin');
        $cwd = Args::string($args, 'cwd');
        return $danger . sprintf(
            t('tool.machine_run.describe'),
            Args::string($args, 'machine_name') ?? '',
            Args::int($args, 'machine_id') ?? 0,
            Args::string($args, 'fingerprint') ?? '',
            Args::string($args, 'shell') ?? '',
            \OpenCCK\CommandPolicy\CardText::command(Args::string($args, 'command') ?? ''),
        ) . ($cwd === null ? '' : "\n" . sprintf(t('tool.machine_run.describe_cwd'), $cwd))
            . ($env === [] ? '' : "\n" . sprintf(t('tool.machine_run.describe_env'), implode(', ', $env)))
            . ($stdin === null ? '' : "\n" . sprintf(t('tool.machine_run.describe_stdin'), strlen($stdin)));
    }

    /** The holder of the machine decides; the owner of the agent — about their own machines. */
    public function decider(array $args): ?Member {
        $holder = Args::int($args, 'holder');
        return $holder === null ? null : $this->principals->find($holder);
    }

    /** Another participant's machine says what it wants: its output is outside data for this run (Б7). */
    public function readsOutside(array $args): bool {
        return Args::int($args, 'holder') !== Args::int($args, 'caller');
    }

    public function untrusted(): bool {
        return true;
    }

    public function timeout(): int {
        return MachineConsole::TIMEOUT_MAX + 60;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        $machine = $this->machines->byId(Args::int($args, 'machine_id') ?? 0);
        if ($machine === null || $machine->principalId !== Args::int($args, 'holder')) {
            return ToolResult::error(sprintf(t('tool.machine_run.not_found'), Args::string($args, 'machine') ?? ''));
        }
        [$ok, $text] = $this->console->run($context->principal, $context->runId, $machine, [
            'shell' => Args::string($args, 'shell') ?? 'bash',
            'command' => Args::string($args, 'command') ?? '',
            'cwd' => Args::string($args, 'cwd'),
            'env' => self::env($args),
            'stdin' => Args::string($args, 'stdin'),
            'timeout' => Args::int($args, 'timeout') ?? 60,
        ], $context->cancellation, $context->approved);
        return $ok ? ToolResult::ok($text) : ToolResult::error($text);
    }

    /** @param array<string, mixed> $args */
    private function classify(array $args): Classification {
        return $this->console->classify(Args::string($args, 'shell') ?? 'bash', Args::string($args, 'command') ?? '', self::env($args), Args::string($args, 'stdin'), Args::string($args, 'cwd'));
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, string>
     */
    private static function env(array $args): array {
        /** @var mixed $env */
        $env = $args['env'] ?? [];
        $out = [];
        if (is_array($env)) {
            /** @var mixed $value */
            foreach ($env as $name => $value) {
                if (is_string($name) && is_string($value)) {
                    $out[$name] = $value;
                }
            }
        }
        return $out;
    }
}
