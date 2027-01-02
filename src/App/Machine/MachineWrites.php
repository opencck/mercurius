<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use Amp\Cancellation;
use Amp\CancelledException;
use OpenCCK\App\Agent\GrantKeys;
use OpenCCK\App\Agent\Sandbox\SandboxFailure;
use OpenCCK\App\Agent\Step\FileBefore;
use OpenCCK\App\Agent\Step\FileChange;
use OpenCCK\App\Agent\Step\StepDetail;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\CommandPolicy\CardText;
use OpenCCK\CommandPolicy\CommandClass;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\CommandAuditRepository;
use OpenCCK\Domain\Repository\MachineRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use OpenCCK\TextEdit\Edit;
use Psr\Log\LoggerInterface;
use Throwable;

use function Amp\File\read;
use function Amp\File\write;
use function Mercurius\I18n\t;

/**
 * Writes of files on a connected machine, whichever tool asks: a file of the sandbox (put), a text of the call (write) and
 * the edits of a file (edit). What a place is, which grant covers it, what its card says and what the journal keeps is
 * decided here once, so no entrance is easier than another.
 *
 * spec: brief/connections.md#запись-содержимого-и-точечная-правка
 * ref: references/hermes-agent/tools/file_tools.py@e96221fa:L1097-L1148 (write_file_tool) — the content goes in the call and
 *      a file with secrets is refused; here it has a card and a grant of its own
 */
final class MachineWrites {
    public const ACTIONS = ['put', 'write', 'edit'];
    /** bytes of a text in one call, and of a file an edit reads */
    public const CONTENT_MAX = 524_288;
    public const EDIT_MAX = 1_048_576;
    /** the words the client refuses a write with when the file is not the one that was read (clients/connect, files.ChangedReason) */
    private const CHANGED = 'the file changed';
    private const SHOWN_LINES = 12;
    private const SHOWN_LINE = 160;
    private const SHOWN = 800;
    private const EDIT_LINES = 6;
    private const EDITS_SHOWN = 1500;

    public function __construct(
        private readonly MachineFiles $files,
        private readonly MachineRepository $machines,
        private readonly MemberRepository $members,
        private readonly CommandAuditRepository $audit,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * What kind of place a path is: a "never" place is stronger than a place of instructions, that one than a place of
     * secrets; null — an ordinary file.
     *
     * @return 'never'|'skills'|'hooks'|'mcp'|'agents'|'secret'|null
     */
    public static function place(string $path): ?string {
        return MachinePaths::never($path) !== null ? 'never' : MachinePaths::instructions($path) ?? (MachinePaths::secret($path) ? 'secret' : null);
    }

    /**
     * Another member's machine: its holder decides and its files are outside data.
     *
     * @param array<string, mixed> $args
     */
    public static function foreign(array $args): bool {
        return Args::int($args, 'holder') !== Args::int($args, 'caller') || ($args['machine_shared'] ?? false) === true;
    }

    /**
     * Whether the file may be read before the card: reading a file with secrets or one of another member's machine waits
     * for a card itself.
     *
     * @param array<string, mixed> $args
     */
    public static function readable(array $args): bool {
        return !self::foreign($args) && !in_array(self::place(Args::string($args, 'path') ?? ''), ['never', 'secret'], true) && !MachinePaths::secret(Args::string($args, 'path') ?? '');
    }

    /**
     * Whether a file goes into the folder of the project on the member's own machine: by the spelling here, by the real
     * path there. A "never" place and a place of instructions are not of the folder.
     *
     * spec: brief/connections.md#разрешение-на-папку-машины
     *
     * @param array<string, mixed> $args
     */
    public function inFolder(array $args, Cancellation $cancellation): bool {
        $folder = Args::string($args, 'machine_project_folder');
        $path = Args::string($args, 'path') ?? '';
        if ($folder === null || self::foreign($args) || !in_array(self::place($path), [null, 'secret'], true) || !MachinePaths::inside($path, $folder)) {
            return false;
        }
        $machine = $this->machines->byId(Args::int($args, 'machine_id') ?? 0);
        return $machine !== null && $this->files->inside($machine, $path, $folder, $cancellation);
    }

    /**
     * The key of this write. A file with secrets has its own: this path for a whole write, this very change for an edit.
     *
     * @param array<string, mixed> $args
     */
    public static function key(array $args, string $action): string {
        $path = Args::string($args, 'path') ?? '';
        $id = Args::int($args, 'machine_id') ?? 0;
        $overwrite = ($args['overwrite'] ?? false) === true;
        $what = hash('sha256', json_encode(match ($action) {
            'put' => [$path, Args::string($args, 'sandbox_path'), $overwrite],
            'write' => [$path, $overwrite, hash('sha256', Args::string($args, 'content') ?? '')],
            default => [$path, $args['edits'] ?? null],
        }, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        $place = self::place($path);
        // spec: brief/skills-mcp.md#запись-скиллов-на-машину — a place of instructions: this machine and this place, for good
        //       if its holder says so; another member's machine — only this very file
        [$key, $broad] = match (true) {
            $place === 'never' => [GrantKeys::MACHINE_HARDLINE . 'file-' . $action . ':' . $id . ':' . $what, false],
            $place === 'secret' && $action === 'edit' => [GrantKeys::MACHINE_SECRET . 'edit:' . $id . ':' . $what, false],
            $place === 'secret' => [GrantKeys::MACHINE_SECRET_WRITE . $id . ':' . MachinePaths::spelled($path), true],
            $place !== null => [GrantKeys::machinePlace($id, $place), true],
            default => ['machine-file:' . $action . ':' . $id . ':' . $what, false],
        };
        return self::foreign($args) ? GrantKeys::HELD_MACHINE . $key . ($broad ? ':' . $what : '') : $key;
    }

    /**
     * Every file of the folder of the project on this machine; files with secrets there are granted apart.
     *
     * spec: brief/connections.md#разрешение-на-папку-машины
     * No counterpart in the references: hermes has no grants for a folder of another machine.
     *
     * @param array<string, mixed> $args
     * @return array{string, string}|null
     */
    public static function wide(array $args, string $action): ?array {
        $folder = Args::string($args, 'machine_project_folder');
        $place = self::place(Args::string($args, 'path') ?? '');
        if (($args['machine_in_folder'] ?? false) !== true || $folder === null || ($place === 'secret' && $action === 'edit')) {
            return null;
        }
        $id = Args::int($args, 'machine_id') ?? 0;
        $name = Args::string($args, 'machine_name') ?? '';
        return $place === 'secret'
            ? [GrantKeys::machineSecretFolder($id, $folder), sprintf(t('agent.grants.wide_machine_secret_folder'), $folder, $name, $id)]
            : [GrantKeys::machineFolder($id, $folder), sprintf(t('agent.grants.wide_machine_folder'), $folder, $name, $id)];
    }

    /**
     * What the card says of the place, a line each.
     *
     * @param array<string, mixed> $args
     */
    public static function warnings(array $args): string {
        $path = Args::string($args, 'path') ?? '';
        $place = self::place($path);
        return match ($place) {
            null => '',
            'never' => sprintf(t('tool.ssh_run.never_warning'), sprintf(t('machine.files.never_place'), MachinePaths::never($path) ?? '')) . "\n",
            'secret' => t('tool.machine_write.secret_warning') . "\n",
            default => sprintf(t('tool.machine_file.instructions_warning'), t('machine.place.' . $place)) . "\n",
        };
    }

    /**
     * Why the button of the folder is not on the card, when its client is too old to say where a file lands.
     *
     * @param array<string, mixed> $args
     */
    public static function oldClient(array $args): string {
        return ($args['machine_old_client'] ?? false) === true && MachinePaths::inside(Args::string($args, 'path') ?? '', Args::string($args, 'machine_folder') ?? '') ? "\n" . t('tool.machine_file.old_client') : '';
    }

    /**
     * A text to be written, before its card: its size, whether it lands in the folder of the project and, where the file may be
     * read, what it replaces. Nothing the file holds goes into the arguments, only numbers and its sum.
     *
     * @param array<string, mixed> $args arguments MachineTarget fixed, the path whole
     * @return array<string, mixed>|string
     */
    public function prepareText(array $args, Cancellation $cancellation): array|string {
        $content = Args::string($args, 'content') ?? '';
        if (strlen($content) > self::CONTENT_MAX) {
            return sprintf(t('tool.machine_write.too_big'), number_format(strlen($content), 0, '.', ' '));
        }
        if (str_contains($content, "\0") || !mb_check_encoding($content, 'UTF-8')) {
            return t('tool.machine_write.not_text');
        }
        $marks = $this->inFolder($args, $cancellation) ? ['machine_in_folder' => true] : [];
        $machine = ($args['overwrite'] ?? false) === true && self::readable($args) ? $this->machines->byId(Args::int($args, 'machine_id') ?? 0) : null;
        if ($machine !== null) {
            $before = $this->before($machine, Args::string($args, 'path') ?? '', Args::int($args, 'caller'), null, $cancellation);
            if ($before->known) {
                $change = $before->content === null ? null : $before->changed(Args::string($args, 'path') ?? '', $content);
                $marks['machine_was'] = $change === null ? [] : ['size' => strlen((string) $before->content), 'added' => $change->added, 'removed' => $change->removed];
                if ($before->content !== null && ($args['machine_expects'] ?? false) === true) {
                    $marks['machine_expect'] = hash('sha256', $before->content);
                }
            }
        }
        return $marks + $args;
    }

    /**
     * The card of a text to be written.
     *
     * @param array<string, mixed> $args
     */
    public static function cardOfText(array $args): string {
        $content = Args::string($args, 'content') ?? '';
        $path = Args::string($args, 'path') ?? '';
        $lines = explode("\n", str_ends_with($content, "\n") ? substr($content, 0, -1) : $content);
        /** @var mixed $was */
        $was = $args['machine_was'] ?? null;
        $was = is_array($was) ? $was : null;
        [$size, $added, $removed] = array_map(static fn(string $key): ?int => self::number($was ?? [], $key), ['size', 'added', 'removed']);
        $over = match (true) {
            ($args['overwrite'] ?? false) !== true, $was === [] => t('tool.machine_write.describe_new'),
            $size !== null && $added !== null && $removed !== null => sprintf(t('tool.machine_write.describe_over'), number_format($size, 0, '.', ' '), $added, $removed),
            default => t('tool.machine_write.describe_blind'),
        };
        $card = self::warnings($args) . sprintf(
            t('tool.machine_write.describe'),
            Args::string($args, 'machine_name') ?? '',
            Args::int($args, 'machine_id') ?? 0,
            Args::string($args, 'fingerprint') ?? '',
            CardText::command($path),
            number_format(strlen($content), 0, '.', ' '),
            $content === '' ? 0 : count($lines),
        ) . "\n" . $over . self::oldClient($args);
        if ($content === '') {
            return $card;
        }
        $shown = self::shown(array_slice($lines, 0, self::SHOWN_LINES), '│ ', MachinePaths::secret($path), self::SHOWN);
        $left = count($lines) - count($shown);
        return $card . "\n" . t('tool.machine_write.describe_begin') . "\n" . implode("\n", $shown) . ($left > 0 ? "\n" . sprintf(t('tool.machine_write.describe_more'), $left) : '');
    }

    /**
     * The card of the edits of a file.
     *
     * @param array<string, mixed> $args
     */
    public static function cardOfEdits(array $args): string {
        $edits = Edit::listFrom($args['edits'] ?? null);
        $edits = is_string($edits) ? [] : $edits;
        $path = Args::string($args, 'path') ?? '';
        $secret = MachinePaths::secret($path);
        /** @var mixed $spots */
        $spots = $args['machine_spots'] ?? null;
        $spots = is_array($spots) ? $spots : [];
        $card = self::warnings($args) . sprintf(
            t('tool.machine_edit.describe'),
            Args::string($args, 'machine_name') ?? '',
            Args::int($args, 'machine_id') ?? 0,
            Args::string($args, 'fingerprint') ?? '',
            CardText::command($path),
            count($edits),
        ) . self::oldClient($args);
        $room = self::EDITS_SHOWN;
        foreach ($edits as $i => $edit) {
            if ($room <= 0) {
                return $card . "\n" . sprintf(t('tool.machine_write.describe_more'), count($edits) - $i) . ' ' . t('tool.machine_edit.describe_more');
            }
            /** @var mixed $spot */
            $spot = $spots[$i] ?? null;
            $line = is_array($spot) ? self::number($spot, 'line') : null;
            $count = is_array($spot) ? self::number($spot, 'count') ?? 0 : 0;
            $card .= "\n" . match (true) {
                $line === null => sprintf(t('tool.machine_edit.describe_blind'), $i + 1),
                $edit->all => sprintf(t('tool.machine_edit.describe_all'), $i + 1, $count, $line),
                default => sprintf(t('tool.machine_edit.describe_spot'), $i + 1, $line),
            };
            foreach (['−' => $edit->old, '+' => $edit->new] as $sign => $text) {
                $lines = $text === '' ? [] : explode("\n", rtrim($text, "\n"));
                $shown = self::shown(array_slice($lines, 0, self::EDIT_LINES), $sign . ' ', $secret, max(1, $room));
                $room -= mb_strlen(implode('', $shown));
                $card .= ($shown === [] ? '' : "\n" . implode("\n", $shown)) . (count($lines) > count($shown) ? "\n" . sprintf(t('tool.machine_write.describe_more'), count($lines) - count($shown)) : '');
            }
        }
        return $card;
    }

    /** @param array<array-key, mixed> $of */
    private static function number(array $of, string $key): ?int {
        /** @var mixed $value */
        $value = $of[$key] ?? null;
        return is_int($value) ? $value : null;
    }

    /**
     * Lines of a text as a card may show them: a sign before each, so none looks like a line of the card itself, no signs
     * that turn or hide a text, and in a place of secrets only the names.
     *
     * @param list<string> $lines
     * @return list<string>
     */
    private static function shown(array $lines, string $sign, bool $secret, int $room): array {
        $out = [];
        foreach ($lines as $line) {
            if ($secret) {
                $line = preg_match('~^(\s*[\w.\- ]{1,80}?\s*[=:])~u', $line, $m) === 1 ? $m[1] . '***' : (trim($line) === '' ? '' : '***');
            }
            $line = (string) preg_replace('~\p{Cf}~u', '�', CardText::command($line));
            $line = mb_strlen($line) > self::SHOWN_LINE ? mb_substr($line, 0, self::SHOWN_LINE) . '…' : $line;
            $room -= mb_strlen($line);
            if ($room < 0 && $out !== []) {
                break;
            }
            $out[] = $sign . $line;
        }
        return $out;
    }

    /**
     * A file as it is on the machine, in the journal as a read.
     *
     * @throws MachineFailure no such file, a refusal, or a file over $max (then with $tooLarge as its words)
     */
    public function read(Machine $machine, string $path, int $max, string $tooLarge, ?int $member, ?int $run, Cancellation $cancellation): string {
        $record = $this->record($machine, $member, $run, 'file read ' . $path, CommandClass::READ);
        $local = self::local();
        try {
            $this->files->receive($machine, $path, $local, $cancellation, static fn(int $size): ?string => $size > $max ? $tooLarge : null);
            $text = read($local);
            $this->journal(['event' => 'done', 'exit' => 0] + $record);
            return $text;
        } catch (MachineFailure $e) {
            $this->journal(['event' => $e->refused ? 'refused' : 'failed', 'error' => mb_substr($e->getMessage(), 0, 300)] + $record);
            throw $e;
        } finally {
            @unlink($local);
        }
    }

    /** The file before a write, for the difference; not known when it is too large or not given. */
    public function before(Machine $machine, string $path, ?int $member, ?int $run, Cancellation $cancellation): FileBefore {
        try {
            return new FileBefore(true, $this->read($machine, $path, FileChange::READ_MAX, 'too large', $member, $run, $cancellation));
        } catch (MachineFailure $e) {
            return new FileBefore(self::missing($e));
        }
    }

    /** The client names a file that is not there in these words (clients/connect, files.existing). */
    public static function missing(MachineFailure $e): bool {
        return str_contains($e->getMessage(), 'no such file');
    }

    /**
     * The machine of a fixed call, while it is the same one and on.
     *
     * @param array<string, mixed> $args
     */
    public function machine(array $args): ?Machine {
        $machine = $this->machines->byId(Args::int($args, 'machine_id') ?? 0);
        return $machine !== null && $machine->type === Machine::TYPE_MACHINE && $machine->status === Machine::ACTIVE && $machine->memberId === Args::int($args, 'holder') ? $machine : null;
    }

    /**
     * A write into a "never" place that its card did not allow.
     *
     * @param array<string, mixed> $args
     */
    public function refusedNever(Machine $machine, array $args, string $action, ToolContext $context): ?ToolResult {
        $path = Args::string($args, 'path') ?? '';
        $never = MachinePaths::never($path);
        if ($never === null || $context->approved) {
            return null;
        }
        $this->journal(['event' => 'refused', 'error' => 'never: ' . $never] + $this->record($machine, $context->member->id, $context->runId, self::command($args, $action), CommandClass::HARDLINE));
        return ToolResult::error(sprintf(t('server.server_console.eta_komanda_zapreschena_vsegda'), sprintf(t('machine.files.never_place'), $never)));
    }

    /**
     * The write itself. $fill puts the content into a local file and gives the words of the result for a size; the journal is
     * opened before anything goes and closed whatever happens.
     *
     * @param array<string, mixed> $args
     * @param \Closure(string): mixed $fill
     * @param \Closure(int): string $words
     * @param FileBefore|null $before what the file was, if it is known already
     * @param string|null $expect the sum of the file this write replaces; the machine refuses when it is another one
     */
    public function deliver(Machine $machine, array $args, string $action, \Closure $fill, \Closure $words, ?FileBefore $before, ?string $expect, ToolContext $context): ToolResult {
        $refused = $this->refusedNever($machine, $args, $action, $context);
        if ($refused !== null) {
            return $refused;
        }
        $path = Args::string($args, 'path') ?? '';
        $overwrite = $action === 'edit' || (($args['overwrite'] ?? false) === true && ($args['machine_was'] ?? null) !== []);
        $record = $this->record($machine, $context->member->id, $context->runId, self::command($args, $action), MachinePaths::never($path) === null ? CommandClass::CHANGE : CommandClass::HARDLINE);
        try {
            $this->audit->append(['event' => 'start'] + $record);
        } catch (Throwable $e) {
            $this->logger->error('Command journal is down; the transfer did not start', ['machine' => $machine->id, 'error' => $e::class]);
            return ToolResult::error(t('server.server_console.zhurnal_komand_nedostupen_komanda_ne'));
        }
        $started = hrtime(true);
        $local = self::local();
        try {
            $fill($local);
            $this->skillFile($path, $local);
            // spec: brief/client-app.md#подробности-шага — what the file was, for the difference
            $before ??= !$overwrite ? new FileBefore(true) : (self::readable($args) ? $this->before($machine, $path, $context->member->id, $context->runId, $context->cancellation) : new FileBefore(false));
            $size = $this->files->send(
                $machine,
                $local,
                $path,
                $overwrite,
                $context->cancellation,
                root: ($args['machine_in_folder'] ?? false) === true ? Args::string($args, 'machine_project_folder') : null,
                allowed: $this->allowed($machine, $context),
                expect: $expect,
            );
            $after = $size <= FileChange::READ_MAX ? read($local) : null;
            $step = StepDetail::files('member:' . $machine->memberId, $after === null ? FileChange::of($path, null, '', false) : $before->changed($path, $after));
        } catch (MachineFailure $e) {
            $this->journal(['event' => $e->refused ? 'refused' : 'failed', 'error' => mb_substr($e->getMessage(), 0, 300)] + $record);
            return ToolResult::error($e->refused && str_contains($e->getMessage(), self::CHANGED) ? sprintf(t('tool.machine_edit.changed'), $path) : SecretMasker::mask($e->getMessage()));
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
        return ToolResult::ok($words($size), $step);
    }

    /**
     * The text of the call onto the machine.
     *
     * @param array<string, mixed> $args
     */
    public function writeText(array $args, ToolContext $context): ToolResult {
        $machine = $this->machine($args);
        if ($machine === null) {
            return ToolResult::error(sprintf(t('tool.machine_run.not_found'), Args::string($args, 'machine') ?? ''));
        }
        $content = Args::string($args, 'content') ?? '';
        $path = Args::string($args, 'path') ?? '';
        return $this->deliver(
            $machine,
            $args,
            'write',
            static fn(string $local) => write($local, $content),
            static fn(int $size): string => sprintf(t('tool.machine_write.done'), $path, number_format($size, 0, '.', ' ')),
            null,
            Args::string($args, 'machine_expect'),
            $context,
        );
    }

    /**
     * The machine once more, before a transfer goes on after a lost link: still on, still of the same holder, and the
     * member who asked is still one.
     *
     * spec: brief/connections.md#докачка
     *
     * @return \Closure(): ?Machine
     */
    public function allowed(Machine $machine, ToolContext $context): \Closure {
        return function () use ($machine, $context): ?Machine {
            $now = $this->machines->byId($machine->id);
            return $now !== null && $now->status === Machine::ACTIVE && $now->memberId === $machine->memberId
                && $this->members->find($context->member->id)?->status === MemberStatus::Active ? $now : null;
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
        $text = (int) @filesize($local) <= \OpenCCK\App\Skill\ImportedSkill::READ_BYTES ? read($local) : null;
        $verdict = $text === null ? null : MachineSkills::check($name, $text);
        if ($verdict === null || $verdict['state'] !== MachineSkills::OK) {
            throw new MachineFailure(sprintf(t('tool.machine_file.not_a_skill'), $verdict['reason'] ?? sprintf(t('tool.machine_file.skill_name'), $name)), true);
        }
    }

    /** @param array<string, mixed> $args */
    private static function command(array $args, string $action): string {
        $path = Args::string($args, 'path') ?? '';
        /** @var mixed $edits */
        $edits = $args['edits'] ?? null;
        return match ($action) {
            'put' => sprintf('file put %s <> sandbox:%s', $path, Args::string($args, 'sandbox_path') ?? ''),
            'write' => sprintf('file write %s (%d bytes)', $path, strlen(Args::string($args, 'content') ?? '')),
            default => sprintf('file edit %s (%d)', $path, is_array($edits) ? count($edits) : 0),
        };
    }

    /** @return array{member: ?int, run: ?int, server: string, command: string, class: string, exit: ?int, ms: ?int, error: ?string} */
    private function record(Machine $machine, ?int $member, ?int $run, string $command, string $class): array {
        return ['member' => $member, 'run' => $run, 'server' => 'machine:' . $machine->id, 'command' => SecretMasker::mask($command), 'class' => $class, 'exit' => null, 'ms' => null, 'error' => null];
    }

    /** @param array{member: ?int, run: ?int, server: string, command: string, class: string, event: string, exit: ?int, ms: ?int, error: ?string} $record */
    private function journal(array $record): void {
        try {
            $this->audit->append($record);
        } catch (Throwable $e) {
            $this->logger->error('Command journal record lost', ['server' => $record['server'], 'event' => $record['event'], 'error' => $e::class]);
        }
    }

    private static function local(): string {
        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'machine-' . bin2hex(random_bytes(8));
    }
}
