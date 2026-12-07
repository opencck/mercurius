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
 * Loads a skill of this conversation by name: built-in, the participant's or the active project's (the nearest wins);
 * with file_path — one of its files.
 *
 * spec: brief/skills-mcp.md#скиллы--файлы-встроенные-участника-и-проекта — skills are loaded on demand, the index is in the prompt
 * ref: references/hermes-agent/tools/skills_tool.py@e96221fa:L634 (skill_view) — name plus file_path reads a file of
 *      the skill
 */
final class SkillViewTool implements Tool {
    public const NAME = 'skill_view';

    /** @param Closure(int, ?string, \OpenCCK\Domain\Entity\Member): ?Project $projectOf the project of a conversation: one named, else the active one */
    public function __construct(
        private readonly SkillLibrary $library,
        private readonly Closure $projectOf,
        /** @var (Closure(\OpenCCK\Domain\Entity\Member): list<Project>)|null the projects a participant works with; null — a missing skill is not looked for elsewhere */
        private readonly ?Closure $projectsOf = null,
    ) {}

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.skill_view.about'), [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
                'project' => ['type' => 'string', 'maxLength' => 100, 'description' => t('tool.skill.project')],
                'file_path' => ['type' => 'string', 'maxLength' => 300, 'description' => t('tool.skill_view.file_path')],
                // spec: brief/skills-mcp.md#скиллы-в-проекте — a member takes a skill of the project or its owner as an archive
                'export' => ['type' => 'boolean', 'description' => t('tool.skill_view.export')],
            ],
            'additionalProperties' => false,
        ]);
    }

    /**
     * The project of the participant that has the skill, when this chat has not: an agent connected over the network
     * has no chat bound to a project, so it has to name the project.
     *
     * spec: brief/skills-mcp.md#скиллы--файлы-встроенные-участника-и-проекта — a skill missing here is pointed at its project
     */
    private function elsewhere(string $name, ?Project $here, ToolContext $context): ?string {
        foreach (array_slice($this->projectsOf === null ? [] : ($this->projectsOf)($context->principal), 0, 10) as $project) {
            if ($project->id !== $here?->id && $this->library->view($context->principal, $project, $name, null, $context->cancellation) !== null) {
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

    public function timeout(): int {
        return 30;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        $name = Args::string($args, 'name') ?? '';
        $project = ($this->projectOf)($context->conversationId, Args::string($args, 'project'), $context->principal);
        if ($name === '') {
            // spec: brief/skills-mcp.md#скиллы--файлы-встроенные-участника-и-проекта — in a private chat about a project the agent names it and gets its skills
            $lines = [];
            foreach ($this->library->catalog($context->principal, $project, $context->cancellation) as $skill => $info) {
                $lines[] = sprintf('- %s: %s [%s]', $skill, $info['description'], $info['where']);
            }
            return ToolResult::ok($lines === [] ? t('service.skill_commands.skillov_net_poprosite_menya_predlozhit') : implode("\n", $lines));
        }
        if (($args['export'] ?? false) === true) {
            try {
                return ToolResult::ok(sprintf(t('tool.skill_view.exported'), $name, $this->library->export($context->principal, $project, $name, $context->cancellation)));
            } catch (\RuntimeException $e) {
                return ToolResult::error($e->getMessage());
            }
        }
        $path = Args::string($args, 'file_path');
        $path = $path === null ? null : ltrim(trim($path), './');
        $skill = $this->library->view($context->principal, $project, $name, $path === '' ? null : $path, $context->cancellation);
        if ($skill === null) {
            $elsewhere = $path === null ? $this->elsewhere($name, $project, $context) : null;
            if ($elsewhere !== null) {
                return ToolResult::error(sprintf(t('tool.skill_view.in_project'), $name, $elsewhere, $elsewhere));
            }
            return ToolResult::error($path === null ? sprintf(t('tool.skill_view.aktivnogo_skilla_net'), $name) : sprintf(t('tool.skill_view.no_file'), $name, $path));
        }
        $text = $skill['files'] === [] ? $skill['text'] : $skill['text'] . sprintf(t('tool.skill_view.files_list'), implode("\n", array_map(static fn(string $p): string => '- ' . $p, $skill['files'])));
        if ($path === null && $skill['dir'] !== null && $skill['owner'] !== null) {
            $here = self::inContextFolder($skill['dir'], $skill['owner'], \OpenCCK\App\Agent\Tool\Sandbox\SandboxTool::holderOf($context));
            $text .= $here === null ? t('tool.skill_view.change_elsewhere') : sprintf(t('tool.skill_view.change_here'), $here . '/SKILL.md', $here . '/SKILL.md');
        }
        return ToolResult::ok($text);
    }

    /**
     * The folder of a skill as the agent sees it from the folder of its context: its own folder as it is; the folder of
     * a project (a job or a chat of the project works there, its root is the project's folder) without
     * "projects/<number>/"; null — the skill lies outside the folder of the context, the agent does not write there.
     *
     * spec: brief/agent-loop.md#папка-контекста — paths are of the folder of the context
     * spec: brief/skills-mcp.md#как-сделано-каталог-замок-и-проверка-скиллов — a skill read whole says where its file is
     */
    private static function inContextFolder(string $dir, int $owner, int $holder): ?string {
        if ($holder === $owner) {
            return $dir;
        }
        if (preg_match('~^projects/(\d+)/(.+)$~', $dir, $m) === 1 && \OpenCCK\Sandbox\Workspace::isProject($holder)) {
            try {
                return \OpenCCK\Sandbox\Workspace::projectHolder((int) $m[1], $owner) === $holder ? $m[2] : null;
            } catch (\OpenCCK\Sandbox\SandboxError) {
                return null;
            }
        }
        return null;
    }
}
