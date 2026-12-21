<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\TimeoutCancellation;
use Closure;
use Mercurius\Device\MethodNotFound;
use Mercurius\Device\RpcError;
use Mercurius\Device\Session;
use Mercurius\Device\SessionClosed;
use OpenCCK\App\Skill\ImportedSkill;
use OpenCCK\App\Skill\SkillGuard;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\MachineRepository;
use OpenCCK\Domain\Repository\MachineSkillRepository;
use OpenCCK\Domain\Skill\Skill;
use Psr\Log\LoggerInterface;
use Throwable;

use function Amp\async;
use function Amp\delay;
use function Amp\File\deleteFile;
use function Amp\File\read;

/**
 * Machine skills: the skills in `.mercurius/skills` of the working folder of a machine and of the folders of projects
 * on it. The connect client names them (`skills.list`) and says when they change (`skills.changed`); the server does
 * not take its word for anything — it reads each new or changed SKILL.md itself (`file.read`), counts the sum, takes
 * the description from what it read and checks the text with SkillGuard. A dangerous or unreadable skill is kept in
 * quarantine: in the list, with the reason, never given to a run.
 *
 * spec: brief/skills-mcp.md#раскрытие-по-проводу
 * spec: brief/skills-mcp.md#согласие-и-проверка
 * ref: references/hermes-agent/agent/skill_utils.py@e96221fa:L615-L665 (is_quarantined_project_skill) — a skill of a
 *      folder someone else fills is scanned when read, the verdict cached by content; a failed scan quarantines too
 */
final class MachineSkills {
    /** the working folder of the machine */
    public const WORK = 'work';
    /** skills of one folder the server keeps */
    public const PER_FOLDER = 40;
    /** the longest description kept: one line of the index */
    public const DESCRIPTION = 120;
    /** a skill can be given to a run */
    public const OK = 'ok';
    /** the check refused it, or it could not be checked */
    public const QUARANTINE = 'quarantine';
    /** it could not be read (too big, gone, a broken transfer) */
    public const UNREADABLE = 'unreadable';
    /** the client names no more than this many folders of projects; more are not asked */
    private const FOLDERS = 20;
    private const LIST_TIMEOUT = 10.0;
    /** bytes of SKILL.md one refresh of a machine reads at most; the rest waits for the next */
    private const REFRESH_BYTES = 4 * 1024 * 1024;
    /** the whole refresh of a machine */
    private const REFRESH_TIMEOUT = 120.0;

    /** @var array<int, true> machines whose list is being made */
    private array $running = [];
    /** @var array<int, true> machines that changed again while their list was made */
    private array $again = [];
    /** @var array<int, float> when the list of a machine was last made */
    private array $last = [];

    /**
     * @param float $every the least pause between two lists of one machine: a flood of notifications makes one more list
     */
    public function __construct(
        private readonly MachineSkillRepository $skills,
        private readonly MachineRepository $machines,
        private readonly MachineHub $hub,
        private readonly MachineFiles $files,
        private readonly LoggerInterface $logger,
        private readonly float $every = 10.0,
    ) {}

    /** the holder said yes to the skills of a folder */
    public const YES = 'yes';
    /** the holder said no, or turned them off */
    public const NO = 'no';
    /** the holder was asked and has not answered */
    public const ASKED = 'asked';

    /** @var (Closure(Machine, string, list<string>): bool)|null asks the holder about the skills of a folder; false — not delivered */
    private ?Closure $ask = null;
    /** @var (Closure(Machine, string, list<string>): mixed)|null tells the holder skills came or changed after a yes */
    private ?Closure $changed = null;

    /**
     * spec: brief/skills-mcp.md#согласие-и-проверка — the card of a folder and the news of skills that came after it
     *
     * @param Closure(Machine, string, list<string>): bool $ask
     * @param Closure(Machine, string, list<string>): mixed $changed
     */
    public function useConsent(Closure $ask, Closure $changed): void {
        $this->ask = $ask;
        $this->changed = $changed;
    }

    /**
     * The print a consent holds for: the key of the machine and the path of the folder, so a new path asks again.
     */
    public static function print(Machine $machine, string $path): string {
        return hash('sha256', $machine->fingerprint . "\n" . $path);
    }

    /** The decision about the skills of a folder of a machine as it is now; null — not asked. */
    public function consent(Machine $machine, string $folder): ?string {
        $path = self::folders($machine)[$folder] ?? null;
        return $path === null ? null : $this->skills->consent($machine->id, $folder, self::print($machine, $path));
    }

    /**
     * Records the holder's decision about the folder as it is now; false — the machine names no such folder, or the card
     * was for another path of it ($print — the start of the print the card was sent with).
     */
    public function decide(Machine $machine, string $folder, string $decision, int $by, ?string $print = null): bool {
        $path = self::folders($machine)[$folder] ?? null;
        if ($path === null || ($print !== null && !str_starts_with(self::print($machine, $path), $print))) {
            return false;
        }
        $this->skills->decide($machine->id, $folder, self::print($machine, $path), $decision, $by);
        $this->changed($machine);
        $this->logger->info('Machine skills decided', ['machine' => $machine->id, 'folder' => $folder, 'decision' => $decision, 'by' => $by]);
        return true;
    }

    /** @var list<Closure(Machine): void> told a machine whose list or consent changed */
    private array $watchers = [];

    /**
     * spec: brief/skills-mcp.md#раскрытие-по-проводу — the panels of the client app read the skills again
     *
     * @param Closure(Machine): void $watcher
     */
    public function onChange(Closure $watcher): void {
        $this->watchers[] = $watcher;
    }

    private function changed(Machine $machine): void {
        foreach ($this->watchers as $watcher) {
            try {
                $watcher($machine);
            } catch (Throwable) {
                // the change is made; only the telling failed
            }
        }
    }

    /** The folder key of a project on a machine. */
    public static function projectFolder(int $projectId): string {
        return 'project:' . $projectId;
    }

    /**
     * The handler of the session of a machine: the notification that its skills changed makes the list again;
     * anything else is not a method of the server.
     *
     * @return Closure(string, mixed, Session): mixed
     */
    public function handler(Machine $machine): Closure {
        $id = $machine->id;
        return function (string $method, mixed $params, Session $s) use ($id): mixed {
            if ($method === 'skills.changed') {
                $this->soon($id);
                return null;
            }
            throw new MethodNotFound();
        };
    }

    /**
     * Makes the list of a machine soon, in the background: at most one at a time per machine and not more often than
     * $every; changes that come meanwhile make one more list after it.
     */
    public function soon(int $machineId): void {
        if (isset($this->running[$machineId])) {
            $this->again[$machineId] = true;
            return;
        }
        $this->running[$machineId] = true;
        async(function () use ($machineId): void {
            try {
                do {
                    unset($this->again[$machineId]);
                    $wait = ($this->last[$machineId] ?? 0.0) + $this->every - microtime(true);
                    if ($wait > 0) {
                        delay($wait);
                    }
                    $this->last[$machineId] = microtime(true);
                    $machine = $this->machines->byId($machineId);
                    if ($machine === null || $machine->status === Machine::REVOKED) {
                        $this->skills->forget($machineId);
                        if ($machine !== null) {
                            $this->changed($machine);
                        }
                        continue;
                    }
                    // a machine that came or went: the panels of its contexts read it again
                    $this->changed($machine);
                    if ($machine->status === Machine::ACTIVE && $this->hub->online($machineId)) {
                        $this->refresh($machine, new TimeoutCancellation(self::REFRESH_TIMEOUT));
                    }
                } while (isset($this->again[$machineId]));
            } catch (Throwable $e) {
                $this->logger->warning('Machine skills were not listed', ['machine' => $machineId, 'error' => $e::class]);
            } finally {
                unset($this->running[$machineId], $this->again[$machineId]);
            }
        })->ignore();
    }

    /** The machine was revoked: its list goes. */
    public function forget(int $machineId): void {
        $this->skills->forget($machineId);
    }

    /**
     * The folders of a machine the client may be asked about: the working folder and the folders of projects.
     *
     * @return array<string, string> folder key => path
     */
    public static function folders(Machine $machine): array {
        $out = [];
        if ($machine->workingFolder !== null) {
            $out[self::WORK] = $machine->workingFolder;
        }
        foreach (array_slice($machine->projectFolders, 0, self::FOLDERS, true) as $id => $path) {
            $out[self::projectFolder($id)] = $path;
        }
        return $out;
    }

    /**
     * Makes the list of a machine now: asks each folder, reads what is new or changed, keeps the rest.
     */
    public function refresh(Machine $machine, Cancellation $cancellation): void {
        if (!in_array('skills', $machine->capabilities, true)) {
            $this->skills->forget($machine->id);
            return;
        }
        $started = microtime(true);
        $known = [];
        foreach ($this->skills->of($machine->id) as $row) {
            $known[$row['folder']][$row['name']] = $row;
        }
        $kept = [];
        $count = 0;
        $quarantined = 0;
        // a client that names a new sum every time cannot make the server read without end
        $budget = self::REFRESH_BYTES;
        foreach (self::folders($machine) as $folder => $path) {
            $listed = $this->list($machine, $path, $cancellation);
            $kept[] = $folder;
            if ($listed === null) {
                continue; // the machine did not answer: what the server knew stays
            }
            $rows = [];
            $fresh = [];
            foreach ($listed as $entry) {
                $old = $known[$folder][$entry['name']] ?? null;
                $reuse = $old !== null && $old['hint'] === $entry['sha256'] && $old['state'] !== self::UNREADABLE;
                if (!$reuse && $entry['size'] > $budget) {
                    if ($old !== null) {
                        $rows[] = $old;
                    }
                    continue;
                }
                if (!$reuse) {
                    $budget -= $entry['size'];
                }
                $row = $reuse ? ['files' => $entry['files']] + $old : $this->read($machine, $path, $entry, $cancellation);
                if ($row !== null) {
                    $rows[] = $row;
                    $count++;
                    $quarantined += $row['state'] === self::OK ? 0 : 1;
                    if (!$reuse && $row['state'] === self::OK && ($old === null || $old['sha256'] !== $row['sha256'])) {
                        $fresh[] = $row['name'];
                    }
                }
            }
            $this->skills->replace($machine->id, $folder, $rows);
            $this->askOrTell($machine, $folder, $path, $rows, $fresh);
        }
        $this->skills->keep($machine->id, $kept);
        $this->changed($machine);
        $this->logger->info('Machine skills listed', ['machine' => $machine->id, 'skills' => $count, 'quarantine' => $quarantined, 'ms' => (int) round((microtime(true) - $started) * 1000.0)]);
    }

    /**
     * The holder is asked once about a folder that has skills (for its path now); after a yes, skills that came or
     * changed are told in one message with a button that turns them off.
     *
     * spec: brief/skills-mcp.md#согласие-и-проверка
     *
     * @param list<array{folder: string, name: string, description: string, hint: string, sha256: string, size: int, files: int, state: string, reason: string}> $rows
     * @param list<string> $fresh
     */
    private function askOrTell(Machine $machine, string $folder, string $path, array $rows, array $fresh): void {
        $ok = array_values(array_map(static fn(array $r): string => $r['name'], array_filter($rows, static fn(array $r): bool => $r['state'] === self::OK)));
        if ($ok === []) {
            return;
        }
        $print = self::print($machine, $path);
        $decision = $this->skills->consent($machine->id, $folder, $print);
        try {
            if ($decision === null && $this->ask !== null) {
                if (($this->ask)($machine, $folder, $ok) === true) {
                    $this->skills->decide($machine->id, $folder, $print, self::ASKED);
                }
            } elseif ($decision === self::YES && $fresh !== [] && $this->changed !== null) {
                ($this->changed)($machine, $folder, $fresh);
            }
        } catch (Throwable $e) {
            $this->logger->warning('The holder of a machine was not told about its skills', ['machine' => $machine->id, 'error' => $e::class]);
        }
    }

    /**
     * What the client names in a folder, checked again here: names by the pattern, a sum and a size, at most
     * PER_FOLDER. Null — the machine did not answer; a refusal is an empty folder.
     *
     * @return list<array{name: string, sha256: string, size: int, files: int}>|null
     */
    private function list(Machine $machine, string $path, Cancellation $cancellation): ?array {
        $session = $this->hub->session($machine->id);
        if ($session === null) {
            return null;
        }
        try {
            /** @var mixed $answer */
            $answer = $session->request('skills.list', ['dir' => $path], self::LIST_TIMEOUT, $cancellation);
        } catch (RpcError $e) {
            // paused by the person on the machine: what the server knew stays until the client tells the pause ended
            return $e->getCode() === -32010 && !str_contains($e->getMessage(), 'paused') ? [] : null;
        } catch (SessionClosed|CancelledException) {
            return null;
        }
        /** @var mixed $raw */
        $raw = is_array($answer) ? ($answer['skills'] ?? null) : null;
        if (!is_array($raw)) {
            return null;
        }
        $out = [];
        $seen = [];
        /** @var mixed $e */
        foreach ($raw as $e) {
            if (count($out) >= self::PER_FOLDER) {
                break;
            }
            if (!is_array($e)) {
                continue;
            }
            /** @var mixed $name */
            $name = $e['name'] ?? null;
            /** @var mixed $sum */
            $sum = $e['sha256'] ?? null;
            /** @var mixed $size */
            $size = $e['size'] ?? null;
            /** @var mixed $files */
            $files = $e['files'] ?? 0;
            if (!is_string($name) || preg_match(Skill::NAME_PATTERN, $name) !== 1 || isset($seen[$name])
                || !is_string($sum) || preg_match('/^[0-9a-f]{64}$/', $sum) !== 1
                || !is_int($size) || $size < 0 || $size > ImportedSkill::READ_BYTES) {
                continue;
            }
            $seen[$name] = true;
            $out[] = ['name' => $name, 'sha256' => $sum, 'size' => $size, 'files' => is_int($files) ? max(0, min($files, 1000)) : 0];
        }
        return $out;
    }

    /** The path of a file of a skill on the machine, with the separator of its system. */
    public static function path(Machine $machine, string $folder, string $name, string $file = 'SKILL.md'): string {
        $sep = $machine->info['os'] === 'windows' ? '\\' : '/';
        $parts = ['.mercurius', 'skills', $name, ...array_filter(explode('/', $file), static fn(string $p): bool => $p !== '.' && $p !== '')];
        return rtrim($folder, '\\/') . $sep . implode($sep, $parts);
    }

    /**
     * Reads a SKILL.md from the machine and makes its row: the sum the server counted, the description from the text,
     * the verdict of the check.
     *
     * @param array{name: string, sha256: string, size: int, files: int} $entry
     * @return array{folder: string, name: string, description: string, hint: string, sha256: string, size: int, files: int, state: string, reason: string}|null
     */
    private function read(Machine $machine, string $folder, array $entry, Cancellation $cancellation): ?array {
        $row = ['folder' => '', 'name' => $entry['name'], 'description' => '', 'hint' => $entry['sha256'], 'sha256' => '', 'size' => $entry['size'], 'files' => $entry['files'], 'state' => self::UNREADABLE, 'reason' => ''];
        try {
            $text = $this->fetch($machine, self::path($machine, $folder, $entry['name']), $cancellation);
        } catch (MachineFailure $e) {
            return ['reason' => mb_substr($e->getMessage(), 0, 200)] + $row;
        }
        $row['sha256'] = hash('sha256', $text);
        $row['size'] = strlen($text);
        $checked = self::check($entry['name'], $text);
        return $checked === null ? null : $checked + $row;
    }

    /**
     * The verdict on the text of a SKILL.md of a machine: its description and state; null — not a skill of this
     * folder (the name in the header is another).
     *
     * @return array{description: string, state: string, reason: string}|null
     */
    public static function check(string $name, string $text): ?array {
        try {
            $head = ImportedSkill::head($text);
            if ($head['name'] !== '' && $head['name'] !== $name) {
                return null;
            }
            $findings = SkillGuard::scan(ImportedSkill::fromFiles(['SKILL.md' => $text], 'machine', ''));
        } catch (Throwable $e) {
            return ['description' => '', 'state' => self::QUARANTINE, 'reason' => 'not a skill: ' . $e::class];
        }
        $description = self::description($head['description']);
        if (SkillGuard::blocks($findings)) {
            return ['description' => $description, 'state' => self::QUARANTINE, 'reason' => implode('; ', array_slice(SkillGuard::report($findings, 3), 0, 3))];
        }
        return ['description' => $description, 'state' => self::OK, 'reason' => ''];
    }

    /**
     * A description as the index shows it: one line, no control or invisible characters, no angle brackets that
     * could pose as markup, at most DESCRIPTION characters.
     *
     * ref: docs/claude-code-skills.md:L313 (fetched 2026-12-21) — the description of a skill loses its control
     *      characters and its angle brackets before it reaches the model
     */
    public static function description(string $text): string {
        $text = preg_replace('/[\p{C}]+/u', ' ', $text) ?? '';
        $text = str_replace(['<', '>'], ['‹', '›'], $text);
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        return mb_strlen($text) > self::DESCRIPTION ? mb_substr($text, 0, self::DESCRIPTION - 1) . '…' : $text;
    }

    /**
     * Writes a skill into the skills of a folder of a machine: SKILL.md and its files, the folders made by the client.
     * The list of the machine is made again after it.
     *
     * spec: brief/skills-mcp.md#запись-скиллов-на-машину
     *
     * @return string the folder of the skill on the machine
     * @throws MachineFailure
     */
    public function write(Machine $machine, string $folder, ImportedSkill $bundle, Cancellation $cancellation): string {
        if (!in_array('skills', $machine->capabilities, true)) {
            throw new MachineFailure(sprintf(\Mercurius\I18n\t('machine.skills.old_client'), $machine->name, $machine->id), true);
        }
        $files = ['SKILL.md' => "---\nname: " . $bundle->name . "\ndescription: " . str_replace("\n", ' ', $bundle->description) . "\n---\n\n" . $bundle->body . "\n"] + $bundle->files;
        foreach ($files as $path => $text) {
            $local = tempnam(sys_get_temp_dir(), 'mskill');
            if ($local === false) {
                throw new MachineFailure('no temporary file');
            }
            try {
                \Amp\File\write($local, $text);
                $this->files->send($machine, $local, self::path($machine, $folder, $bundle->name, $path), true, $cancellation, true);
            } finally {
                try {
                    deleteFile($local);
                } catch (Throwable) {
                }
            }
        }
        $this->logger->info('A skill was written onto a machine', ['machine' => $machine->id, 'files' => count($files)]);
        $this->soon($machine->id);
        return self::path($machine, $folder, $bundle->name, '.');
    }

    /** files of a skill named to the model */
    private const FILES = 50;

    /**
     * The files of a skill folder on the machine, two levels down, without hidden names and links: what skill_view
     * names after the text. Empty when the machine does not answer.
     *
     * @return list<string>
     */
    public function files(Machine $machine, string $folder, string $name, Cancellation $cancellation): array {
        $out = [];
        $queue = [''];
        while ($queue !== [] && count($out) < self::FILES) {
            $sub = array_shift($queue);
            try {
                $listed = $this->files->list($machine, self::path($machine, $folder, $name, $sub === '' ? '.' : $sub), $cancellation);
            } catch (MachineFailure) {
                continue;
            }
            foreach ($listed['entries'] as $e) {
                if (preg_match('~^(?!\.)[A-Za-z0-9_-][A-Za-z0-9._-]{0,99}$~', $e['name']) !== 1) {
                    continue;
                }
                $path = $sub === '' ? $e['name'] : $sub . '/' . $e['name'];
                if ($e['type'] === 'd' && substr_count($path, '/') < 1 && !in_array($e['name'], ['node_modules', '__pycache__'], true)) {
                    $queue[] = $path;
                } elseif ($e['type'] === 'f' && $path !== 'SKILL.md' && count($out) < self::FILES) {
                    $out[] = $path;
                }
            }
        }
        sort($out);
        return $out;
    }

    /**
     * A text file of the machine, at most ImportedSkill::READ_BYTES.
     *
     * @throws MachineFailure
     */
    public function fetch(Machine $machine, string $path, Cancellation $cancellation): string {
        $local = tempnam(sys_get_temp_dir(), 'mskill');
        if ($local === false) {
            throw new MachineFailure('no temporary file');
        }
        try {
            // a link planted in a cloned skill folder would send another file under an innocent name
            $this->files->receive($machine, $path, $local, $cancellation, static fn(int $size): ?string => $size > ImportedSkill::READ_BYTES ? 'too big' : null, true);
            return read($local);
        } finally {
            try {
                deleteFile($local);
            } catch (Throwable) {
            }
        }
    }
}
