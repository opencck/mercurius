<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Projects;

use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\ProjectContext;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Project\Project;
use OpenCCK\Domain\Repository\ConversationRepository;
use OpenCCK\Domain\Repository\ProjectRepository;

use function Mercurius\I18n\t;

/**
 * Projects of the owner: the list, or one project with its brief, folder, jobs and the caller's relation to it.
 *
 * spec: brief/memory.md#проекты-и-отношение-участника-к-проекту — the other projects on request
 */
final class ProjectTool implements Tool {
    public const NAME = 'project';
    private const LIST = 30;

    public function __construct(
        private readonly ProjectRepository $projects,
        private readonly ConversationRepository $conversations,
        /** the folder and the jobs of a project; null — not shown */
        private readonly ?ProjectContext $extras = null,
    ) {}

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.project.proekty_vladeltsa_bez_name_spisok')
            . t('tool.project.proekta_ego_otkrytye_zadachi_i'), [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => Project::NAME_MAX],
            ],
            'additionalProperties' => false,
        ]);
    }

    public function danger(array $args): DangerClass {
        return DangerClass::Read;
    }

    public function untrusted(): bool {
        return true;
    }

    public function timeout(): int {
        return 10;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        $meta = $this->conversations->meta($context->conversationId);
        $active = $meta === null ? null : $this->projects->active($meta->messenger, $meta->chatId, $meta->threadId);
        if ($active !== null && $active->levelOf($context->member, $this->projects->memberLevel($active->id, $context->member->id)) === null) {
            $active = null;
        }
        $name = Args::string($args, 'name');
        if ($name === null) {
            $all = $this->projects->all(self::LIST, Project::scopeOf($context->member));
            if ($all === []) {
                return ToolResult::ok(t('tool.project.proektov_poka_net'));
            }
            return ToolResult::ok(implode("\n", array_map(
                fn(Project $p): string => sprintf(
                    t('tool.project.line'),
                    $p->name,
                    ProjectContext::status($p->status),
                    $p->goal === '' ? '' : t('tool.project.tsel') . mb_substr($p->goal, 0, 120),
                    $active?->id === $p->id ? t('tool.project.proekt_etogo_chata') : '',
                ),
                $all,
            )));
        }
        $project = $this->projects->byName($name, Project::scopeOf($context->member));
        if ($project === null) {
            return ToolResult::error(sprintf(t('tool.project.proekta_net'), $name));
        }
        $parts = [sprintf('%s — %s', $project->name, ProjectContext::status($project->status))];
        $parts[] = t('tool.project.tsel_2') . ($project->goal === '' ? t('tool.project.ne_zadana') : $project->goal);
        $parts[] = t('tool.project.brief') . ($project->brief === '' ? t('tool.project.pusto') : $project->brief);
        // the one who asks learns how far they go in the project: read, write, full or its owner
        $level = $project->levelOf($context->member, $this->projects->memberLevel($project->id, $context->member->id));
        if ($level !== null) {
            $parts[] = sprintf(t('tool.project.your_access'), t('project.level.' . $level->label()));
        }
        $relation = $this->projects->relation($project->id, $context->member->id);
        if ($relation !== null) {
            $parts[] = t('tool.project.otnoshenie_sobesednika') . $relation;
        }
        if ($this->extras !== null) {
            $parts[] = $this->extras->extras($project);
        }
        return ToolResult::ok(SecretMasker::mask(implode("\n\n", $parts)));
    }
}
