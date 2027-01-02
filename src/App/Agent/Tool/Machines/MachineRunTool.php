<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Machines;

use Amp\Cancellation;
use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\NeedsMachine;
use OpenCCK\App\Agent\Tool\DecidedByMember;
use OpenCCK\App\Agent\Tool\GrantKeyed;
use OpenCCK\App\Agent\Tool\PreparesCall;
use OpenCCK\App\Agent\Tool\ReadsOutside;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Agent\Tool\WideGrant;
use OpenCCK\App\Machine\MachineConsole;
use OpenCCK\App\Machine\MachineKeptCommands;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\App\Machine\MachineTarget;
use OpenCCK\CommandPolicy\CommandClass;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\MachineRepository;
use OpenCCK\Domain\Repository\MemberRepository;

use OpenCCK\App\Agent\Sandbox\BackgroundCommands;
use OpenCCK\App\Agent\Shell\ShellFolders;
use OpenCCK\App\Agent\Step\StepDetail;
use OpenCCK\Domain\Agent\ShellKey;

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
final class MachineRunTool implements Tool, GrantKeyed, WideGrant, PreparesCall, \OpenCCK\App\Agent\Tool\PreparesInConversation, DecidedByMember, ReadsOutside, NeedsMachine, ChangesMachine {
    public const NAME = 'machine_run';
    private ?\OpenCCK\App\Machine\MachineShares $shares = null;

    public function __construct(
        private readonly MachineConsole $console,
        private readonly MachineRepository $machines,
        private readonly MachineHub $hub,
        private readonly MemberRepository $members,
    ) {}

    /** spec: brief/connections.md#машина-участника-для-проекта */
    public function useShares(\OpenCCK\App\Machine\MachineShares $shares): void {
        $this->shares = $shares;
    }

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.machine_run.about'), [
            'type' => 'object',
            'properties' => [
                'machine' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'description' => t('tool.machine_run.machine')],
                'shell' => ['type' => 'string', 'enum' => MachineConsole::SHELLS],
                'command' => ['type' => 'string', 'minLength' => 1],
                'cwd' => ['type' => 'string', 'maxLength' => 1024, 'description' => t('tool.machine_run.cwd')],
                'env' => ['type' => 'object', 'maxProperties' => 32, 'additionalProperties' => ['type' => 'string', 'maxLength' => 4096], 'description' => t('tool.machine_run.env')],
                'stdin' => ['type' => 'string', 'maxLength' => 65536, 'description' => t('tool.machine_run.stdin')],
                'timeout' => ['type' => 'integer', 'minimum' => 1, 'maximum' => BackgroundCommands::LIFE_MAX, 'description' => t('tool.machine_run.timeout')],
                // spec: brief/connections.md#фоновая-команда-на-машине
                'background' => ['type' => 'boolean', 'description' => t('tool.run_command.background')],
            ],
            'required' => ['machine', 'shell', 'command'],
            'additionalProperties' => false,
        ]);
    }

    /** Offered while at least one machine is on the line; which one the run reaches is checked at the call. */
    public function available(): bool {
        return $this->hub->reachableMachineIds() !== [];
    }

    /**
     * The machine of the run's context, by number or name, fixed before the card: its number, who holds it and who
     * calls go into the arguments the card shows and the grant is keyed by. A command without a folder runs in the
     * default folder of the run on the machine, a relative folder is taken from it: the card names the whole folder.
     *
     * spec: brief/connections.md#рабочий-каталог-машины
     */
    public function prepare(array $args, Member $member, MemberPolicy $policy, Cancellation $cancellation): array|string {
        $fixed = (new MachineTarget($this->machines, $this->hub, $this->shares))->fix($args, Args::string($args, 'machine') ?? '', $member, $policy, $cancellation);
        if (is_string($fixed)) {
            return $fixed;
        }
        $machine = $this->machines->byId(Args::int($fixed, 'machine_id') ?? 0);
        $long = $machine === null ? null : MachineConsole::overlong($machine, Args::string($args, 'shell') ?? '', Args::string($args, 'command') ?? '');
        if ($long !== null) {
            return $long;
        }
        // no folder in the call: the one the last command of this shell ended in may take the place of the default one (prepareIn)
        $open = trim(Args::string($args, 'cwd') ?? '') === '';
        $whole = MachineTarget::anchor($fixed, 'cwd', true);
        return is_string($whole) || !$open ? $whole : ['machine_cwd_open' => true] + $whole;
    }

    private ?ShellFolders $shell = null;
    private ?BackgroundCommands $background = null;

    /** spec: brief/connections.md#текущий-каталог-оболочки */
    public function useShellFolders(ShellFolders $shell): void {
        $this->shell = $shell;
    }

    /** spec: brief/connections.md#фоновая-команда-на-машине */
    public function useBackground(BackgroundCommands $background): void {
        $this->background = $background;
    }

    /** The folder the last command of this conversation ended in there, before the card and the grant are made of the call. */
    public function prepareIn(array $args, Member $member, int $conversationId, Cancellation $cancellation): array {
        $folder = ($args['machine_cwd_open'] ?? false) === true && $this->shell !== null
            ? $this->shell->start($this->shellKey($args, $conversationId, $member->id), Args::string($args, 'machine_folder') ?? '')
            : null;
        unset($args['machine_cwd_open']);
        return $folder === null ? $args : ['cwd' => $folder, 'machine_cwd_kept' => true] + $args;
    }

    /** @param array<string, mixed> $args */
    private function shellKey(array $args, int $conversationId, int $memberId): ShellKey {
        return ShellKey::machine($conversationId, $memberId, Args::int($args, 'machine_id') ?? 0, Args::int($args, 'holder') ?? 0, Args::string($args, 'shell') ?? 'bash');
    }

    public function danger(array $args): DangerClass {
        // a command reads the whole disk, and its holder shared one folder: on such a machine a read asks them too
        return $this->classify($args)->isRead() && ($args['machine_shared'] ?? false) !== true ? DangerClass::Read : DangerClass::Irreversible;
    }

    /**
     * This exact command, in this folder, with this environment and stdin, on this machine, under this version of the
     * policy of its shell; raised rights and the "never" list have keys apart.
     */
    public function grantKey(array $args): ?string {
        $prefix = match ($this->classify($args)->class) {
            CommandClass::CHANGE => 'machine',
            CommandClass::READ => ($args['machine_shared'] ?? false) === true ? 'machine-read' : null,
            CommandClass::PRIVILEGED => rtrim(\OpenCCK\App\Agent\GrantKeys::MACHINE_SUDO, ':'),
            CommandClass::HARDLINE => rtrim(\OpenCCK\App\Agent\GrantKeys::MACHINE_HARDLINE, ':'),
            default => null,
        };
        if ($prefix === null) {
            return null;
        }
        $shell = Args::string($args, 'shell') ?? '';
        $env = self::env($args);
        ksort($env);
        $what = hash('sha256', json_encode([Args::string($args, 'command') ?? '', Args::string($args, 'cwd'), $env, Args::string($args, 'stdin')], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $kind = $this->instructions($args);
        if ($kind !== null && $prefix === 'machine') {
            // spec: brief/skills-mcp.md#запись-скиллов-на-машину — a change in a place of instructions: this machine and
            //       this place; raised rights keep their card each time, another member's machine — only this exact call
            $place = \OpenCCK\App\Agent\GrantKeys::machinePlace(Args::int($args, 'machine_id') ?? 0, $kind);
            return $this->readsOutside($args) ? \OpenCCK\App\Agent\GrantKeys::HELD_MACHINE . $place . ':' . $what : $place;
        }
        $key = sprintf('%s:v%d:%s:%d:%s', $prefix, MachineConsole::version($shell), $shell, Args::int($args, 'machine_id') ?? 0, $what);
        // another holder's machine: only this exact call, granted by its holder, covers it — no tool or area grant
        return $this->readsOutside($args) ? \OpenCCK\App\Agent\GrantKeys::HELD_MACHINE . $key : $key;
    }

    /** Every changing command on this machine; raised rights and the "never" list stay apart. */
    public function wideGrant(array $args): ?array {
        if ($this->classify($args)->class !== CommandClass::CHANGE || $this->readsOutside($args) || $this->instructions($args) !== null) {
            return null;
        }
        return ['machine-any:' . (Args::int($args, 'machine_id') ?? 0), sprintf(t('agent.grants.wide_machine'), Args::string($args, 'machine_name') ?? '', Args::int($args, 'machine_id') ?? 0)];
    }

    /**
     * The kind of place of instructions the command, its folder, its stdin or its environment names.
     *
     * @param array<string, mixed> $args
     */
    private function instructions(array $args): ?string {
        return \OpenCCK\App\Machine\MachinePaths::instructionsIn(implode(' ', [Args::string($args, 'command') ?? '', Args::string($args, 'cwd') ?? '', Args::string($args, 'stdin') ?? '', ...array_values(self::env($args))]));
    }

    public function describe(array $args): string {
        $class = $this->classify($args);
        $danger = $class->class === CommandClass::HARDLINE ? sprintf(t('tool.ssh_run.never_warning'), $class->reason) . "\n" : '';
        $kind = $this->instructions($args);
        if ($kind !== null && !$class->isRead()) {
            $danger .= sprintf(t('tool.machine_file.instructions_warning'), t('machine.place.' . $kind)) . "\n";
        }
        $env = array_keys(self::env($args));
        $stdin = Args::string($args, 'stdin');
        $cwd = Args::string($args, 'cwd');
        if (($args['machine_admin'] ?? false) === true && !$class->isRead()) {
            $danger .= t('tool.machine_run.describe_admin') . "\n";
        }
        return $danger . sprintf(
            t('tool.machine_run.describe'),
            Args::string($args, 'machine_name') ?? '',
            Args::int($args, 'machine_id') ?? 0,
            Args::string($args, 'fingerprint') ?? '',
            Args::string($args, 'shell') ?? '',
            \OpenCCK\CommandPolicy\CardText::command(Args::string($args, 'command') ?? ''),
        ) . ($cwd === null ? '' : "\n" . sprintf(t('tool.machine_run.describe_cwd'), $cwd))
            . ($env === [] ? '' : "\n" . sprintf(t('tool.machine_run.describe_env'), implode(', ', $env)))
            . ($stdin === null ? '' : "\n" . sprintf(t('tool.machine_run.describe_stdin'), strlen($stdin)))
            . (($args['background'] ?? false) === true || (Args::int($args, 'timeout') ?? 0) > MachineConsole::TIMEOUT_MAX
                ? "\n" . sprintf(t('tool.machine_run.describe_background'), intdiv(Args::int($args, 'timeout') ?? BackgroundCommands::LIFE_DEFAULT, 60)) : '');
    }

    /** The holder of the machine decides; the owner of the agent — about their own machines. */
    public function decider(array $args): ?Member {
        $holder = Args::int($args, 'holder');
        return $holder === null ? null : $this->members->find($holder);
    }

    /** Another member's machine says what it wants: its output is outside data for this run (Б7). */
    public function readsOutside(array $args): bool {
        return Args::int($args, 'holder') !== Args::int($args, 'caller');
    }

    public function untrusted(): bool {
        return true;
    }

    public function timeout(): int {
        return MachineConsole::TIMEOUT_MAX + MachineConsole::RETURN_WAIT + 60;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        $machine = $this->machines->byId(Args::int($args, 'machine_id') ?? 0);
        if ($machine === null || $machine->type !== Machine::TYPE_MACHINE || $machine->memberId !== Args::int($args, 'holder')) {
            return ToolResult::error(sprintf(t('tool.machine_run.not_found'), Args::string($args, 'machine') ?? ''));
        }
        $command = Args::string($args, 'command') ?? '';
        $cwd = Args::string($args, 'cwd');
        $asked = Args::int($args, 'timeout');
        $wanted = ($args['background'] ?? false) === true;
        // spec: brief/connections.md#фоновая-команда-на-машине — as run_command: a command at the term of its call goes on, one
        //       given a short term of its own is stopped there
        $term = max(1, ($context->seconds ?? $this->timeout()) - self::MARGIN);
        $place = 'machine:' . $machine->id . ':' . ($cwd ?? '');
        $old = !MachineKeptCommands::can($machine);
        $cannot = match (true) {
            $this->background === null => t('tool.run_command.background_off'),
            $this->readsOutside($args) => sprintf(t('tool.machine_run.background_other'), MachineConsole::TIMEOUT_MAX),
            $old => sprintf(t('tool.machine_run.background_old'), MachineConsole::TIMEOUT_MAX),
            default => $this->background->refusal($context),
        };
        if ($cannot !== null && ($wanted || ($asked ?? 0) > MachineConsole::TIMEOUT_MAX)) {
            return ToolResult::error($cannot);
        }
        $same = $this->background?->same($context->conversationId, $machine->memberId, $command, $place);
        if ($same !== null) {
            return ToolResult::error(sprintf(t('tool.run_command.already_running'), $same->id));
        }
        $keep = $cannot === null && ($wanted || $asked === null || $asked > $term);
        $life = $keep ? BackgroundCommands::life($asked, $context) : ($asked ?? ($old ? 60 : min($term, MachineConsole::TIMEOUT_MAX)));
        $outcome = $this->console->run($context->member, $context->runId, $machine, [
            'shell' => Args::string($args, 'shell') ?? 'bash',
            'command' => $command,
            'cwd' => $cwd,
            'env' => self::env($args),
            'stdin' => Args::string($args, 'stdin'),
            'timeout' => $life,
        ], $context->cancellation, $context->approved, $keep ? ['key' => MachineKeptCommands::key($context->runId, $context->callId), 'wait' => max(1, min($wanted ? self::FIRST_LOOK : $term, MachineConsole::TIMEOUT_MAX))] : null);
        if ($outcome->running && $this->background !== null) {
            $row = $this->background->adopt($context, $machine->memberId, $command, $place, $life, 0, $machine->id);
            $text = $this->background->goesOn($row);
            return ToolResult::ok($text, StepDetail::command('member:' . $machine->memberId, $command, 0, $text));
        }
        $line = $this->folderLine($args, $context, $outcome);
        $text = ($line === '' ? '' : $line . "\n") . $outcome->text;
        return new ToolResult($text, !$outcome->ok, StepDetail::command('member:' . $machine->memberId, $command, null, $outcome->text, ...$outcome->changes));
    }

    /** seconds left of a call for its answer, and seconds a command asked for the background is watched */
    private const MARGIN = 8;
    private const FIRST_LOOK = 5;

    /**
     * What the model is told of the folder the command ran and ended in.
     *
     * @param array<string, mixed> $args
     */
    private function folderLine(array $args, ToolContext $context, \OpenCCK\App\Machine\MachineOutcome $outcome): string {
        $base = Args::string($args, 'machine_folder') ?? '';
        $cwd = Args::string($args, 'cwd') ?? '';
        if ($this->shell === null || $cwd === '') {
            return '';
        }
        $key = $this->shellKey($args, $context->conversationId, $context->member->id);
        if ($outcome->noFolder) {
            return ($args['machine_cwd_kept'] ?? false) === true ? $this->shell->lost($key, $cwd) : '';
        }
        return $outcome->ok ? $this->shell->ended($key, $base, $cwd, $outcome->folder, $outcome->folderOut) : '';
    }

    /** @param array<string, mixed> $args */
    private function classify(array $args): CommandClass {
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
