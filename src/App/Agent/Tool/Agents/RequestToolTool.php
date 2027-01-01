<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Agents;

use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\GrantKeyed;
use OpenCCK\App\Agent\Tool\RequestsAccess;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolRegistry;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Service\PolicyService;
use OpenCCK\Domain\Agent\DangerClass;

use function Mercurius\I18n\t;

/**
 * The member the agent works for (a person or a peer) lacks a tool the task needs: the agent asks the
 * owner for it with a card that names the tool and why. The owner's "yes" gives the tool for good (it is added to the
 * member's policy) and the run goes on with it; "no" is the answer.
 *
 * spec: brief/network.md#участник-просит-инструмент
 * ref: references/hermes-agent/tools/approval.py@e96221fa:L64-L111 — hermes asks the owner per action; here the owner
 *      is asked for the right itself, once, and the policy keeps it
 */
final class RequestToolTool implements Tool, GrantKeyed, RequestsAccess {
    public const NAME = 'request_tool';

    public function __construct(
        private readonly ToolRegistry $registry,
        private readonly PolicyService $policies,
    ) {}

    private ?\OpenCCK\App\Service\ProjectPolicy $projectRights = null;
    private ?\OpenCCK\Domain\Repository\ProjectRepository $projects = null;

    /** spec: brief/network.md#участник-просит-инструмент — a run in a project works with the project's rights */
    public function useProjects(\OpenCCK\App\Service\ProjectPolicy $rights, \OpenCCK\Domain\Repository\ProjectRepository $projects): void {
        $this->projectRights = $rights;
        $this->projects = $projects;
    }

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.request_tool.about'), [
            'type' => 'object',
            'properties' => [
                'tool' => ['type' => 'string', 'enum' => $this->others(), 'description' => t('tool.request_tool.tool')],
                'reason' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 500, 'description' => t('tool.request_tool.reason')],
            ],
            'required' => ['tool', 'reason'],
            'additionalProperties' => false,
        ]);
    }

    public function danger(array $args): DangerClass {
        return DangerClass::Irreversible;
    }

    public function grantKey(array $args): ?string {
        // spec: brief/agent-loop.md#разрешения-навсегда — the grant is for this tool, not for asking for any tool
        $tool = Args::string($args, 'tool');
        return $tool === null || $tool === '' ? null : 'tool-grant:' . $tool;
    }

    public function describe(array $args): string {
        return sprintf(t('tool.request_tool.describe'), Args::string($args, 'tool') ?? '', Args::string($args, 'reason') ?? '');
    }

    public function grantedTool(array $args): string {
        return Args::string($args, 'tool') ?? '';
    }

    public function untrusted(): bool {
        return false;
    }

    public function timeout(): int {
        return 10;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        $name = Args::string($args, 'tool') ?? '';
        if (!in_array($name, $this->others(), true)) {
            return ToolResult::error(sprintf(t('tool.request_tool.unknown'), $name));
        }
        // "available already" only when this very run has it: a tool the stored rights hold but the run lacks (narrowed
        // in a group, or kept in rights the run does not read) is added to the run, and the answer says so
        if ($context->policy?->allowsTool($name) === true) {
            return ToolResult::ok(sprintf(t('tool.request_tool.already'), $name));
        }
        $project = $this->projectOf($context);
        if ($project !== null && $this->projectRights !== null) {
            // spec: brief/network.md#участник-просит-инструмент — in a project the run reads the project's rights, not
            //       the member's: the tool is given to the project, under the rights of its owner
            if ($this->projectRights->of($project)->allowsTool($name)) {
                return ToolResult::ok(sprintf(t('tool.request_tool.in_run'), $name));
            }
            // spec: brief/members.md#политика-проекта — the owner of the project asks for themselves: the owner of the agent's
            //       yes raises their own rights first, so the project may have the tool; another member's request does not
            //       raise the rights of the project's owner
            if ($project->ownerId !== null && $project->ownerId === $context->member->id && !$this->projectRights->ceiling($project)->allowsTool($name)) {
                $own = $this->policies->forMember($context->member);
                $this->policies->update($context->member, ['tools' => array_values(array_unique([...($own->tools ?? []), $name]))]);
            }
            try {
                $this->projectRights->grant($project, $name);
            } catch (\InvalidArgumentException $e) {
                return ToolResult::error($e->getMessage());
            }
            return ToolResult::ok(sprintf(t('tool.request_tool.granted_project'), $name, $project->name));
        }
        $current = $this->policies->forMember($context->member);
        if ($current->allowsTool($name)) {
            return ToolResult::ok(sprintf(t('tool.request_tool.in_run'), $name));
        }
        $this->policies->update($context->member, ['tools' => array_values(array_unique([...($current->tools ?? []), $name]))]);
        return ToolResult::ok(sprintf(t('tool.request_tool.granted'), $name));
    }

    /** The project the run works in: its rights carry the context "project:<id>". */
    private function projectOf(ToolContext $context): ?\OpenCCK\Domain\Project\Project {
        $scope = $context->policy?->mcpContext;
        if ($this->projects === null || $scope === null || preg_match('/^project:(\d+)$/', $scope, $m) !== 1) {
            return null;
        }
        return $this->projects->find((int) $m[1]);
    }

    /** @return list<string> every registered tool but this one, by name: the order of connections must not change the request */
    private function others(): array {
        $names = array_values(array_filter($this->registry->all(), static fn(string $n): bool => $n !== self::NAME));
        sort($names, SORT_STRING);
        return $names;
    }
}
