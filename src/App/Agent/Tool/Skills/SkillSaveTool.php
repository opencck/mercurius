<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Skills;

use Closure;
use InvalidArgumentException;
use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Agent\Tool\Sandbox\ChangesSandbox;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Skill\ImportedSkill;
use OpenCCK\App\Skill\SkillGuard;
use OpenCCK\App\Skill\SkillLibrary;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Project\Project;
use OpenCCK\Domain\Skill\Skill;

use function Mercurius\I18n\t;

/**
 * Writes a skill as a directory into a folder of the sandbox: `mine` — the member's skills (their private chat),
 * `project` — the active project's skills (its chats and forum topics), only for the project's owner. A skill with
 * the name of a built-in one is the member's or the project's own copy and wins over it. The text and the files
 * are checked like a skill from outside; the snapshots of the working folder keep the earlier versions.
 *
 * spec: brief/skills-mcp.md#скиллы--файлы-встроенные-участника-и-проекта — skills are files in the sandbox, built-in ones plus the member's and the project's
 * ref: references/hermes-agent/tools/skill_manager_tool.py@e96221fa:L1-L7 — the agent creates and edits its skills as
 *      SKILL.md directories; here in the folder of whoever the skill is for
 */
final class SkillSaveTool implements Tool, ChangesSandbox, \OpenCCK\App\Agent\Tool\GrantKeyed, \OpenCCK\App\Agent\Tool\PreparesCall, \OpenCCK\App\Agent\Tool\DecidedByMember, \OpenCCK\App\Agent\Tool\ReadsOutside {
    public const NAME = 'skill_save';
    public const FILES_MAX = 10;
    public const FILE_CHARS = 50_000;
    /** files of a draft folder: they are not in the arguments, so more of them than FILES_MAX */
    public const FOLDER_FILES_MAX = 200;

    /** @param Closure(int, ?string, \OpenCCK\Domain\Entity\Member): ?Project $projectOf the project of a conversation: one named, else the active one */
    public function __construct(
        private readonly SkillLibrary $library,
        private readonly Closure $projectOf,
    ) {}

    /** the places on a machine */
    private const ON_MACHINE = ['machine', 'machine_project'];
    /** the start of SKILL.md a card on a machine shows */
    private const CARD_TEXT = 1500;

    private ?\OpenCCK\App\Machine\MachineTarget $machineTarget = null;
    private ?\OpenCCK\App\Machine\MachineSkills $machineSkills = null;
    private ?\OpenCCK\Domain\Repository\MachineRepository $machines = null;
    private ?\OpenCCK\Domain\Repository\MemberRepository $members = null;

    /** spec: brief/skills-mcp.md#запись-скиллов-на-машину — a skill is written into the skills of a machine folder */
    public function useMachines(\OpenCCK\App\Machine\MachineTarget $target, \OpenCCK\App\Machine\MachineSkills $skills, \OpenCCK\Domain\Repository\MachineRepository $machines, \OpenCCK\Domain\Repository\MemberRepository $members): void {
        $this->machineTarget = $target;
        $this->machineSkills = $skills;
        $this->machines = $machines;
        $this->members = $members;
    }

    /** @param array<string, mixed> $args */
    private static function onMachine(array $args): bool {
        return in_array(Args::string($args, 'where'), self::ON_MACHINE, true);
    }

    /**
     * The machine and its folder fixed before the card: the card, the grant and the write are about the same place.
     *
     * spec: brief/skills-mcp.md#запись-скиллов-на-машину
     */
    public function prepare(array $args, \OpenCCK\Domain\Entity\Member $member, \OpenCCK\Domain\Agent\MemberPolicy $policy, \Amp\Cancellation $cancellation): array|string {
        if (!self::onMachine($args)) {
            return $args;
        }
        if ($this->machineTarget === null || $this->machines === null) {
            return t('tool.skill_save.no_machines');
        }
        $asked = trim(Args::string($args, 'machine') ?? '');
        if ($asked === '') {
            return sprintf(t('tool.skill_save.no_machine'), Args::string($args, 'where') ?? '');
        }
        $fixed = $this->machineTarget->fix($args, $asked, $member, $policy, $cancellation);
        if (is_string($fixed)) {
            return $fixed;
        }
        $machine = $this->machines->byId(Args::int($fixed, 'machine_id') ?? 0);
        $project = \OpenCCK\App\Machine\MachineRunContext::project($policy);
        $folder = Args::string($args, 'where') === 'machine' ? \OpenCCK\App\Machine\MachineSkills::WORK : ($project === null ? null : \OpenCCK\App\Machine\MachineSkills::projectFolder($project));
        $path = $machine === null || $folder === null ? null : (\OpenCCK\App\Machine\MachineSkills::folders($machine)[$folder] ?? null);
        if ($machine === null || $path === null) {
            return sprintf(t('tool.skill_save.no_machine_folder'), $asked, t(Args::string($args, 'where') === 'machine' ? 'tool.skill_view.machine_work' : 'tool.skill_view.machine_project'));
        }
        return ['machine_skill_folder' => $folder, 'machine_skill_path' => $path] + $fixed;
    }

    public function decider(array $args): ?\OpenCCK\Domain\Entity\Member {
        $holder = self::onMachine($args) ? Args::int($args, 'holder') : null;
        return $holder === null ? null : $this->members?->find($holder);
    }

    /** A skill written onto another member's machine is decided by them; the run is told what it wrote there. */
    public function readsOutside(array $args): bool {
        return self::onMachine($args) && Args::int($args, 'holder') !== Args::int($args, 'caller');
    }

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.skill_save.about'), [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
                'description' => ['type' => 'string', 'minLength' => 1, 'maxLength' => Skill::DESCRIPTION_MAX, 'description' => sprintf(t('tool.skill_save.description'), Skill::DESCRIPTION_MAX)],
                'body' => ['type' => 'string', 'minLength' => 1, 'maxLength' => Skill::BODY_MAX],
                'files' => ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'maxLength' => self::FILE_CHARS], 'description' => t('tool.skill_propose.files')],
                'where' => ['type' => 'string', 'enum' => ['mine', 'project', 'global', 'machine', 'machine_project'], 'description' => t('tool.skill_save.where')],
                'machine' => ['type' => 'string', 'maxLength' => 64, 'description' => t('tool.skill_save.machine')],
                'project' => ['type' => 'string', 'maxLength' => 100, 'description' => t('tool.skill.project')],
                'path' => ['type' => 'string', 'maxLength' => 4096, 'description' => t('tool.skill_save.path')],
            ],
            'required' => ['name'],
            'additionalProperties' => false,
        ]);
    }

    public function danger(array $args): DangerClass {
        // spec: brief/agent-loop.md#раскладка-каталогов — a change of the owners' area waits for an owner's card
        return Args::string($args, 'where') === 'global' || self::onMachine($args) ? DangerClass::Irreversible : DangerClass::Write;
    }

    /** A global skill is granted only as such: no grant of the tool, a job or a project reaches the owners' area. */
    public function grantKey(array $args): ?string {
        if (self::onMachine($args)) {
            // spec: brief/skills-mcp.md#запись-скиллов-на-машину — the skills of this machine, for good if its holder says so
            $place = \OpenCCK\App\Agent\GrantKeys::machinePlace(Args::int($args, 'machine_id') ?? 0, 'skills');
            // another member's machine: only this exact skill, never every later one
            return $this->readsOutside($args) ? \OpenCCK\App\Agent\GrantKeys::HELD_MACHINE . $place . ':' . hash('sha256', json_encode([Args::string($args, 'name'), Args::string($args, 'description'), Args::string($args, 'body'), $args['files'] ?? null, Args::string($args, 'path'), Args::string($args, 'machine_skill_path')], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) : $place;
        }
        return Args::string($args, 'where') === 'global' ? \OpenCCK\App\Agent\GrantKeys::AGENT_OWNERS_SCOPE . 'skill_save' : null;
    }

    public function describe(array $args): string {
        if (self::onMachine($args)) {
            // spec: brief/skills-mcp.md#запись-скиллов-на-машину — the card shows the text that lands in the place of instructions
            $text = Args::string($args, 'body') ?? sprintf(t('tool.skill_save.machine_card_draft'), Args::string($args, 'path') ?? '');
            $files = isset($args['files']) && is_array($args['files']) ? $args['files'] : [];
            $listed = [];
            /** @var mixed $content */
            foreach ($files as $file => $content) {
                $listed[] = sprintf('%s (%d)', (string) $file, is_string($content) ? mb_strlen($content) : 0);
            }
            $text = sprintf(t('tool.skill_save.machine_card_head'), Args::string($args, 'description') ?? '', $listed === [] ? '—' : implode(', ', $listed)) . "\n\n" . $text;
            return sprintf(
                t('tool.skill_save.machine_card'),
                Args::string($args, 'name') ?? '',
                Args::string($args, 'machine_name') ?? '',
                Args::int($args, 'machine_id') ?? 0,
                Args::string($args, 'fingerprint') ?? '',
                t(Args::string($args, 'machine_skill_folder') === \OpenCCK\App\Machine\MachineSkills::WORK ? 'tool.skill_view.machine_work' : 'tool.skill_view.machine_project'),
                mb_strlen($text) > self::CARD_TEXT ? mb_substr($text, 0, self::CARD_TEXT) . '…' : $text,
            );
        }
        return Args::string($args, 'where') === 'global'
            ? sprintf(t('tool.skill_save.global_card'), Args::string($args, 'name') ?? Args::string($args, 'url') ?? Args::string($args, 'path') ?? '')
            : 'skill_save';
    }

    public function untrusted(): bool {
        return false;
    }

    public function timeout(): int {
        return 60;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        // a project named without a place means the project: a skill does not silently land in the member's own folder
        $where = Args::string($args, 'where') ?? (trim(Args::string($args, 'project') ?? '') !== '' ? 'project' : 'mine');
        $project = ($this->projectOf)($context->conversationId, Args::string($args, 'project'), $context->member);
        $target = self::onMachine($args) ? ['owner' => 0, 'dir' => '', 'limits' => null] : $this->library->target($context->member, $project, $where);
        if ($target === null) {
            return ToolResult::error($this->library->refusal($context->member, $project, $where));
        }
        $name = strtolower(trim(Args::string($args, 'name') ?? ''));
        $path = trim(Args::string($args, 'path') ?? '');
        if ($path !== '') {
            $raw = $this->fromFolder($path, $name, $args, $context);
            return $raw instanceof ToolResult ? $raw : $this->save($raw, $target, $context, $args);
        }
        $description = trim(Args::string($args, 'description') ?? '');
        $body = trim(Args::string($args, 'body') ?? '');
        // spec: brief/skills-mcp.md#как-сделано-каталог-замок-и-проверка-скиллов — a body that is a whole SKILL.md: its
        //       header gives the description and is taken off, so the file does not get two headers
        if (preg_match('/\A---\R(.*?)\R---\R(.*)\z/s', $body, $m) === 1) {
            if ($description === '' && preg_match('/^description:[ \t]*(.+)$/m', $m[1], $d) === 1) {
                $description = trim($d[1], " \t\"'");
            }
            $body = trim($m[2]);
        }
        // spec: brief/skills-mcp.md#как-сделано-каталог-замок-и-проверка-скиллов — each refusal names what to fix: one
        //       answer for four causes sent a model renaming the skill when its description was missing
        $wrong = match (true) {
            preg_match(Skill::NAME_PATTERN, $name) !== 1 => sprintf(t('skill.bundle.bad_name'), trim(Args::string($args, 'name') ?? '')),
            $description === '' || str_contains($description, "\n") => t('tool.skill_save.no_description'),
            $body === '' => t('tool.skill_save.no_body'),
            default => null,
        };
        if ($wrong !== null) {
            return ToolResult::error($wrong);
        }
        $given = isset($args['files']) && is_array($args['files']) ? $args['files'] : [];
        // spec: brief/skills-mcp.md#как-сделано-каталог-замок-и-проверка-скиллов — every refusal names what to fix: the model does not guess by halves
        if (count($given) > self::FILES_MAX) {
            return ToolResult::error(sprintf(t('tool.skill_save.too_many'), count($given), self::FILES_MAX));
        }
        $raw = ['SKILL.md' => "---\nname: " . $name . "\ndescription: " . $description . "\n---\n\n" . $body];
        foreach ($given as $path => $text) {
            if (!is_string($path) || !is_string($text)) {
                return ToolResult::error(t('tool.skill_save.not_text'));
            }
            if (mb_strlen($text) > self::FILE_CHARS) {
                return ToolResult::error(sprintf(t('tool.skill_save.too_long'), $path, mb_strlen($text), self::FILE_CHARS));
            }
            $raw[$path] = $text;
        }
        return $this->save($raw, $target, $context, $args);
    }

    /**
     * @param array<string, string> $raw path inside the skill => text, SKILL.md with its header
     * @param array{owner: int, dir: string, limits: ?\OpenCCK\Domain\Agent\SandboxLimits} $target
     * @param array<string, mixed> $args
     */
    private function save(array $raw, array $target, ToolContext $context, array $args = []): ToolResult {
        try {
            $bundle = ImportedSkill::fromFiles($raw, 'agent', '');
        } catch (InvalidArgumentException $e) {
            return ToolResult::error($e->getMessage());
        }
        // what lands in a skill is read in later conversations: no secrets, no hidden text, no dangerous patterns
        foreach ([implode("\n", $bundle->header), $bundle->body, ...array_values($bundle->files)] as $text) {
            if (SecretMasker::mask($text) !== $text) {
                return ToolResult::error(self::secretLine($raw) ?? self::secretFile($raw) ?? sprintf(t('tool.skill_propose.files_bad'), self::FILES_MAX));
            }
        }
        $findings = SkillGuard::scan($bundle);
        if (SkillGuard::blocks($findings)) {
            return ToolResult::error(sprintf(t('skill.import.blocked'), $bundle->name, implode("\n", array_map(static fn(array $f): string => sprintf('%s %s:%d — %s', $f['severity'], $f['file'], $f['line'], $f['description']), $findings))));
        }
        if (self::onMachine($args)) {
            return $this->saveOnMachine($bundle, $args, $context);
        }
        $limits = $target['limits'];
        if ($limits === null) {
            return ToolResult::error(t('tool.sandbox.pesochnitsa_nedostupna_dlya_uchastnika'));
        }
        $dir = $this->library->write($bundle, ['owner' => $target['owner'], 'dir' => $target['dir'], 'limits' => $limits], $context->cancellation, 'skill_save');
        return ToolResult::ok(sprintf(t('tool.skill_save.done'), $bundle->name, $dir) . \OpenCCK\App\Skill\SkillLint::tail($bundle));
    }

    /**
     * Writes the checked skill onto the machine fixed before the card.
     *
     * spec: brief/skills-mcp.md#запись-скиллов-на-машину
     *
     * @param array<string, mixed> $args
     */
    private function saveOnMachine(ImportedSkill $bundle, array $args, ToolContext $context): ToolResult {
        $machine = $this->machines?->byId(Args::int($args, 'machine_id') ?? 0);
        $folder = Args::string($args, 'machine_skill_folder') ?? '';
        if ($machine === null || $this->machineSkills === null || $machine->status !== \OpenCCK\Domain\Machine\Machine::ACTIVE || $machine->memberId !== Args::int($args, 'holder')) {
            return ToolResult::error(sprintf(t('tool.machine_run.not_found'), Args::string($args, 'machine') ?? ''));
        }
        $path = \OpenCCK\App\Machine\MachineSkills::folders($machine)[$folder] ?? null;
        if ($path === null || $path !== Args::string($args, 'machine_skill_path')) {
            return ToolResult::error(sprintf(t('tool.skill_save.no_machine_folder'), $machine->name, t($folder === \OpenCCK\App\Machine\MachineSkills::WORK ? 'tool.skill_view.machine_work' : 'tool.skill_view.machine_project')));
        }
        try {
            $this->machineSkills->write($machine, $path, $bundle, $context->cancellation);
        } catch (\OpenCCK\App\Machine\MachineFailure $e) {
            return ToolResult::error(SecretMasker::mask($e->getMessage()));
        }
        return ToolResult::ok(sprintf(t('tool.skill_save.machine_done'), $bundle->name, $machine->name, $machine->id, t($folder === \OpenCCK\App\Machine\MachineSkills::WORK ? 'tool.skill_view.machine_work' : 'tool.skill_view.machine_project')) . \OpenCCK\App\Skill\SkillLint::tail($bundle));
    }

    /**
     * The files of a draft folder of the working folder: the skill as the agent wrote it with write_file, not sent again
     * in the arguments. A body or files in the call do not go with a folder; a description does.
     *
     * spec: brief/skills-mcp.md#скиллы--файлы-встроенные-участника-и-проекта — saving from a draft folder
     *
     * @param array<string, mixed> $args
     * @return array<string, string>|ToolResult the files, or the refusal
     */
    private function fromFolder(string $path, string $name, array $args, ToolContext $context): array|ToolResult {
        // the text of the skill has one source: the folder. A description may come along — models send it with every
        // call — and only heads a SKILL.md that has no header
        if (isset($args['body']) || isset($args['files'])) {
            return ToolResult::error(t('tool.skill_save.path_or_text'));
        }
        $limits = $context->policy?->sandbox;
        if ($limits === null) {
            return ToolResult::error(t('tool.sandbox.pesochnitsa_nedostupna_dlya_uchastnika'));
        }
        try {
            $files = $this->library->draft(\OpenCCK\App\Agent\Tool\Sandbox\SandboxTool::holderOf($context), $limits, $path, $context->cancellation);
        } catch (\RuntimeException $e) {
            return ToolResult::error($e->getMessage());
        }
        if ($files === null || !isset($files['SKILL.md'])) {
            return ToolResult::error(sprintf(t('tool.skill_save.no_draft'), $path));
        }
        if (count($files) > self::FOLDER_FILES_MAX) {
            return ToolResult::error(sprintf(t('tool.skill_save.too_many'), count($files), self::FOLDER_FILES_MAX));
        }
        foreach ($files as $file => $text) {
            if (!ImportedSkill::binary($text) && mb_strlen($text) > self::FILE_CHARS) {
                return ToolResult::error(sprintf(t('tool.skill_save.too_long'), $file, mb_strlen($text), self::FILE_CHARS));
            }
        }
        if (!str_starts_with(ltrim($files['SKILL.md']), '---')) {
            // a draft written as a bare text: the description of the call heads it; without one the header it lacks is
            // shown, not an empty name
            $description = trim(Args::string($args, 'description') ?? '');
            if ($description === '') {
                return ToolResult::error(sprintf(t('tool.skill_save.no_header'), $path, $name));
            }
            if (str_contains($description, "\n") || mb_strlen($description) > Skill::DESCRIPTION_MAX || preg_match(Skill::NAME_PATTERN, $name) !== 1) {
                return ToolResult::error(preg_match(Skill::NAME_PATTERN, $name) !== 1 ? sprintf(t('skill.bundle.bad_name'), $name) : t('tool.skill_save.no_description'));
            }
            $files['SKILL.md'] = "---\nname: " . $name . "\ndescription: " . $description . "\n---\n\n" . ltrim($files['SKILL.md']);
        }
        try {
            $named = ImportedSkill::fromFiles(['SKILL.md' => $files['SKILL.md']], 'agent', '')->name;
        } catch (InvalidArgumentException $e) {
            return ToolResult::error($e->getMessage());
        }
        if ($named !== $name) {
            return ToolResult::error(sprintf(t('tool.skill_save.path_name'), $named, $name));
        }
        return $files;
    }

    /**
     * The file whose whole text looks like a secret when no single line does (a key over several lines): the model is
     * pointed at that file, not at the limits of files.
     *
     * @param array<string, string> $files
     */
    private static function secretFile(array $files): ?string {
        foreach ($files as $path => $text) {
            if (!ImportedSkill::binary($text) && SecretMasker::mask($text) !== $text) {
                return sprintf(t('tool.skill_save.secret_file'), $path);
            }
        }
        return null;
    }

    /**
     * The first line that looks like a secret: its file, number and text with the value already masked, so the model
     * rewrites that line (a word after «паролем:» reads as a password) instead of guessing.
     *
     * @param array<string, string> $files
     */
    private static function secretLine(array $files): ?string {
        foreach ($files as $path => $text) {
            foreach (ImportedSkill::binary($text) ? [] : (preg_split('~\R~u', $text) ?: []) as $index => $line) {
                $masked = SecretMasker::mask($line);
                if ($masked !== $line) {
                    return sprintf(t('tool.skill_save.secret_line'), $path, $index + 1, mb_substr($masked, 0, 200));
                }
            }
        }
        return null;
    }
}
