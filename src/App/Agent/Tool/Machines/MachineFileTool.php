<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Machines;

use Amp\Cancellation;
use Amp\CancelledException;
use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\GrantKeys;
use OpenCCK\App\Agent\Sandbox\Sandbox;
use OpenCCK\App\Agent\Sandbox\SandboxFailure;
use OpenCCK\App\Agent\Sandbox\StreamsFiles;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\NeedsMachine;
use OpenCCK\App\Agent\Tool\DecidedByMember;
use OpenCCK\App\Agent\Tool\GrantKeyed;
use OpenCCK\App\Agent\Tool\LongRunning;
use OpenCCK\App\Agent\Tool\PreparesCall;
use OpenCCK\App\Agent\Step\FileBefore;
use OpenCCK\App\Agent\Step\FileChange;
use OpenCCK\App\Agent\Step\StepDetail;
use OpenCCK\App\Agent\Tool\ReadsOutside;
use OpenCCK\App\Agent\Tool\Sandbox\SandboxTool;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Machine\MachineFailure;
use OpenCCK\App\Machine\MachineFiles;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\App\Machine\MachinePaths;
use OpenCCK\App\Machine\MachineSkills;
use OpenCCK\App\Machine\MachineTarget;
use OpenCCK\CommandPolicy\CommandClass;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\CommandAuditRepository;
use OpenCCK\Domain\Repository\MachineRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use Psr\Log\LoggerInterface;
use Throwable;

use function Mercurius\I18n\t;

/**
 * Files of a connected machine: the list of a folder, a file into the member's sandbox folder (get) and a file of
 * the sandbox onto the machine (put). A list and a get of an ordinary file of one's own machine run at once; a get from
 * a place of secrets (Б25) or from another holder's machine, and every put, wait for the card of the holder; a put into
 * a place a program starts from is on the "never" list (Б26). Each transfer is in the command journal; the file streams
 * machine → a local file → the sandbox and back, never whole in memory.
 *
 * spec: brief/connections.md#файлы-машины
 * ref: references/hermes-agent/tools/file_tools_write_guards.py@e96221fa:L33-L37 — hermes refuses writes into system
 *      folders of its own host; here a write onto a machine always asks, and system and autostart places are "never"
 */
final class MachineFileTool implements Tool, GrantKeyed, PreparesCall, DecidedByMember, ReadsOutside, NeedsMachine, LongRunning, ChangesMachine, \OpenCCK\App\Agent\Tool\WideGrant {
    public const NAME = 'machine_file';
    /** a file of any size: the run's own time is the limit */
    private const TIMEOUT = 6 * 3600;

    public function __construct(
        private readonly MachineFiles $files,
        private readonly MachineTarget $target,
        private readonly MachineRepository $machines,
        private readonly MachineHub $hub,
        private readonly MemberRepository $members,
        private readonly CommandAuditRepository $audit,
        private readonly ?Sandbox $sandbox,
        private readonly LoggerInterface $logger,
    ) {}

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.machine_file.about'), [
            'type' => 'object',
            'properties' => [
                'action' => ['type' => 'string', 'enum' => ['list', 'get', 'put']],
                'machine' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'description' => t('tool.machine_run.machine')],
                'path' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 1024, 'description' => t('tool.machine_file.path')],
                'sandbox_path' => ['type' => 'string', 'maxLength' => 512, 'description' => t('tool.machine_file.sandbox_path')],
                'overwrite' => ['type' => 'boolean', 'description' => t('tool.machine_file.overwrite')],
            ],
            'required' => ['action', 'machine', 'path'],
            'additionalProperties' => false,
        ]);
    }

    public function available(): bool {
        return $this->hub->reachableMachineIds() !== [];
    }

    /**
     * The machine fixed by its number and the place in the sandbox fixed before the card: both are what is allowed. A
     * relative path is taken from the default folder of the run on the machine, so the card, the grant and the checks
     * of secret and "never" places see the whole path (spec: brief/connections.md#рабочий-каталог-машины).
     */
    public function prepare(array $args, Member $member, MemberPolicy $policy, Cancellation $cancellation): array|string {
        $action = Args::string($args, 'action') ?? '';
        if (!in_array($action, ['list', 'get', 'put'], true)) {
            return t('tool.machine_file.bad_action');
        }
        if ($action !== 'list') {
            $place = self::sandboxPath(Args::string($args, 'sandbox_path'));
            if ($place === false) {
                return t('tool.machine_file.bad_sandbox_path');
            }
            if ($place === null && $action === 'put') {
                return t('tool.machine_file.need_sandbox_path');
            }
            $args['sandbox_path'] = $place ?? 'machines/' . self::baseName(Args::string($args, 'path') ?? '');
        }
        $fixed = $this->target->fix($args, Args::string($args, 'machine') ?? '', $member, $policy, $cancellation);
        $whole = is_string($fixed) ? $fixed : MachineTarget::anchor($fixed, 'path', false);
        return is_string($whole) || $action !== 'put' || !$this->inFolder($whole, $cancellation) ? $whole : ['machine_in_folder' => true] + $whole;
    }

    /**
     * Whether a file goes into the folder of the project on the member's own machine: by the spelling here, by the real
     * path there. A "never" place and a place of instructions are not of the folder.
     *
     * @param array<string, mixed> $args
     */
    private function inFolder(array $args, Cancellation $cancellation): bool {
        $folder = Args::string($args, 'machine_project_folder');
        $path = Args::string($args, 'path') ?? '';
        if ($folder === null || $this->readsOutside($args) || $this->never($args) !== null || MachinePaths::instructions($path) !== null || !MachinePaths::inside($path, $folder)) {
            return false;
        }
        $machine = $this->machines->byId(Args::int($args, 'machine_id') ?? 0);
        return $machine !== null && $this->files->inside($machine, $path, $folder, $cancellation);
    }

    /**
     * Every file of the folder of the project on this machine.
     *
     * spec: brief/connections.md#разрешение-на-папку-машины
     * No counterpart in the references: hermes has no grants for a folder of another machine.
     */
    public function wideGrant(array $args): ?array {
        $folder = Args::string($args, 'machine_project_folder');
        if (($args['machine_in_folder'] ?? false) !== true || $folder === null) {
            return null;
        }
        $id = Args::int($args, 'machine_id') ?? 0;
        return [GrantKeys::machineFolder($id, $folder), sprintf(t('agent.grants.wide_machine_folder'), $folder, Args::string($args, 'machine_name') ?? '', $id)];
    }

    public function danger(array $args): DangerClass {
        return match (Args::string($args, 'action')) {
            'list' => ($args['machine_shared'] ?? false) === true ? DangerClass::Irreversible : DangerClass::Read,
            'get' => $this->secret($args) || $this->readsOutside($args) ? DangerClass::Irreversible : DangerClass::Read,
            default => DangerClass::Irreversible,
        };
    }

    /**
     * This transfer of this file on this machine: a secret and a "never" place have keys no wider grant covers;
     * another holder's machine — only the exact call its holder allowed.
     */
    public function grantKey(array $args): ?string {
        if ($this->danger($args) === DangerClass::Read) {
            return null;
        }
        $action = Args::string($args, 'action') ?? '';
        $kind = $action === 'put' && $this->never($args) === null ? MachinePaths::instructions(Args::string($args, 'path') ?? '') : null;
        if ($kind !== null) {
            // spec: brief/skills-mcp.md#запись-скиллов-на-машину — this machine and this place, for good if its holder says
            //       so; another member's machine — only this exact file
            $place = GrantKeys::machinePlace(Args::int($args, 'machine_id') ?? 0, $kind);
            return $this->readsOutside($args) ? GrantKeys::HELD_MACHINE . $place . ':' . hash('sha256', json_encode([Args::string($args, 'path') ?? '', Args::string($args, 'sandbox_path'), ($args['overwrite'] ?? false) === true], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) : $place;
        }
        $prefix = match (true) {
            $action === 'put' && $this->never($args) !== null => GrantKeys::MACHINE_HARDLINE . 'file-put',
            $action === 'get' && $this->secret($args) => GrantKeys::MACHINE_SECRET . 'get',
            default => 'machine-file:' . $action,
        };
        $what = hash('sha256', json_encode([Args::string($args, 'path') ?? '', Args::string($args, 'sandbox_path'), ($args['overwrite'] ?? false) === true], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $key = sprintf('%s:%d:%s', $prefix, Args::int($args, 'machine_id') ?? 0, $what);
        return $this->readsOutside($args) ? GrantKeys::HELD_MACHINE . $key : $key;
    }

    public function describe(array $args): string {
        $action = Args::string($args, 'action') ?? '';
        $never = $action === 'put' ? $this->never($args) : null;
        $kind = $action === 'put' ? MachinePaths::instructions(Args::string($args, 'path') ?? '') : null;
        $warning = match (true) {
            $never !== null => sprintf(t('tool.ssh_run.never_warning'), sprintf(t('machine.files.never_place'), $never)) . "\n",
            $action === 'get' && $this->secret($args) => t('tool.machine_file.secret_warning') . "\n",
            $kind !== null => sprintf(t('tool.machine_file.instructions_warning'), t('machine.place.' . $kind)) . "\n",
            default => '',
        };
        return $warning . sprintf(
            t('tool.machine_file.describe_' . ($action === 'put' ? 'put' : ($action === 'get' ? 'get' : 'list'))),
            Args::string($args, 'machine_name') ?? '',
            Args::int($args, 'machine_id') ?? 0,
            Args::string($args, 'fingerprint') ?? '',
            \OpenCCK\CommandPolicy\CardText::command(Args::string($args, 'path') ?? ''),
            Args::string($args, 'sandbox_path') ?? '',
        ) . ($action === 'put' && ($args['overwrite'] ?? false) === true ? "\n" . t('tool.machine_file.describe_overwrite') : '')
            . ($action === 'put' && ($args['machine_old_client'] ?? false) === true && MachinePaths::inside(Args::string($args, 'path') ?? '', Args::string($args, 'machine_folder') ?? '') ? "\n" . t('tool.machine_file.old_client') : '');
    }

    /** The holder of the machine decides. */
    public function decider(array $args): ?Member {
        $holder = Args::int($args, 'holder');
        return $holder === null ? null : $this->members->find($holder);
    }

    /** Another member's machine says what it wants: its files and lists are outside data (Б7). */
    public function readsOutside(array $args): bool {
        return Args::int($args, 'holder') !== Args::int($args, 'caller');
    }

    public function untrusted(): bool {
        return true;
    }

    public function timeout(): int {
        return self::TIMEOUT;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        $machine = $this->machines->byId(Args::int($args, 'machine_id') ?? 0);
        if ($machine === null || $machine->type !== Machine::TYPE_MACHINE || $machine->memberId !== Args::int($args, 'holder') || $machine->status !== Machine::ACTIVE) {
            return ToolResult::error(sprintf(t('tool.machine_run.not_found'), Args::string($args, 'machine') ?? ''));
        }
        $action = Args::string($args, 'action') ?? '';
        $path = Args::string($args, 'path') ?? '';
        $place = Args::string($args, 'sandbox_path') ?? '';
        $never = $action === 'put' ? $this->never($args) : null;
        $class = match (true) {
            $never !== null => CommandClass::HARDLINE,
            $this->danger($args) === DangerClass::Read => CommandClass::READ,
            default => CommandClass::CHANGE,
        };
        $record = ['member' => $context->member->id, 'run' => $context->runId, 'server' => 'machine:' . $machine->id, 'command' => SecretMasker::mask(sprintf('file %s %s%s', $action, $path, $action === 'list' ? '' : ' <> sandbox:' . $place)), 'class' => $class, 'exit' => null, 'ms' => null, 'error' => null];
        if ($never !== null && !$context->approved) {
            $this->journal(['event' => 'refused', 'error' => 'never: ' . $never] + $record);
            return ToolResult::error(sprintf(t('server.server_console.eta_komanda_zapreschena_vsegda'), sprintf(t('machine.files.never_place'), $never)));
        }
        $limits = $context->policy?->sandbox;
        if ($action !== 'list' && (!$this->sandbox instanceof StreamsFiles || $limits === null)) {
            return ToolResult::error(t('tool.sandbox.pesochnitsa_nedostupna_dlya_uchastnika'));
        }
        try {
            $this->audit->append(['event' => 'start'] + $record);
        } catch (Throwable $e) {
            $this->logger->error('Command journal is down; the transfer did not start', ['machine' => $machine->id, 'error' => $e::class]);
            return ToolResult::error(t('server.server_console.zhurnal_komand_nedostupen_komanda_ne'));
        }
        $started = hrtime(true);
        $step = null;
        $local = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'machine-' . bin2hex(random_bytes(8));
        try {
            $text = match ($action) {
                'list' => $this->listed($machine, $path, $context->cancellation),
                'get' => $this->got($machine, $path, $place, $local, $context),
                default => $this->put($machine, $path, $place, $args, $local, $context, $step),
            };
        } catch (MachineFailure $e) {
            $this->journal(['event' => $e->refused ? 'refused' : 'failed', 'error' => mb_substr($e->getMessage(), 0, 300)] + $record);
            return ToolResult::error(SecretMasker::mask($e->getMessage()));
        } catch (SandboxFailure $e) {
            $this->journal(['event' => 'failed', 'error' => 'sandbox'] + $record);
            return ToolResult::error(SecretMasker::mask($e->getMessage()));
        } catch (CancelledException $e) {
            $this->journal(['event' => 'failed', 'error' => 'cancelled'] + $record);
            throw $e;
        } catch (Throwable $e) {
            // a local disk or a broken stream: the journal still closes the record it opened
            $this->journal(['event' => 'failed', 'error' => $e::class] + $record);
            $this->logger->warning('A machine file transfer failed', ['machine' => $machine->id, 'error' => $e::class]);
            return ToolResult::error(t('machine.files.broken'));
        } finally {
            @unlink($local);
        }
        $this->journal(['event' => 'done', 'exit' => 0, 'ms' => (int) ((hrtime(true) - $started) / 1_000_000)] + $record);
        return ToolResult::ok($text, $step);
    }

    private function listed(Machine $machine, string $path, Cancellation $cancellation): string {
        $list = $this->files->list($machine, $path, $cancellation);
        if ($list['entries'] === []) {
            return sprintf(t('tool.machine_file.empty'), $path);
        }
        $lines = [sprintf(t('tool.machine_file.listed'), $path)];
        foreach ($list['entries'] as $e) {
            $name = \OpenCCK\CommandPolicy\CardText::command($e['name']);
            $lines[] = match ($e['type']) {
                'd' => $name . '/',
                'l' => $name . ' ->',
                default => sprintf('%s  %s', $name, number_format($e['size'], 0, '.', ' ')),
            };
        }
        if ($list['cut']) {
            $lines[] = t('tool.machine_file.cut');
        }
        return implode("\n", $lines);
    }

    private function got(Machine $machine, string $path, string $place, string $local, ToolContext $context): string {
        $holder = SandboxTool::holderOf($context);
        $limits = $this->limits($context);
        // the quota of the folder is checked before the file comes: a huge file never fills the disk of the app
        $accept = function (int $size) use ($holder, $limits, $context): ?string {
            if (!$this->sandbox instanceof \OpenCCK\App\Agent\Sandbox\SandboxUsage) {
                return null;
            }
            $free = $limits->diskBytes - $this->sandbox->usage($holder, $limits, $context->cancellation);
            return $size > $free ? sprintf(t('tool.machine_file.no_room'), number_format($size, 0, '.', ' '), number_format(max(0, $free), 0, '.', ' ')) : null;
        };
        $file = $this->files->receive($machine, $path, $local, $context->cancellation, $accept, allowed: $this->allowed($machine, $context));
        // the quota of the folder is checked by the sandbox before it takes the file
        $this->streams()->putFrom(SandboxTool::holderOf($context), $this->limits($context), $place, $local, $context->cancellation);
        return sprintf(t('tool.machine_file.got'), $path, $place, number_format($file['size'], 0, '.', ' '), $file['sha256']);
    }

    /**
     * @param array<string, mixed> $args
     * @param-out StepDetail $step
     */
    private function put(Machine $machine, string $path, string $place, array $args, string $local, ToolContext $context, ?StepDetail &$step): string {
        $overwrite = ($args['overwrite'] ?? false) === true;
        $this->streams()->fetchTo(SandboxTool::holderOf($context), $this->limits($context), $place, PHP_INT_MAX, $local, $context->cancellation);
        $this->skillFile($path, $local);
        // spec: brief/client-app.md#подробности-шага — what the file was, for the difference. A place of secrets and the
        //       machine of another member are not read: reading them waits for a card of its own
        $readable = $this->never($args) === null && !MachinePaths::secret($path) && !$this->readsOutside($args);
        $before = $overwrite ? ($readable ? $this->before($machine, $path, $local . '.before', $context->cancellation) : new FileBefore(false)) : new FileBefore(true);
        $size = $this->files->send($machine, $local, $path, $overwrite, $context->cancellation, root: ($args['machine_in_folder'] ?? false) === true ? Args::string($args, 'machine_project_folder') : null, allowed: $this->allowed($machine, $context));
        $after = $size <= FileChange::READ_MAX ? file_get_contents($local) : false;
        $step = StepDetail::files('member:' . $machine->memberId, $after === false ? FileChange::of($path, null, '', false) : $before->changed($path, $after));
        return sprintf(t('tool.machine_file.put_done'), $place, $path, number_format($size, 0, '.', ' '));
    }

    /**
     * The machine once more, before a transfer goes on after a lost link: still on, still of the same holder, and the
     * member who asked is still one.
     *
     * spec: brief/connections.md#докачка
     *
     * @return \Closure(): ?Machine
     */
    private function allowed(Machine $machine, ToolContext $context): \Closure {
        return function () use ($machine, $context): ?Machine {
            $now = $this->machines->byId($machine->id);
            return $now !== null && $now->status === Machine::ACTIVE && $now->memberId === $machine->memberId
                && $this->members->find($context->member->id)?->status === \OpenCCK\Domain\Entity\MemberStatus::Active ? $now : null;
        };
    }

    /**
     * A SKILL.md written into the skills of a machine stays a skill: its header names its folder and the check lets it
     * through, as when skill_save writes it.
     *
     * spec: brief/skills-mcp.md#запись-скиллов-на-машину
     *
     * @throws MachineFailure
     */
    private function skillFile(string $path, string $local): void {
        $name = MachinePaths::skillFile($path);
        if ($name === null) {
            return;
        }
        $size = (int) @filesize($local);
        $text = $size <= \OpenCCK\App\Skill\ImportedSkill::READ_BYTES ? file_get_contents($local) : false;
        $verdict = $text === false ? null : MachineSkills::check($name, $text);
        if ($verdict === null || $verdict['state'] !== MachineSkills::OK) {
            throw new MachineFailure(sprintf(t('tool.machine_file.not_a_skill'), $verdict['reason'] ?? sprintf(t('tool.machine_file.skill_name'), $name)), true);
        }
    }

    private function before(Machine $machine, string $path, string $local, Cancellation $cancellation): FileBefore {
        try {
            $this->files->receive($machine, $path, $local, $cancellation, static fn(int $size): ?string => $size > FileChange::READ_MAX ? 'too large' : null);
            $content = file_get_contents($local);
            return $content === false ? new FileBefore(false) : new FileBefore(true, $content);
        } catch (MachineFailure $e) {
            // the client names a file that is not there in these words (clients/connect, files.existing)
            return new FileBefore(str_contains($e->getMessage(), 'no such file'));
        } finally {
            @unlink($local);
        }
    }

    private function streams(): StreamsFiles {
        return $this->sandbox instanceof StreamsFiles ? $this->sandbox : throw new SandboxFailure(t('tool.sandbox.pesochnitsa_nedostupna_dlya_uchastnika'));
    }

    private function limits(ToolContext $context): \OpenCCK\Domain\Agent\SandboxLimits {
        return $context->policy->sandbox ?? throw new SandboxFailure(t('tool.sandbox.pesochnitsa_nedostupna_dlya_uchastnika'));
    }

    /** @param array<string, mixed> $args */
    private function secret(array $args): bool {
        return Args::string($args, 'action') === 'get' && MachinePaths::secret(Args::string($args, 'path') ?? '');
    }

    /** @param array<string, mixed> $args */
    private function never(array $args): ?string {
        return MachinePaths::never(Args::string($args, 'path') ?? '');
    }

    /** @param array{member: ?int, run: ?int, server: string, command: string, class: string, event: string, exit: ?int, ms: ?int, error: ?string} $record */
    private function journal(array $record): void {
        try {
            $this->audit->append($record);
        } catch (Throwable $e) {
            $this->logger->error('Command journal record lost', ['server' => $record['server'], 'event' => $record['event'], 'error' => $e::class]);
        }
    }

    /** A place inside the member's folder: relative, without "." or ".." parts; null — not given. */
    private static function sandboxPath(?string $given): string|false|null {
        $path = trim(str_replace('\\', '/', $given ?? ''), '/ ');
        if ($path === '') {
            return null;
        }
        return preg_match('~(^|/)\.\.?(/|$)~', $path) === 1 || str_contains($path, "\0") ? false : $path;
    }

    /** The last part of a path on the machine, without what a shell or a path would read. */
    private static function baseName(string $path): string {
        $base = basename(str_replace('\\', '/', $path));
        $base = trim((string) preg_replace('~[^\p{L}\p{N}._ ()-]+~u', '_', $base), '._ ');
        return $base === '' ? 'file-' . date('Ymd-His') : mb_substr($base, 0, 120);
    }
}
