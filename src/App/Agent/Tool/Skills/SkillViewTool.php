<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Skills;

use Closure;
use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Skill\SkillLibrary;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Project\Project;

use function Mercurius\I18n\t;

/**
 * Loads a skill of this conversation by name: built-in, the member's or the active project's (the nearest wins);
 * with file_path — one of its files.
 *
 * spec: brief/skills-mcp.md#скиллы--файлы-встроенные-участника-и-проекта — skills are loaded on demand, the index is in the prompt
 * ref: references/hermes-agent/tools/skills_tool.py@e96221fa:L634 (skill_view) — name plus file_path reads a file of
 *      the skill
 */
final class SkillViewTool implements Tool, \OpenCCK\App\Agent\Tool\ReadsOutside {
    public const NAME = 'skill_view';

    /** @param Closure(int, ?string, \OpenCCK\Domain\Entity\Member): ?Project $projectOf the project of a conversation: one named, else the active one */
    public function __construct(
        private readonly SkillLibrary $library,
        private readonly Closure $projectOf,
        /** @var (Closure(\OpenCCK\Domain\Entity\Member): list<Project>)|null the projects a member works with; null — a missing skill is not looked for elsewhere */
        private readonly ?Closure $projectsOf = null,
    ) {}

    /** files of a skill named after its text; more are counted */
    private const FILES_SHOWN = 50;
    /** over that many the files are named by folder, a line each */
    private const FILES_GROUPED = 400;
    /** characters of the fields of the header given with the text */
    private const HEADER_SHOWN = 2000;
    /** @var array<string, string> run:name:file => the sum of the text given in that run */
    private array $given = [];

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.skill_view.about'), [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 80],
                'project' => ['type' => 'string', 'maxLength' => 100, 'description' => t('tool.skill.project')],
                'file_path' => ['type' => 'string', 'maxLength' => 300, 'description' => t('tool.skill_view.file_path')],
                // spec: brief/skills-mcp.md#скиллы-в-проекте — a member takes a skill of the project or its owner as an archive
                'export' => ['type' => 'boolean', 'description' => t('tool.skill_view.export')],
            ],
            'additionalProperties' => false,
        ]);
    }

    /**
     * The project of the member that has the skill, when this chat has not: an agent connected over the network
     * has no chat bound to a project, so it has to name the project.
     *
     * spec: brief/skills-mcp.md#скиллы--файлы-встроенные-участника-и-проекта — a skill missing here is pointed at its project
     */
    private function elsewhere(string $name, ?Project $here, ToolContext $context): ?string {
        foreach (array_slice($this->projectsOf === null ? [] : ($this->projectsOf)($context->member), 0, 10) as $project) {
            if ($project->id !== $here?->id && $this->library->view($context->member, $project, $name, null, $context->cancellation, false) !== null) {
                return $project->name;
            }
        }
        return null;
    }

    public function danger(array $args): DangerClass {
        return DangerClass::Read;
    }

    public function untrusted(): bool {
        return false;
    }

    /**
     * A skill of another member's machine is text of their computer: it is always given under the name with the
     * machine (`<name>@m<number>`), and reading it spends no saved grant of this run.
     *
     * spec: brief/skills-mcp.md#согласие-и-проверка — the run that opened a skill of another member's machine is marked
     */
    public function readsOutside(array $args): bool {
        return preg_match('~@m\d+$~', Args::string($args, 'name') ?? '') === 1;
    }

    public function timeout(): int {
        return 60;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        $name = Args::string($args, 'name') ?? '';
        $project = ($this->projectOf)($context->conversationId, Args::string($args, 'project'), $context->member);
        if ($name === '') {
            // spec: brief/skills-mcp.md#скиллы--файлы-встроенные-участника-и-проекта — in a private chat about a project the agent names it and gets its skills
            $lines = [];
            foreach ($this->library->catalog($context->member, $project, $context->cancellation) as $skill => $info) {
                $lines[] = sprintf('- %s: %s [%s]', $skill, $info['description'], $info['where']);
            }
            return ToolResult::ok($lines === [] ? t('service.skill_commands.skillov_net_poprosite_menya_predlozhit') : implode("\n", $lines));
        }
        if (($args['export'] ?? false) === true) {
            try {
                return ToolResult::ok(sprintf(t('tool.skill_view.exported'), $name, $this->library->export($context->member, $project, $name, $context->cancellation)));
            } catch (\RuntimeException $e) {
                return ToolResult::error($e->getMessage());
            }
        }
        $path = Args::string($args, 'file_path');
        $path = $path === null ? null : preg_replace('~^(?:\./|/)+~', '', str_replace('\\', '/', trim($path)));
        $path = $path === '' || $path === 'SKILL.md' ? null : $path;
        $skill = $this->library->view($context->member, $project, $name, $path, $context->cancellation);
        if ($skill === null) {
            $elsewhere = $path === null ? $this->elsewhere($name, $project, $context) : null;
            if ($elsewhere !== null) {
                return ToolResult::error(sprintf(t('tool.skill_view.in_project'), $name, $elsewhere, $elsewhere));
            }
            return ToolResult::error($path === null ? sprintf(t('tool.skill_view.aktivnogo_skilla_net'), $name) : $this->missing($name, $path, $project, $context));
        }
        if (isset($skill['binary'])) {
            // ref: references/hermes-agent/tools/skills_tool_plugin.py@e96221fa:L88-L93 (_serve_skill_file) — a binary file
            //      is named with its size, its bytes are not a text for the model
            return ToolResult::ok(sprintf(t('tool.skill_view.binary'), $path ?? '', $name, $skill['binary']));
        }
        $header = $skill['header'] ?? '';
        $text = $skill['text'] . ($header === '' ? '' : sprintf(t('tool.skill_view.header'), mb_strlen($header) > self::HEADER_SHOWN ? mb_substr($header, 0, self::HEADER_SHOWN) . '…' : $header))
            . ($skill['files'] === [] ? '' : sprintf(t('tool.skill_view.files_list'), self::named($skill['files'])));
        $folder = null;
        if ($path === null && $skill['machine'] !== null) {
            // spec: brief/skills-mcp.md#раскрытие-по-проводу — where the skill lies on the machine, by its folder, never the full path
            $m = $skill['machine'];
            $text .= sprintf(t('tool.skill_view.on_machine'), $m['name'], $m['id'], t($m['folder'] === \OpenCCK\App\Machine\MachineSkills::WORK ? 'tool.skill_view.machine_work' : 'tool.skill_view.machine_project'), $m['skill']);
            // the full path on a member's computer is not told: the folder is named from the working folder of machine_run
            $folder = '.mercurius/skills/' . $m['skill'];
        } elseif ($path === null && $skill['dir'] !== null && $skill['owner'] !== null) {
            $here = self::inContextFolder($skill['dir'], $skill['owner'], \OpenCCK\App\Agent\Tool\Sandbox\SandboxTool::holderOf($context));
            $text .= $here === null ? t('tool.skill_view.change_elsewhere') : sprintf(t('tool.skill_view.change_here'), $here . '/SKILL.md', $here . '/SKILL.md');
            $folder = $here === null ? null : self::whole($here, $context);
            $text .= $folder === null || $skill['files'] === [] ? '' : sprintf(t('tool.skill_view.folder'), $folder);
        }
        // a skill of texts alone is read with file_path: nothing of it is run or taken
        $works = array_filter($skill['files'], static fn(string $f): bool => preg_match('~\.(?:md|txt)$~i', $f) !== 1);
        $limits = $context->policy?->sandbox;
        if ($path === null && $folder === null && $works !== [] && $limits !== null) {
            // spec: brief/skills-mcp.md#папка-скилла-и-его-файлы-в-работе — a skill outside the folder of the run comes to it as a copy
            $copy = $this->library->copyFor($name, $skill['dir'], $skill['owner'], \OpenCCK\App\Agent\Tool\Sandbox\SandboxTool::holderOf($context), $limits, $context->cancellation);
            $folder = $copy === null ? null : self::whole($copy, $context);
            $text .= $folder === null ? t('tool.skill_view.no_copy') : sprintf(t('tool.skill_view.copy'), $folder);
        }
        if ($path === null && $folder !== null) {
            // ref: references/hermes-agent/agent/skill_preprocessing.py@e96221fa:L15-L41 (substitute_template_vars) — the
            //      folder of the skill in its text; the name Claude Code gives it is taken too. Commands in the text
            //      (!`...`) are not run when a skill is opened: hermes has it off by default
            $text = str_replace(['${CLAUDE_SKILL_DIR}', '${HERMES_SKILL_DIR}'], $folder, $text);
        }
        // spec: brief/skills-mcp.md#постепенное-раскрытие-у-всех-скиллов — the same text again in one run is not given twice
        // ref: references/hermes-agent/tools/skills_tool.py@e96221fa:L779-L800 (_skill_view_with_bump) — a view
        //      byte-identical to one already served returns a short stub
        $seen = $context->runId . ':' . $name . ':' . ($path ?? '');
        $sum = hash('sha256', $text);
        if (($this->given[$seen] ?? null) === $sum) {
            return ToolResult::ok(sprintf(t('tool.skill_view.unchanged'), $name));
        }
        $this->given[$seen] = $sum;
        if (count($this->given) > 1000) {
            $this->given = array_slice($this->given, -500, null, true);
        }
        return ToolResult::ok($text);
    }

    /**
     * Why a file is not given, with the files there are: the model picks one instead of guessing.
     *
     * ref: references/hermes-agent/tools/skills_tool_plugin.py@e96221fa:L83-L87 (_serve_skill_file) — available_files
     */
    private function missing(string $name, string $path, ?Project $project, ToolContext $context): string {
        $files = $this->library->view($context->member, $project, $name, null, $context->cancellation, false)['files'] ?? null;
        return match (true) {
            $files === null => sprintf(t('tool.skill_view.aktivnogo_skilla_net'), $name),
            in_array($path, $files, true) => sprintf(t('tool.skill_view.not_given'), $path, $name),
            default => sprintf(t('tool.skill_view.no_file'), $name, $path) . ($files === [] ? '' : ' ' . sprintf(t('tool.skill_view.available'), "\n" . self::named($files))),
        };
    }

    /**
     * The files of a skill for the model: a line each; a lot of them — a line for each folder.
     *
     * @param list<string> $files
     */
    private static function named(array $files): string {
        if (count($files) <= self::FILES_SHOWN) {
            return implode("\n", array_map(static fn(string $p): string => '- ' . $p, $files));
        }
        $folders = [];
        foreach (array_slice($files, 0, self::FILES_GROUPED) as $file) {
            $folders[str_contains($file, '/') ? dirname($file) . '/' : './'][] = basename($file);
        }
        $lines = [];
        foreach ($folders as $folder => $names) {
            $lines[] = '- ' . $folder . ' (' . count($names) . '): ' . implode(', ', $names);
        }
        $more = count($files) - self::FILES_GROUPED;
        return implode("\n", $lines) . ($more > 0 ? "\n" . sprintf(t('tool.skill_view.files_more'), $more) : '');
    }

    /** A folder of the run as a whole path: a command may run from another folder. */
    private static function whole(string $folder, ToolContext $context): string {
        return (new \OpenCCK\Sandbox\Workspace())->home(\OpenCCK\App\Agent\Tool\Sandbox\SandboxTool::holderOf($context)) . '/' . $folder;
    }

    /**
     * The folder of a skill as the agent sees it from the folder of its context: its own folder as it is; the folder of
     * a project (a job or a chat of the project works there, its root is the project's folder) without
     * "projects/<number>/"; null — the skill lies outside the folder of the context, the agent does not write there.
     *
     * spec: brief/agent-loop.md#папка-контекста — paths are of the folder of the context
     * spec: brief/skills-mcp.md#как-сделано-каталог-замок-и-проверка-скиллов — a skill read whole says where its file is
     */
    private static function inContextFolder(string $dir, int $memberId, int $holder): ?string {
        if ($holder === $memberId) {
            return $dir;
        }
        if (preg_match('~^projects/(\d+)/(.+)$~', $dir, $m) === 1 && \OpenCCK\Sandbox\Workspace::isProject($holder)) {
            try {
                return \OpenCCK\Sandbox\Workspace::projectHolder((int) $m[1], $memberId) === $holder ? $m[2] : null;
            } catch (\OpenCCK\Sandbox\SandboxError) {
                return null;
            }
        }
        return null;
    }
}
