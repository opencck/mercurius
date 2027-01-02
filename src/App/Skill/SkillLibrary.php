<?php

declare(strict_types=1);

namespace OpenCCK\App\Skill;

use Amp\Cancellation;
use Amp\NullCancellation;
use Closure;
use OpenCCK\App\Agent\Sandbox\Sandbox;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Entity\Permission;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Project\Project;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function Amp\async;
use function Amp\Future\await;
use function Mercurius\I18n\t;

/**
 * Where the agent's skills are: all are ordinary directories with a SKILL.md and files next to it, in four places —
 * - built-in: `skills/<name>/` of the code (submodules), the same everywhere, read-only; a copy lies in the root of the
 *   sandbox (`.mercurius/builtin/`) for the owners to read;
 * - global: `.mercurius/skills/<name>/` in the owners' area (the root of the sandbox) — written by the owners, read
 *   everywhere;
 * - the member's: `.mercurius/skills/<name>/` in their sandbox folder — for their private chat with the agent;
 * - the project's: `projects/<number>/.mercurius/skills/<name>/` in the sandbox folder of the project's owner — for every chat
 *   and forum topic the project is active in.
 * They add up; the same name in a nearer place wins (project → member → global → built-in), like the tiers of hermes
 * (references/hermes-agent/agent/skill_utils.py@e96221fa:L400-L423, get_skill_search_roots: project > local > …). A skill moves between places as
 * a directory: a built-in one copied into a folder can be changed there; a folder's skill can become a submodule.
 *
 * spec: brief/skills-mcp.md#скиллы--файлы-встроенные-участника-и-проекта — skills are files: built-in ones plus the folders of the member and the project
 *
 * @phpstan-type CatalogSkill array{description: string, where: string, dir: ?string, owner: ?int, machine?: int, folder?: string, path?: string, skill?: string, holder?: int, shadows?: list<string>}
 * @psalm-type CatalogSkill = array{description: string, where: string, dir: ?string, owner: ?int, machine?: int, folder?: string, path?: string, skill?: string, holder?: int, shadows?: list<string>}
 */
final class SkillLibrary {
    /** spec: brief/skills-mcp.md#скиллы--файлы-встроенные-участника-и-проекта — the layout of skills */
    public const MINE = '.mercurius/skills';
    /** where the member's skills were in the old layout; SkillFolders moves them */
    public const LEGACY_MINE = 'skills';
    /** the holder of the owners' area: the global skills lie in its root */
    public const AGENT_OWNERS = \OpenCCK\App\Agent\Tool\Sandbox\SandboxTool::AGENT_OWNERS_AREA;
    /** the copy of the built-in skills in the owners' area, read only */
    public const BUILTIN_COPY = '.mercurius/builtin';
    /** skills read from one folder; more are left out of the index */
    private const PER_PLACE = 40;

    /**
     * @param array<string, ImportedSkill> $builtin name => skill
     * @param Closure(int): ?SandboxLimits $limitsOf the sandbox limits of a member; null — they have no sandbox
     * @param Closure(): ?int $ownerId the agent's owner: the owner of projects without one
     */
    public function __construct(
        private readonly array $builtin,
        private readonly ?Sandbox $sandbox,
        private readonly Closure $limitsOf,
        private readonly Closure $ownerId,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {}

    private ?\OpenCCK\Domain\Repository\SkillUsageRepository $usage = null;
    private ?\OpenCCK\Domain\Repository\SkillEditRepository $edits = null;
    /** a file of a skill kept in the journal of edits at most this big */
    private const EDIT_FILE_BYTES = 1_000_000;
    /** a file of a draft folder a skill is saved from */
    private const DRAFT_FILE_BYTES = 5_000_000;

    /**
     * Where a skill of this conversation came from and where it lies: null when it is built in or has no source.
     *
     * spec: brief/skills-mcp.md#учёт-использования-журнал-правок-и-обновление-скиллов — /skill update
     *
     * @return array{source: string, revision: string, target: array{owner: int, dir: string, limits: SandboxLimits}}|null
     */
    public function origin(Member $sender, ?Project $project, string $name, Cancellation $cancellation): ?array {
        $skill = $this->catalog($sender, $project, $cancellation)[$name] ?? null;
        if ($skill === null || self::onMachine($skill) || $skill['dir'] === null || $skill['owner'] === null || $this->sandbox === null || !$this->changeable($sender, $project, $skill)) {
            return null;
        }
        $limits = ($this->limitsOf)($skill['owner']);
        if ($limits === null) {
            return null;
        }
        try {
            $raw = $this->sandbox->fetch($skill['owner'], $limits, $skill['dir'] . '/SKILL.md', ImportedSkill::READ_BYTES, $cancellation);
        } catch (\OpenCCK\App\Agent\Sandbox\SandboxFailure) {
            return null;
        }
        $origin = ImportedSkill::origin($raw);
        if ($origin['source'] === '') {
            return null;
        }
        return $origin + ['target' => ['owner' => $skill['owner'], 'dir' => dirname($skill['dir']), 'limits' => $limits]];
    }

    /** spec: brief/skills-mcp.md#учёт-использования-журнал-правок-и-обновление-скиллов — a journal of skill edits with a rollback of one record */
    public function useEdits(\OpenCCK\Domain\Repository\SkillEditRepository $edits): void {
        $this->edits = $edits;
    }

    /**
     * The edits of a skill of this conversation, newest first.
     *
     * @return list<array{id: int, at: int, source: string, created: bool}>
     */
    public function history(Member $sender, ?Project $project, string $name): array {
        $skill = $this->catalog($sender, $project)[$name] ?? null;
        if ($skill === null || self::onMachine($skill) || $skill['dir'] === null || $skill['owner'] === null || $this->edits === null) {
            return [];
        }
        return $this->edits->forSkill($skill['owner'], $skill['dir'], 20);
    }

    /**
     * Brings a skill's folder back to what it held before edit $id: the files of that time are written, files added
     * since go; an edit that made the skill removes it. The rollback is an edit too. Null when done, else why not.
     */
    public function rollback(Member $sender, ?Project $project, string $name, int $id, Cancellation $cancellation): ?string {
        $skill = $this->catalog($sender, $project, $cancellation)[$name] ?? null;
        if ($skill !== null && self::onMachine($skill)) {
            return sprintf(t('skill.library.on_machine'), $name);
        }
        $edit = $this->edits?->find($id);
        if ($skill === null || $skill['dir'] === null || $skill['owner'] === null || $edit === null
            || $edit['owner'] !== $skill['owner'] || $edit['dir'] !== $skill['dir']) {
            return sprintf(t('skill.library.no_edit'), $id, $name);
        }
        if (!$this->changeable($sender, $project, $skill)) {
            return sprintf(t('skill.library.not_yours'), $name);
        }
        $limits = ($this->limitsOf)($skill['owner']);
        if ($limits === null || $this->sandbox === null) {
            return sprintf(t('skill.library.builtin_off_only'), $name);
        }
        $now = $this->folder($skill['owner'], $limits, $skill['dir'], $cancellation);
        // the journal keeps text: binary files are not in it and stay as they are
        $gone = $edit['before'] === null ? [$skill['dir']] : array_map(static fn(int|string $p): string => $skill['dir'] . '/' . $p, array_keys(array_diff_key($now ?? [], $edit['before'])));
        if ($gone !== []) {
            $this->sandbox->exec($skill['owner'], $limits, 'skill-rollback-' . $skill['owner'], 'rm -rf -- ' . implode(' ', array_map(self::quoted(...), $gone)), '.', 30, $cancellation);
        }
        foreach ($edit['before'] ?? [] as $path => $text) {
            $this->sandbox->write($skill['owner'], $limits, $skill['dir'] . '/' . $path, $text, $cancellation);
        }
        $this->edits?->record($skill['owner'], $skill['dir'], $name, $now, 'rollback #' . $id);
        $this->changed($project?->id);
        return null;
    }

    /**
     * The files of a skill's folder now, path => text; null — there is no such folder. With $whole — the binary ones too,
     * and a file too big to take is a refusal, not a silent loss.
     *
     * @return array<string, string>|null
     * @throws \RuntimeException a file over the limit, with $whole
     */
    private function folder(int $folderHolder, SandboxLimits $limits, string $dir, Cancellation $cancellation, bool $whole = false): ?array {
        if ($this->sandbox === null) {
            return null;
        }
        try {
            // a request deeper than the executor lists is refused whole, and a skill folder would read as empty
            $entries = $this->sandbox->list($folderHolder, $limits, $dir, \OpenCCK\Sandbox\Files::DEPTH_MAX, $cancellation);
        } catch (\OpenCCK\App\Agent\Sandbox\SandboxFailure) {
            return null;
        }
        $files = [];
        foreach ($entries as $entry) {
            $max = $whole ? self::DRAFT_FILE_BYTES : self::EDIT_FILE_BYTES;
            if ($entry['type'] !== 'file' || !self::ships($entry['path'])) {
                continue;
            }
            if ($entry['size'] > $max) {
                if ($whole) {
                    throw new \RuntimeException(sprintf(t('skill.library.file_too_big'), $entry['path'], intdiv($max, 1_000_000)));
                }
                continue;
            }
            try {
                $text = $this->sandbox->fetch($folderHolder, $limits, $dir . '/' . $entry['path'], $max, $cancellation);
            } catch (\OpenCCK\App\Agent\Sandbox\SandboxFailure) {
                continue;
            }
            if ($whole || !ImportedSkill::binary($text)) {
                $files[$entry['path']] = $text;
            }
        }
        return $files === [] ? null : $files;
    }

    /** Whether a file of a folder is a part of the skill: hidden names, bytecode and installed packages are not. */
    private static function ships(string $path): bool {
        return preg_match('~(^|/)(\.[^/]*|__pycache__|node_modules)(/|$)|\.pyc$~', $path) !== 1;
    }

    /** A path as one word of a shell command. */
    private static function quoted(string $path): string {
        return "'" . str_replace("'", "'\\''", $path) . "'";
    }

    /** a copy of a skill holds at most this many files and bytes */
    private const COPY_FILES = 300;
    private const COPY_BYTES = 20_000_000;
    private const COPIES = '.mercurius/cache/skills';

    /**
     * A copy of a skill in the folder a run works in, for a skill that lies outside it (built in, global, of the project's
     * owner): its scripts are run and its templates taken from there. The copy is made once for the content of the
     * skill and does not change it; copies not made anew for two weeks go. Null — no copy: too big, refused by the check, no room.
     *
     * spec: brief/skills-mcp.md#папка-скилла-и-его-файлы-в-работе
     * ref: references/hermes-agent/agent/skill_commands.py@e96221fa:L377-L450 (_build_skill_message) — hermes gives the
     *      absolute folder of the skill, one disk for all; here the folders of members are closed to each other, so the
     *      files come to the run
     *
     * @return string|null the folder of the copy, from the folder of the run
     */
    public function copyFor(string $name, ?string $dir, ?int $keeper, int $holder, SandboxLimits $limits, Cancellation $cancellation): ?string {
        if ($this->sandbox === null) {
            return null;
        }
        $sandbox = $this->sandbox;
        try {
            $builtin = $dir === null || $keeper === null ? ($this->builtin[$name] ?? null) : null;
            $from = $keeper === null ? null : ($this->limitsOf)($keeper);
            $entries = [];
            if ($builtin !== null) {
                $entries['SKILL.md'] = hash('sha256', $builtin->skillMd());
                foreach ($builtin->all() as $path => $bytes) {
                    $entries[$path] = hash('sha256', $bytes);
                }
            } elseif ($dir !== null && $keeper !== null && $from !== null) {
                $size = 0;
                foreach ($sandbox->list($keeper, $from, $dir, \OpenCCK\Sandbox\Files::DEPTH_MAX, $cancellation) as $entry) {
                    if ($entry['type'] === 'file' && self::ships($entry['path'])) {
                        $entries[$entry['path']] = $entry['size'] . ':' . ($entry['modified'] ?? 0);
                        $size += $entry['size'];
                    }
                }
                if ($size > self::COPY_BYTES) {
                    return null;
                }
            }
            if (!isset($entries['SKILL.md']) || count($entries) > self::COPY_FILES) {
                return null;
            }
            ksort($entries);
            $print = substr(hash('sha256', serialize([$dir, $keeper, $entries])), 0, 12);
            $copy = self::COPIES . '/' . $name . '-' . $print;
            try {
                if (trim($sandbox->fetch($holder, $limits, $copy . '/.print', 100, $cancellation)) === $print) {
                    return $copy;
                }
            } catch (\OpenCCK\App\Agent\Sandbox\SandboxFailure) {
                // no copy yet
            }
            /** @var \ArrayObject<string, string> $got */
            $got = new \ArrayObject();
            if ($builtin === null && $dir !== null && $keeper !== null && $from !== null) {
                $read = static function (string $path) use ($sandbox, $keeper, $from, $dir, $cancellation, $got): void {
                    $got[$path] = $sandbox->fetch($keeper, $from, $dir . '/' . $path, self::COPY_BYTES, $cancellation);
                };
                foreach (array_chunk(array_keys($entries), 4) as $some) {
                    await(array_map(static fn(string $path): \Amp\Future => async($read, $path), $some));
                }
            }
            $bundle = $builtin ?? ImportedSkill::fromFiles($got->getArrayCopy(), 'folder', '');
            if (SkillGuard::blocks(SkillGuard::scan($bundle))) {
                $this->logger->warning('A skill is not copied for a run: refused by the check', ['dir' => $dir]);
                return null;
            }
            $sandbox->put($holder, $limits, $copy . '/SKILL.md', $bundle->skillMd(), $cancellation);
            foreach (array_chunk($bundle->all(), 4, true) as $some) {
                $writes = [];
                foreach ($some as $path => $bytes) {
                    $writes[] = async($sandbox->put(...), $holder, $limits, $copy . '/' . $path, $bytes, $cancellation);
                }
                await($writes);
            }
            $sandbox->exec($holder, $limits, 'skill-copy-' . $holder, implode('; ', array_filter([
                self::runnable($bundle, $copy),
                'find ' . self::COPIES . ' -mindepth 1 -maxdepth 1 -mtime +14 -exec rm -rf {} +',
            ])), '.', 30, $cancellation);
            $sandbox->put($holder, $limits, $copy . '/.print', $print . "\n", $cancellation);
            return $copy;
        } catch (\Amp\CancelledException $e) {
            throw $e;
        } catch (Throwable $e) {
            $this->logger->notice('A skill was not copied for a run', ['error' => $e::class]);
            return null;
        }
    }

    /** The command that lets the scripts of a skill run by themselves (`#!` in the first line); empty — no such files. */
    private static function runnable(ImportedSkill $bundle, string $dir): string {
        $scripts = array_keys(array_filter($bundle->files, static fn(string $text): bool => str_starts_with($text, '#!')));
        return $scripts === [] ? '' : 'chmod u+x -- ' . implode(' ', array_map(static fn(int|string $p): string => self::quoted($dir . '/' . $p), $scripts));
    }

    /**
     * The files of a draft folder in the working folder of a run, path => bytes: skill_save takes a skill from there
     * instead of the files sent again in its arguments. null — no such folder or nothing readable in it.
     *
     * spec: brief/skills-mcp.md#скиллы--файлы-встроенные-участника-и-проекта
     *
     * @return array<string, string>|null
     * @throws \RuntimeException a file too big for a skill
     */
    public function draft(int $holder, SandboxLimits $limits, string $dir, Cancellation $cancellation): ?array {
        $dir = trim(str_replace('\\', '/', $dir), '/');
        return $dir === '' || $dir === '.' ? null : $this->folder($holder, $limits, $dir, $cancellation, true);
    }

    /** spec: brief/skills-mcp.md#учёт-использования-журнал-правок-и-обновление-скиллов — a skill turned off is left out of the index */
    public function useUsage(\OpenCCK\Domain\Repository\SkillUsageRepository $usage): void {
        $this->usage = $usage;
    }

    /** A skill not opened for this many days (or since it was made) is named for /skill off or pin. */
    public const STALE_DAYS = 30;
    private const BUILTIN_PLACE = 'builtin';

    /** Whether the use of skills is counted: pin, off and the marks need it. */
    public function counts(): bool {
        return $this->usage !== null;
    }

    /** The key of the place of a skill for its use: built in, or the owner and the folder of the skills. */
    private static function place(?int $folderHolder, ?string $dir): string {
        return $folderHolder === null || $dir === null ? self::BUILTIN_PLACE : $folderHolder . ':' . dirname($dir);
    }

    /**
     * The use of each skill of this conversation, by the place the skill comes from. A folder skill without a row gets
     * one now: it is first seen now, and it can grow stale from then.
     *
     * spec: brief/skills-mcp.md#учёт-использования-журнал-правок-и-обновление-скиллов — the key of the use is the place and the name
     * ref: references/hermes-agent/agent/curator.py@e96221fa:L234-L235 — a never-active skill is anchored on when it
     *      was made or first seen, so it does not go stale at once nor stay fresh for ever
     *
     * @param array<string, CatalogSkill>|null $catalog
     * @return array<string, array{views: int, last: ?int, created: int, pinned: bool, off: bool}>
     */
    public function stats(Member $sender, ?Project $project, ?array $catalog = null): array {
        if ($this->usage === null) {
            return [];
        }
        $all = $this->usage->stats();
        $out = [];
        foreach ($catalog ?? $this->catalog($sender, $project) as $name => $skill) {
            $place = self::placeOf($skill);
            $own = $skill['skill'] ?? $name;
            $use = $all[$place][$own] ?? $all[''][$own] ?? null;
            if ($use === null && $place !== self::BUILTIN_PLACE) {
                try {
                    $this->usage->created($place, $own);
                } catch (Throwable) {
                }
                $use = ['views' => 0, 'last' => null, 'created' => time(), 'pinned' => false, 'off' => false];
            }
            $here = self::ownSwitch($project, $skill) ? null : $all[self::placeIn($project, $place)][$own]['off'] ?? null;
            if ($here !== null) {
                $use ??= ['views' => 0, 'last' => null, 'created' => time(), 'pinned' => false, 'off' => false];
                // what the holder of a machine turned off stays off everywhere
                $use['off'] = $here || (self::onMachine($skill) && $use['off']);
            }
            if ($use !== null) {
                $out[$name] = $use;
            }
        }
        return $out;
    }

    /**
     * Whether a skill not opened for STALE_DAYS (and not pinned or off) waits for /skill off or pin.
     *
     * @param array{views: int, last: ?int, created: int, pinned: bool, off: bool} $use
     */
    public static function stale(array $use, ?int $now = null): bool {
        return !$use['pinned'] && !$use['off'] && ($use['last'] ?? $use['created']) < ($now ?? time()) - self::STALE_DAYS * 86400;
    }

    /**
     * Skills of this conversation nobody opened for STALE_DAYS, for the review of the owner.
     *
     * @return list<string>
     */
    public function unused(Member $sender, ?Project $project): array {
        return array_keys(array_filter($this->stats($sender, $project), static fn(array $use): bool => self::stale($use)));
    }

    /** the place of a switch of a project: the skill is off there alone */
    private static function placeIn(?Project $project, string $place): string {
        return 'project:' . ($project->id ?? 0) . '|' . $place;
    }

    /**
     * Whether the switch of a skill is its own, for every place it is seen from: outside a project and for the skills of
     * the project itself. A skill that came to a project from elsewhere is switched for this project alone.
     *
     * spec: brief/skills-mcp.md#включение-и-выключение-скилла
     *
     * @param CatalogSkill $skill
     */
    private static function ownSwitch(?Project $project, array $skill): bool {
        return $project === null || (!self::onMachine($skill) && $skill['dir'] !== null && str_starts_with($skill['dir'], 'projects/'));
    }

    /**
     * Whether the member can switch a skill here.
     *
     * @param CatalogSkill $skill
     */
    public function switchable(Member $sender, ?Project $project, array $skill): bool {
        if ($project === null || self::ownSwitch($project, $skill)) {
            return $this->changeable($sender, $project, $skill);
        }
        return $sender->isAgentOwner() || $this->levelOf($project, $sender)?->atLeast(\OpenCCK\Domain\Project\ProjectLevel::Write) === true;
    }

    /**
     * Turns a skill off (out of the index) or on: in a project a skill of another place — for this project alone. false —
     * no such skill, no count or not the member's to switch.
     *
     * spec: brief/skills-mcp.md#включение-и-выключение-скилла
     */
    public function turn(Member $sender, ?Project $project, string $name, bool $on): bool {
        $skill = $this->catalog($sender, $project)[$name] ?? null;
        if ($skill === null || $this->usage === null || !$this->switchable($sender, $project, $skill)) {
            return false;
        }
        $place = self::placeOf($skill);
        $own = $skill['skill'] ?? $name;
        if (self::ownSwitch($project, $skill)) {
            $this->usage->turnOff($place, $own, !$on);
        } else {
            if ($on && self::onMachine($skill) && ($this->usage->stats()[$place][$own]['off'] ?? false)) {
                if (!$this->changeable($sender, $project, $skill)) {
                    return false;
                }
                $this->usage->turnOff($place, $own, false);
            }
            $this->usage->turnOff(self::placeIn($project, $place), $own, !$on);
        }
        $this->changed($project?->id);
        return true;
    }

    /** Pins a skill (never marked stale) or lets it go; false — no such skill, no count or not the member's to change. */
    public function pin(Member $sender, ?Project $project, string $name, bool $on): bool {
        $skill = $this->catalog($sender, $project)[$name] ?? null;
        if ($skill === null || $this->usage === null || !$this->changeable($sender, $project, $skill)) {
            return false;
        }
        $this->usage->pin(self::placeOf($skill), $skill['skill'] ?? $name, $on);
        $this->changed($project?->id);
        return true;
    }

    /** @var list<Closure(?int): void> told the project (null — none) whose skills changed */
    private array $watchers = [];

    /**
     * spec: brief/client-app.md#события-панелей — the panels of skills read their section again
     *
     * @param Closure(?int): void $watcher
     */
    public function onChange(Closure $watcher): void {
        $this->watchers[] = $watcher;
    }

    /** A watcher that fails never breaks the change. */
    private function changed(?int $projectId): void {
        foreach ($this->watchers as $watcher) {
            try {
                $watcher($projectId);
            } catch (Throwable) {
                // the change is made; only the telling failed
            }
        }
    }

    /**
     * Removes a skill: its folder goes to `.mercurius/removed/<name>`, in place of one removed there before; null when
     * removed, else why not. A built-in skill is in the code and can only be turned off.
     *
     * spec: brief/skills-mcp.md#учёт-использования-журнал-правок-и-обновление-скиллов — /skill <name> remove
     */
    public function remove(Member $sender, ?Project $project, string $name, Cancellation $cancellation): ?string {
        $skill = $this->catalog($sender, $project, $cancellation)[$name] ?? null;
        if ($skill === null) {
            return sprintf(t('service.skill_commands.skilla_net_skills_spisok'), $name);
        }
        if (self::onMachine($skill)) {
            return sprintf(t('skill.library.on_machine'), $name);
        }
        if (!$this->changeable($sender, $project, $skill)) {
            return sprintf(t('skill.library.not_yours'), $name);
        }
        $limits = $skill['owner'] === null ? null : ($this->limitsOf)($skill['owner']);
        if ($skill['dir'] === null || $skill['owner'] === null || $limits === null || $this->sandbox === null) {
            return sprintf(t('skill.library.builtin_off_only'), $name);
        }
        $outcome = $this->sandbox->exec($skill['owner'], $limits, 'skill-remove-' . $skill['owner'], sprintf("mkdir -p .mercurius/removed && rm -rf -- '.mercurius/removed/%1\$s' && mv -- '%2\$s' '.mercurius/removed/%1\$s'", basename(str_replace("'", '', $skill['dir'])), str_replace("'", '', $skill['dir'])), '.', 30, $cancellation);
        if ($outcome->exitCode !== 0) {
            return trim($outcome->stderr);
        }
        $this->changed($project?->id);
        return null;
    }

    /** @var (Closure(Project, Member): ?string)|null the level a member was given in a project; null — nobody but its owner */
    private ?Closure $given = null;

    /**
     * spec: brief/members.md#доступ-к-проектам-и-передача — the skills of a project are open to its members
     *
     * @param Closure(Project, Member): ?string $given
     */
    public function useMembers(Closure $given): void {
        $this->given = $given;
    }

    private function levelOf(Project $project, Member $sender): ?\OpenCCK\Domain\Project\ProjectLevel {
        return $project->levelOf($sender, $this->given === null ? null : ($this->given)($project, $sender));
    }

    /** The folder of a project's skills, in the sandbox of the project's owner. */
    public static function projectDir(Project $project): string {
        return 'projects/' . $project->id . '/' . self::MINE;
    }

    /**
     * The folders a conversation reads, the nearest first. In a project: the project's, then the personal ones of the
     * project's owner — the skills of whoever writes are not given there. Elsewhere: the member's own.
     *
     * spec: brief/skills-mcp.md#скиллы-в-проекте — project → owner of the project → built-in
     * ref: references/hermes-agent/agent/skill_utils.py@e96221fa:L400-L423 (get_skill_search_roots) — roots by priority,
     *      the nearer first; here the second root of a project is its owner's folder, not the writer's
     *
     * @return list<array{dir: string, owner: int, label: string}>
     */
    public function places(Member $sender, ?Project $project): array {
        if (!$sender->role->may(Permission::Skills)) {
            return [];
        }
        // spec: brief/skills-mcp.md#скиллы--файлы-встроенные-участника-и-проекта — the global skills of the owners are
        //       everywhere, below the nearer places
        $global = ['dir' => self::MINE, 'owner' => self::AGENT_OWNERS, 'label' => t('skill.library.global')];
        if ($project !== null && $this->levelOf($project, $sender) !== null) {
            $folderHolder = $project->ownerId ?? ($this->ownerId)();
            if ($folderHolder !== null) {
                return [
                    ['dir' => self::projectDir($project), 'owner' => $folderHolder, 'label' => sprintf(t('skill.library.project'), $project->name)],
                    ['dir' => self::MINE, 'owner' => $folderHolder, 'label' => $folderHolder === $sender->id ? t('skill.library.mine') : t('skill.library.project_owner')],
                    $global,
                ];
            }
        }
        return [['dir' => self::MINE, 'owner' => $sender->id, 'label' => t('skill.library.mine')], $global];
    }

    /**
     * Whether a member may change a skill of the catalog: a project's — with the write level; a personal one —
     * only its holder. Members of a project read their owner's skills but do not change them.
     *
     * spec: brief/skills-mcp.md#скиллы-в-проекте
     *
     * @param CatalogSkill $skill
     */
    private function changeable(Member $sender, ?Project $project, array $skill): bool {
        if (self::onMachine($skill)) {
            // spec: brief/skills-mcp.md#места-и-порядок — pin and off of a skill of a machine are its holder's
            return ($skill['holder'] ?? null) === $sender->id;
        }
        if ($skill['dir'] === null || $skill['owner'] === null) {
            return true;
        }
        if (str_starts_with($skill['dir'], 'projects/')) {
            return $project !== null && $this->levelOf($project, $sender)?->atLeast(\OpenCCK\Domain\Project\ProjectLevel::Write) === true;
        }
        if ($skill['owner'] === self::AGENT_OWNERS) {
            return $sender->isAgentOwner();
        }
        return $skill['owner'] === $sender->id;
    }

    /** a skill archive given to a member at most this big */
    public const EXPORT_BYTES = 20_000_000;

    /**
     * Packs a skill of this conversation into an archive in the member's own sandbox: `exports/skill-<name>.tgz`.
     * A member of a project takes so a skill of the project or of its owner; the agent sends the file with send_file.
     *
     * spec: brief/skills-mcp.md#скиллы-в-проекте — a member may take a skill of the project's owner as an archive
     *
     * @throws \RuntimeException why there is no archive
     */
    public function export(Member $sender, ?Project $project, string $name, Cancellation $cancellation): string {
        $skill = $this->catalog($sender, $project, $cancellation)[$name] ?? null;
        if ($skill === null) {
            throw new \RuntimeException(sprintf(t('service.skill_commands.skilla_net_skills_spisok'), $name));
        }
        if (self::onMachine($skill)) {
            throw new \RuntimeException(sprintf(t('skill.library.on_machine'), $name));
        }
        $mine = ($this->limitsOf)($sender->id);
        if ($this->sandbox === null || $mine === null) {
            throw new \RuntimeException(t('skill.library.no_sandbox'));
        }
        if ($skill['dir'] === null || $skill['owner'] === null) {
            throw new \RuntimeException(sprintf(t('skill.library.builtin_export'), $name));
        }
        $limits = ($this->limitsOf)($skill['owner']);
        if ($limits === null) {
            throw new \RuntimeException(t('skill.library.no_sandbox'));
        }
        // the name comes from the catalog (folder names that passed the check); quotes are dropped all the same
        $safe = str_replace("'", '', $name);
        $archive = '.mercurius/skill-export-' . $safe . '.tgz';
        $packed = $this->sandbox->exec($skill['owner'], $limits, 'skill-export-' . $skill['owner'], sprintf(
            "mkdir -p .mercurius && tar -czf '%s' -C '%s' '%s' && echo packed",
            $archive,
            str_replace("'", '', dirname($skill['dir'])),
            str_replace("'", '', basename($skill['dir'])),
        ), '.', 120, $cancellation);
        if (trim($packed->stdout) !== 'packed') {
            throw new \RuntimeException(sprintf(t('skill.library.export_failed'), mb_substr(trim($packed->stderr), 0, 200)));
        }
        try {
            $bytes = $this->sandbox->fetch($skill['owner'], $limits, $archive, self::EXPORT_BYTES + 1, $cancellation);
        } finally {
            $this->sandbox->exec($skill['owner'], $limits, 'skill-export-clean-' . $skill['owner'], sprintf("rm -f '%s'", $archive), '.', 30, $cancellation);
        }
        if (strlen($bytes) > self::EXPORT_BYTES) {
            throw new \RuntimeException(sprintf(t('skill.library.export_too_big'), intdiv(self::EXPORT_BYTES, 1_000_000)));
        }
        $path = 'exports/skill-' . $safe . '.tgz';
        $this->sandbox->put($sender->id, $mine, $path, $bytes, $cancellation);
        return $path;
    }

    /**
     * Every skill the conversation can use, the nearest place winning.
     *
     * @return array<string, CatalogSkill>
     */
    public function catalog(Member $sender, ?Project $project, ?Cancellation $cancellation = null, bool $withMachines = true): array {
        $found = [];
        foreach ($this->builtin as $name => $bundle) {
            $found[$name] = ['description' => $bundle->description, 'where' => t('skill.library.builtin'), 'dir' => null, 'owner' => null];
        }
        $places = $this->places($sender, $project);
        // spec: brief/skills-mcp.md#места-и-порядок — the project on a machine → the project → the machine → the member
        //       (in a project — its owner) → the global ones → the built-in ones
        $machines = $withMachines && $places !== [] ? $this->machineEntries($sender, $project) : ['work' => [], 'project' => []];
        foreach (array_reverse($places) as $place) {
            foreach ($this->read($place['owner'], $place['dir'], $cancellation ?? new NullCancellation()) as $name => $description) {
                self::put($found, $name, ['description' => $description, 'where' => $place['label'], 'dir' => $place['dir'] . '/' . $name, 'owner' => $place['owner']]);
            }
            if ($place['dir'] === self::MINE && $place['owner'] !== self::AGENT_OWNERS) {
                $this->addMachine($found, $machines['work'], $sender);
            } elseif (str_starts_with($place['dir'], 'projects/')) {
                $this->addMachine($found, $machines['project'], $sender);
            }
        }
        ksort($found);
        return $found;
    }

    /**
     * Puts a skill into the catalog over one of a farther place, which it names in `shadows`: the list says what a
     * nearer place hides.
     *
     * spec: brief/client-app.md#задания-и-службы-в-приложении — откуда скилл; затенённый помечен
     *
     * @param array<string, CatalogSkill> $found
     * @param CatalogSkill $skill
     */
    private static function put(array &$found, string $name, array $skill): void {
        $before = $found[$name] ?? null;
        if ($before !== null) {
            $skill['shadows'] = [...($before['shadows'] ?? []), $before['where']];
        }
        $found[$name] = $skill;
    }

    /**
     * The skills of the machines a member reaches here that are not given to a run now — in quarantine, not read, or
     * of a client without the switch of the skills (state `update`) — with why, for /skills and the client app.
     *
     * spec: brief/skills-mcp.md#согласие-и-проверка
     *
     * @return list<array{name: string, where: string, state: string}>
     */
    public function machineWaiting(Member $sender, ?Project $project): array {
        $list = $this->machineList;
        if ($this->machinesOf === null || $list === null || !$sender->role->may(Permission::Skills)) {
            return [];
        }
        $writes = $project === null || $this->levelOf($project, $sender)?->atLeast(\OpenCCK\Domain\Project\ProjectLevel::Write) === true;
        $out = [];
        foreach (($this->machinesOf)($sender, $project) as $machine) {
            if (!$writes && $machine->memberId !== $sender->id) {
                continue;
            }
            $folders = \OpenCCK\App\Machine\MachineSkills::folders($machine);
            $here = [\OpenCCK\App\Machine\MachineSkills::WORK, ...($project === null ? [] : [\OpenCCK\App\Machine\MachineSkills::projectFolder($project->id)])];
            // spec: brief/skills-mcp.md#согласие-и-проверка — a client without the switch gives nothing
            $shares = \OpenCCK\App\Machine\MachineSkills::shares($machine);
            foreach ($list->of($machine->id) as $row) {
                if (!isset($folders[$row['folder']]) || !in_array($row['folder'], $here, true)) {
                    continue;
                }
                $state = $row['state'] !== \OpenCCK\App\Machine\MachineSkills::OK ? $row['state'] : ($shares ? null : 'update');
                if ($state === null) {
                    continue;
                }
                $out[] = [
                    'name' => $row['name'],
                    'where' => sprintf(t($row['folder'] === \OpenCCK\App\Machine\MachineSkills::WORK ? 'skill.library.machine' : 'skill.library.machine_project'), $machine->name),
                    'state' => $state,
                ];
            }
        }
        return $out;
    }

    /**
     * The skills of machines this conversation can open, by machine: the name skill_view takes and the description.
     * The full catalog is made only when a machine has skills, so the order and the shadowing are the catalog's own.
     *
     * spec: brief/skills-mcp.md#раскрытие-по-проводу — the skills of a machine come with the note of a run
     *
     * @return array<int, list<array{name: string, description: string}>>
     */
    public function machineSkills(Member $sender, ?Project $project): array {
        if (!$sender->role->may(Permission::Skills) || $this->machinesOf === null) {
            return [];
        }
        $entries = $this->machineEntries($sender, $project);
        if ($entries['work'] === [] && $entries['project'] === []) {
            return [];
        }
        $out = [];
        $catalog = $this->catalog($sender, $project);
        $stats = $this->stats($sender, $project, $catalog);
        foreach ($catalog as $name => $skill) {
            // a skill its holder turned off is not named to a run
            if (isset($skill['machine']) && !($stats[$name]['off'] ?? false)) {
                $out[$skill['machine']][] = ['name' => $name, 'description' => $skill['description']];
            }
        }
        return $out;
    }

    /**
     * spec: brief/skills-mcp.md#места-и-порядок — a skill of a machine is not in the folders of the sandbox
     *
     * @param CatalogSkill $skill
     */
    private static function onMachine(array $skill): bool {
        return isset($skill['machine']);
    }

    /**
     * The key of the place of a skill for its use: built in, the owner and the folder of the skills, or the machine and
     * the kind of its folder (never its path).
     *
     * @param CatalogSkill $skill
     */
    private static function placeOf(array $skill): string {
        if (isset($skill['machine'])) {
            return 'machine:' . $skill['machine'] . ':' . ($skill['folder'] ?? '');
        }
        return self::place($skill['owner'], $skill['dir']);
    }

    private ?\OpenCCK\Domain\Repository\MachineSkillRepository $machineList = null;
    private ?\OpenCCK\App\Machine\MachineSkills $machineReader = null;
    /** @var (Closure(Member, ?Project): list<\OpenCCK\Domain\Machine\Machine>)|null */
    private ?Closure $machinesOf = null;
    /** @var array<int, \OpenCCK\Domain\Machine\Machine> the machines of the last catalog: their skills are read from them */
    private array $machinesSeen = [];

    /**
     * spec: brief/skills-mcp.md#места-и-порядок — the skills of machines join the catalog
     *
     * @param Closure(Member, ?Project): list<\OpenCCK\Domain\Machine\Machine> $machinesOf the machines of a context that are
     *        active and on the line
     */
    public function useMachines(\OpenCCK\Domain\Repository\MachineSkillRepository $list, \OpenCCK\App\Machine\MachineSkills $reader, Closure $machinesOf): void {
        $this->machineList = $list;
        $this->machineReader = $reader;
        $this->machinesOf = $machinesOf;
    }

    /**
     * The skills of the machines a member reaches here: of the working folders, and of the folders of this project on
     * the machines. A machine of a project gives its skills to members with the write level, as the machine itself.
     *
     * spec: brief/skills-mcp.md#места-и-порядок
     *
     * @return array{work: list<array{machine: \OpenCCK\Domain\Machine\Machine, folder: string, path: string, name: string, description: string}>, project: list<array{machine: \OpenCCK\Domain\Machine\Machine, folder: string, path: string, name: string, description: string}>}
     */
    private function machineEntries(Member $sender, ?Project $project): array {
        $out = ['work' => [], 'project' => []];
        $list = $this->machineList;
        if ($this->machinesOf === null || $list === null) {
            return $out;
        }
        // spec: brief/skills-mcp.md#места-и-порядок — an entrance of the network or MCP gets only the skills of its own machines
        $writes = $sender->type === \OpenCCK\Domain\Entity\MemberType::Human
            && ($project === null || $this->levelOf($project, $sender)?->atLeast(\OpenCCK\Domain\Project\ProjectLevel::Write) === true);
        foreach (($this->machinesOf)($sender, $project) as $machine) {
            if (!$writes && $machine->memberId !== $sender->id) {
                continue;
            }
            // spec: brief/skills-mcp.md#согласие-и-проверка — the switch of the client is the consent; a client without it
            //       gives nothing
            if (!\OpenCCK\App\Machine\MachineSkills::shares($machine)) {
                continue;
            }
            $this->machinesSeen[$machine->id] = $machine;
            $folders = \OpenCCK\App\Machine\MachineSkills::folders($machine);
            $projectFolder = $project === null ? null : \OpenCCK\App\Machine\MachineSkills::projectFolder($project->id);
            foreach ($list->of($machine->id) as $row) {
                if ($row['state'] !== \OpenCCK\App\Machine\MachineSkills::OK || !isset($folders[$row['folder']])) {
                    continue;
                }
                $kind = match ($row['folder']) {
                    \OpenCCK\App\Machine\MachineSkills::WORK => 'work',
                    $projectFolder => 'project',
                    default => null,
                };
                if ($kind !== null) {
                    $out[$kind][] = ['machine' => $machine, 'folder' => $row['folder'], 'path' => $folders[$row['folder']], 'name' => $row['name'], 'description' => $row['description']];
                }
            }
        }
        return $out;
    }

    /**
     * Puts the skills of machines of one level into the catalog. A skill of the member's own machine takes the place
     * of a nearer-lying name; a skill of another member's machine, a built-in name and one name on two machines are
     * given under the name with the machine (`<name>@m<number>`) and shadow nothing.
     *
     * spec: brief/skills-mcp.md#места-и-порядок
     * ref: docs/claude-code-skills.md:L205-L237 (fetched 2026-12-21) — the skill of an added folder runs under a name
     *      with a prefix instead of replacing the project's one
     * ref: references/hermes-agent/agent/skill_utils.py@e96221fa:L452-L463 (pick_skill_candidate) — two different
     *      skills of one name in one tier are not chosen between
     *
     * @param array<string, CatalogSkill> $found
     * @param list<array{machine: \OpenCCK\Domain\Machine\Machine, folder: string, path: string, name: string, description: string}> $entries
     */
    private function addMachine(array &$found, array $entries, Member $sender): void {
        $byName = [];
        foreach ($entries as $e) {
            $byName[$e['name']][] = $e;
        }
        foreach ($byName as $name => $group) {
            foreach ($group as $e) {
                $machine = $e['machine'];
                $own = $machine->memberId === $sender->id;
                $plain = count($group) === 1 && $own && !isset($this->builtin[$name]);
                $key = $plain ? $name : $name . '@m' . $machine->id;
                self::put($found, $key, [
                    'description' => $e['description'],
                    'where' => sprintf(t($e['folder'] === \OpenCCK\App\Machine\MachineSkills::WORK ? 'skill.library.machine' : 'skill.library.machine_project'), $machine->name),
                    'dir' => null,
                    'owner' => null,
                    'machine' => $machine->id,
                    'folder' => $e['folder'],
                    'path' => $e['path'],
                    'skill' => $name,
                    'holder' => $machine->memberId,
                ]);
            }
        }
    }

    /** The index for the system prompt; empty when there are no skills. */
    public function index(Member $sender, ?Project $project): string {
        if (!$sender->role->may(Permission::Skills)) {
            return '';
        }
        // spec: brief/skills-mcp.md#раскрытие-по-проводу — the skills of machines come with the note of a run, not in the prompt
        $catalog = $this->catalog($sender, $project, null, false);
        if ($catalog === []) {
            return '';
        }
        $stats = $this->stats($sender, $project, $catalog);
        $shown = [];
        foreach ($catalog as $name => $skill) {
            if (!($stats[$name]['off'] ?? false)) {
                $shown[$name] = $skill;
            }
        }
        if ($shown === []) {
            return '';
        }
        $bare = self::overBudget($shown, $stats);
        $lines = [];
        foreach ($shown as $name => $skill) {
            $lines[] = isset($bare[$name]) ? sprintf('- %s [%s]', $name, $skill['where']) : sprintf('- %s: %s [%s]', $name, $skill['description'], $skill['where']);
        }
        return t('skill.library.index') . "\n" . implode("\n", $lines);
    }

    /** the characters of the index of skills in the prompt; over them the least opened skills lose their descriptions */
    public const INDEX_BUDGET = 8000;

    /**
     * The skills that are named without their description so the index fits INDEX_BUDGET: the least opened first,
     * the pinned ones last; every name stays.
     *
     * spec: brief/skills-mcp.md#постепенное-раскрытие-у-всех-скиллов
     * ref: docs/claude-code-skills.md:L1086-L1094 (fetched 2026-12-21) — the listing keeps every name and drops the
     *      descriptions of the skills invoked least
     *
     * @param array<string, CatalogSkill> $shown
     * @param array<string, array{views: int, last: ?int, created: int, pinned: bool, off: bool}> $stats
     * @return array<string, true>
     */
    private static function overBudget(array $shown, array $stats): array {
        $size = 0;
        foreach ($shown as $name => $skill) {
            $size += mb_strlen(sprintf('- %s: %s [%s]', $name, $skill['description'], $skill['where'])) + 1;
        }
        if ($size <= self::INDEX_BUDGET) {
            return [];
        }
        $order = array_keys($shown);
        usort($order, static function (string $a, string $b) use ($stats): int {
            $x = $stats[$a] ?? null;
            $y = $stats[$b] ?? null;
            return [(int) ($x['pinned'] ?? false), $x['last'] ?? 0, $x['views'] ?? 0, $a] <=> [(int) ($y['pinned'] ?? false), $y['last'] ?? 0, $y['views'] ?? 0, $b];
        });
        $bare = [];
        foreach ($order as $name) {
            if ($size <= self::INDEX_BUDGET) {
                break;
            }
            $size -= mb_strlen($shown[$name]['description']) + 2;
            $bare[$name] = true;
        }
        return $bare;
    }

    /**
     * The text of a skill, or one of its files; null when the conversation has no such skill or file. With it — where
     * the skill lies: the sandbox folder (owner) and the path in it (dir); null for a built-in one. `header` — the fields
     * of SKILL.md beside the name and the description; `binary` — the size of a file that is not text.
     *
     * @param bool $counts whether it is an opening of the skill by the agent: a look of a person is not counted
     * @return array{text: string, files: list<string>, header?: string, binary?: int, dir: ?string, owner: ?int, machine: array{id: int, name: string, folder: string, skill: string}|null}|null
     */
    public function view(Member $sender, ?Project $project, string $name, ?string $file, Cancellation $cancellation, bool $counts = true): ?array {
        $catalog = $this->catalog($sender, $project, $cancellation);
        $skill = $catalog[$name] ?? null;
        if ($skill === null) {
            return null;
        }
        if (isset($skill['machine']) && ($this->stats($sender, $project, [$name => $skill])[$name]['off'] ?? false)) {
            // spec: brief/skills-mcp.md#места-и-порядок — a skill of a machine its holder turned off does not open
            return null;
        }
        $shown = $this->show($skill, $name, $file, $cancellation, $sender->id);
        if ($shown === null) {
            return null;
        }
        if ($file === null && $counts) {
            // ref: references/hermes-agent/tools/skill_usage.py@e96221fa:L1-L6 — a counter bump is best effort
            try {
                $this->usage?->touch(self::placeOf($skill), $skill['skill'] ?? $name);
            } catch (Throwable) {
            }
        }
        $machine = isset($skill['machine']) ? ($this->machinesSeen[$skill['machine']] ?? null) : null;
        return $shown + ['dir' => $skill['dir'], 'owner' => $skill['owner'], 'machine' => $machine === null ? null : ['id' => $machine->id, 'name' => $machine->name, 'folder' => $skill['folder'] ?? '', 'skill' => $skill['skill'] ?? $name]];
    }

    /**
     * @param CatalogSkill $skill
     * @return array{text: string, files: list<string>, header?: string, binary?: int}|null
     */
    private function show(array $skill, string $name, ?string $file, Cancellation $cancellation, ?int $viewer = null): ?array {
        if (self::onMachine($skill)) {
            return $this->showMachine($skill, $file, $cancellation, $viewer);
        }
        if ($skill['dir'] === null || $skill['owner'] === null) {
            $bundle = $this->builtin[$name];
            if ($file !== null) {
                return isset($bundle->files[$file]) ? ['text' => $bundle->files[$file], 'files' => []]
                    : (isset($bundle->assets[$file]) ? ['text' => '', 'files' => [], 'binary' => strlen($bundle->assets[$file])] : null);
            }
            return ['text' => $bundle->body, 'files' => array_map(strval(...), array_keys($bundle->all())), 'header' => ImportedSkill::head($bundle->skillMd())['header']];
        }
        $limits = ($this->limitsOf)($skill['owner']);
        if ($this->sandbox === null || $limits === null) {
            return null;
        }
        try {
            if ($file !== null) {
                // spec: brief/skills-mcp.md#скиллы--файлы-встроенные-участника-и-проекта — each file of a folder skill passes the check when read
                // only a file the folder itself holds: the read is by the rights of the holder of the skill, and a path with
                // `..` or a link planted in a skill of a project would lead to their other files
                $size = null;
                foreach (self::ships($file) ? $this->sandbox->list($skill['owner'], $limits, $skill['dir'], \OpenCCK\Sandbox\Files::DEPTH_MAX, $cancellation) : [] as $entry) {
                    if ($entry['path'] === $file && $entry['type'] === 'file') {
                        $size = $entry['size'];
                    }
                }
                if ($size === null) {
                    return null;
                }
                if ($size > ImportedSkill::READ_BYTES) {
                    return ['text' => '', 'files' => [], 'binary' => $size];
                }
                $text = $this->sandbox->fetch($skill['owner'], $limits, $skill['dir'] . '/' . $file, ImportedSkill::READ_BYTES, $cancellation);
                if (ImportedSkill::binary($text)) {
                    return ['text' => '', 'files' => [], 'binary' => strlen($text)];
                }
                if (SkillGuard::blocks(SkillGuard::scan(ImportedSkill::fromFiles(['SKILL.md' => "---\nname: x\n---\n", $file => $text], 'folder', '')))) {
                    $this->logger->warning('A file of a folder skill is refused by the check', ['dir' => $skill['dir'], 'file' => $file]);
                    return null;
                }
                return ['text' => $text, 'files' => []];
            }
            $raw = $this->sandbox->fetch($skill['owner'], $limits, $skill['dir'] . '/SKILL.md', ImportedSkill::READ_BYTES, $cancellation);
            // ref: references/hermes-agent/agent/skill_utils.py@e96221fa:L511-L515 — skills of a folder are a way to
            //      inject instructions; hermes loads project ones only from trusted roots, here every folder skill is
            //      checked like an imported one when it is read, and a dangerous one is not given
            if (SkillGuard::blocks(SkillGuard::scan(ImportedSkill::fromFiles(['SKILL.md' => $raw], 'folder', '')))) {
                $this->logger->warning('A folder skill is refused by the check', ['dir' => $skill['dir']]);
                return null;
            }
            $head = ImportedSkill::head($raw);
            $files = [];
            foreach ($this->sandbox->list($skill['owner'], $limits, $skill['dir'], \OpenCCK\Sandbox\Files::DEPTH_MAX, $cancellation) as $entry) {
                $path = $entry['path'];
                if ($entry['type'] === 'file' && $path !== 'SKILL.md' && $path !== '' && self::ships($path)) {
                    $files[] = $path;
                }
            }
            sort($files);
            return ['text' => $head['body'], 'files' => $files, 'header' => $head['header']];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The text or a file of a skill of a machine, read from the machine now and checked as it is read; null — the
     * machine is gone, the file is not there, or the check refuses it.
     *
     * spec: brief/skills-mcp.md#раскрытие-по-проводу — the bytes given to the model are the bytes checked
     *
     * @param CatalogSkill $skill
     * @return array{text: string, files: list<string>, header?: string, binary?: int}|null
     */
    private function showMachine(array $skill, ?string $file, Cancellation $cancellation, ?int $viewer): ?array {
        $machine = $this->machinesSeen[$skill['machine'] ?? 0] ?? null;
        $reader = $this->machineReader;
        $name = $skill['skill'] ?? '';
        $folder = $skill['path'] ?? '';
        if ($machine === null || $reader === null || $name === '' || $folder === '') {
            return null;
        }
        try {
            if ($file !== null) {
                if (preg_match('~^(?!\\.)[A-Za-z0-9_-][A-Za-z0-9._-]*(/(?!\\.)[A-Za-z0-9_-][A-Za-z0-9._-]*){0,5}$~', $file) !== 1) {
                    return null;
                }
                $text = $reader->fetch($machine, \OpenCCK\App\Machine\MachineSkills::path($machine, $folder, $name, $file), $cancellation);
                if (ImportedSkill::binary($text)) {
                    return ['text' => '', 'files' => [], 'binary' => strlen($text)];
                }
                if (SkillGuard::blocks(SkillGuard::scan(ImportedSkill::fromFiles(['SKILL.md' => "---\nname: x\n---\n", $file => $text], 'machine', '')))) {
                    $this->logger->warning('A file of a skill of a machine is refused by the check', ['machine' => $machine->id]);
                    return null;
                }
                return ['text' => $text, 'files' => []];
            }
            $raw = $reader->fetch($machine, \OpenCCK\App\Machine\MachineSkills::path($machine, $folder, $name), $cancellation);
            $verdict = \OpenCCK\App\Machine\MachineSkills::check($name, $raw);
            if ($verdict === null || $verdict['state'] !== \OpenCCK\App\Machine\MachineSkills::OK) {
                $this->logger->warning('A skill of a machine is refused by the check', ['machine' => $machine->id]);
                return null;
            }
            if (($skill['holder'] ?? null) !== $viewer) {
                // spec: brief/skills-mcp.md#согласие-и-проверка — the text of another member's computer read into a run
                $this->logger->info('A skill of another member\'s machine was opened', ['machine' => $machine->id, 'sha256' => hash('sha256', $raw), 'by' => $viewer]);
            }
            $head = ImportedSkill::head($raw);
            return ['text' => $head['body'], 'files' => $reader->files($machine, $folder, $name, $cancellation), 'header' => $head['header']];
        } catch (\OpenCCK\App\Machine\MachineFailure) {
            return null;
        }
    }

    /**
     * Why target() gave no place, for the model: no project here, the project is here but the member may not write
     * in it, no global area for them, or no sandbox. Each says what to do instead.
     *
     * spec: brief/skills-mcp.md#скиллы--файлы-встроенные-участника-и-проекта
     */
    public function refusal(Member $sender, ?Project $project, string $where): string {
        return match (true) {
            $where === 'global' => t('tool.skill_save.no_global'),
            $where === 'project' && $project === null => t('tool.skill_save.no_project'),
            $where === 'project' && $this->levelOf($project, $sender)?->atLeast(\OpenCCK\Domain\Project\ProjectLevel::Write) !== true
                => sprintf(t('tool.skill_save.no_project_write'), $project->name, $sender->displayName ?? (string) $sender->id),
            default => t('tool.sandbox.pesochnitsa_nedostupna_dlya_uchastnika'),
        };
    }

    /**
     * Where a skill is written: `mine` — the member's folder; `project` — the active project's, only for the
     * project's owner. Null when there is no such place for them.
     *
     * @return array{owner: int, dir: string, limits: SandboxLimits}|null
     */
    public function target(Member $sender, ?Project $project, string $where): ?array {
        if ($this->sandbox === null || !$sender->role->may(Permission::Skills)) {
            return null;
        }
        $folderHolder = $sender->id;
        $dir = self::MINE;
        if ($where === 'global') {
            // spec: brief/skills-mcp.md#скиллы--файлы-встроенные-участника-и-проекта — the global skills are written by the owners
            if (!$sender->isAgentOwner()) {
                return null;
            }
            $folderHolder = self::AGENT_OWNERS;
        } elseif ($where === 'project') {
            // spec: brief/members.md#доступ-к-проектам-и-передача — a member with the write level writes the skills of the
            //       project; they lie in the sandbox of the project's owner
            $holder = $project === null ? null : ($project->ownerId ?? ($this->ownerId)());
            if ($project === null || $holder === null || $this->levelOf($project, $sender)?->atLeast(\OpenCCK\Domain\Project\ProjectLevel::Write) !== true) {
                return null;
            }
            $folderHolder = $holder;
            $dir = self::projectDir($project);
        }
        $limits = ($this->limitsOf)($folderHolder);
        return $limits === null ? null : ['owner' => $folderHolder, 'dir' => $dir, 'limits' => $limits];
    }

    /**
     * Writes a skill into a folder as a directory: SKILL.md (frontmatter and text) and its files. What was in that
     * directory under the same paths is replaced; the snapshots of the working folder keep the earlier text.
     *
     * @param array{owner: int, dir: string, limits: SandboxLimits} $target
     * @param string $source who edits: skill_save, skill_import, /skill import — for the journal
     * @param string|null $from the address a skill was imported by: kept with its revision in SKILL.md for /skill update
     */
    public function write(ImportedSkill $bundle, array $target, Cancellation $cancellation, string $source = '', ?string $from = null): string {
        if ($this->sandbox === null) {
            throw new \RuntimeException('no sandbox');
        }
        $root = $target['dir'] . '/' . $bundle->name;
        $before = $this->edits === null ? null : $this->folder($target['owner'], $target['limits'], $root, $cancellation);
        // spec: brief/skills-mcp.md#учёт-использования-журнал-правок-и-обновление-скиллов — an imported skill keeps where it came from and which revision it is
        $this->sandbox->write($target['owner'], $target['limits'], $root . '/SKILL.md', $bundle->skillMd($from ?? '', $bundle->revision), $cancellation);
        foreach ($bundle->files as $path => $text) {
            $this->sandbox->write($target['owner'], $target['limits'], $root . '/' . $path, $text, $cancellation);
        }
        foreach ($bundle->assets as $path => $bytes) {
            $this->sandbox->put($target['owner'], $target['limits'], $root . '/' . $path, $bytes, $cancellation);
        }
        $runnable = self::runnable($bundle, $root);
        if ($runnable !== '') {
            $this->sandbox->exec($target['owner'], $target['limits'], 'skill-write-' . $target['owner'], $runnable, '.', 30, $cancellation);
        }
        $this->edits?->record($target['owner'], $root, $bundle->name, $before, $source);
        // spec: brief/skills-mcp.md#учёт-использования-журнал-правок-и-обновление-скиллов — a skill has a row of its use from when it is made
        try {
            $this->usage?->created(self::place($target['owner'], $root), $bundle->name);
        } catch (Throwable) {
        }
        $this->changed(preg_match('~^projects/(\d+)/~', $target['dir'], $m) === 1 ? (int) $m[1] : null);
        return $root;
    }

    /**
     * Copies the built-in skills into the root of the sandbox for the owners to read: `.mercurius/builtin/<name>/`, read
     * only, with the print of their content in VERSION. The same print is not written again. The agent reads the
     * built-in skills from the code; a changed copy changes nothing — a skill is changed as a copy in a folder.
     *
     * spec: brief/skills-mcp.md#скиллы--файлы-встроенные-участника-и-проекта
     */
    public function publishBuiltins(Cancellation $cancellation): void {
        $limits = ($this->limitsOf)(self::AGENT_OWNERS);
        if ($this->sandbox === null || $limits === null || $this->builtin === []) {
            return;
        }
        $files = [];
        foreach ($this->builtin as $name => $bundle) {
            $files[$name . '/SKILL.md'] = $bundle->skillMd();
            foreach ($bundle->files as $path => $text) {
                $files[$name . '/' . $path] = $text;
            }
        }
        ksort($files);
        $version = substr(hash('sha256', serialize($files)), 0, 12);
        try {
            if (trim($this->sandbox->fetch(self::AGENT_OWNERS, $limits, self::BUILTIN_COPY . '/VERSION', 100, $cancellation)) === $version) {
                return;
            }
        } catch (\OpenCCK\App\Agent\Sandbox\SandboxFailure) {
            // no copy yet
        }
        $this->sandbox->exec(self::AGENT_OWNERS, $limits, 'skills-builtin', 'chmod -R u+w ' . self::BUILTIN_COPY . ' 2>/dev/null; rm -rf ' . self::BUILTIN_COPY, '.', 60, $cancellation);
        foreach ($files as $path => $text) {
            $this->sandbox->write(self::AGENT_OWNERS, $limits, self::BUILTIN_COPY . '/' . $path, $text, $cancellation);
        }
        $this->sandbox->write(self::AGENT_OWNERS, $limits, self::BUILTIN_COPY . '/VERSION', $version . "\n", $cancellation);
        $this->sandbox->exec(self::AGENT_OWNERS, $limits, 'skills-builtin', 'chmod -R a-w ' . self::BUILTIN_COPY, '.', 60, $cancellation);
        $this->logger->info('Built-in skills copied into the owners\' area', ['version' => $version]);
    }

    /**
     * Skills of one folder: its directories that hold a SKILL.md whose name agrees with the directory.
     *
     * @return array<string, string> name => description
     */
    private function read(int $folderHolder, string $dir, Cancellation $cancellation): array {
        $limits = ($this->limitsOf)($folderHolder);
        if ($this->sandbox === null || $limits === null) {
            return [];
        }
        try {
            $entries = $this->sandbox->list($folderHolder, $limits, $dir, 2, $cancellation);
        } catch (Throwable) {
            return []; // no folder yet
        }
        $found = [];
        foreach ($entries as $entry) {
            if ($entry['type'] !== 'file' || preg_match('~^([^/]+)/SKILL\.md$~', $entry['path'], $m) !== 1 || count($found) >= self::PER_PLACE) {
                continue;
            }
            $folder = strtolower($m[1]);
            try {
                $raw = $this->sandbox->fetch($folderHolder, $limits, $dir . '/' . $m[1] . '/SKILL.md', ImportedSkill::READ_BYTES, $cancellation);
                $head = ImportedSkill::head($raw);
            } catch (Throwable $e) {
                $this->logger->notice('A skill was not read', ['dir' => $dir . '/' . $m[1], 'error' => $e::class]);
                continue;
            }
            // spec: brief/skills-mcp.md#скиллы--файлы-встроенные-участника-и-проекта — the description goes into the prompt: a dangerous skill
            //       is not in the index at all
            try {
                $blocked = SkillGuard::blocks(SkillGuard::scan(ImportedSkill::fromFiles(['SKILL.md' => $raw], 'folder', '')));
            } catch (Throwable $e) {
                // a file that is not a skill (spoiled by a direct write) is left out: it must not fail every run of the place
                $this->logger->notice('A skill was not read', ['dir' => $dir . '/' . $m[1], 'error' => $e::class]);
                continue;
            }
            if ($blocked) {
                $this->logger->warning('A folder skill is left out of the index by the check', ['dir' => $dir . '/' . $m[1]]);
                continue;
            }
            $name = $head['name'] !== '' ? $head['name'] : $folder;
            if ($name !== $folder || preg_match(\OpenCCK\Domain\Skill\Skill::NAME_PATTERN, $name) !== 1) {
                continue; // a skill is found by its folder: the folder and the name must agree
            }
            $found[$name] = $head['description'];
        }
        return $found;
    }
}
