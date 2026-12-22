<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Skills;

use Amp\CompositeCancellation;
use Amp\TimeoutCancellation;
use Closure;
use InvalidArgumentException;
use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Sandbox\Sandbox;
use OpenCCK\App\Agent\Sandbox\SandboxFailure;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\ReadsOutside;
use OpenCCK\App\Agent\Tool\Sandbox\ChangesSandbox;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Skill\SkillImporter;
use OpenCCK\App\Skill\SkillLibrary;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Project\Project;

use function Mercurius\I18n\t;

/**
 * The agent brings in an ordinary skill of another agent — a GitHub directory, an archive at an address or an archive
 * sent to the chat (it lies in the sandbox, inbox/) — checks it and unpacks it into the member's or the active
 * project's folder of skills. The format is the same as of built-in skills: a directory with SKILL.md and files.
 *
 * spec: brief/skills-mcp.md#принятые-скиллы-импорт — a skill from git or an archive, in the folder of the member or the project
 */
final class SkillImportTool implements Tool, ReadsOutside, ChangesSandbox, \OpenCCK\App\Agent\Tool\GrantKeyed {
    public const NAME = 'skill_import';

    /** @param Closure(int, ?string, \OpenCCK\Domain\Entity\Member): ?Project $projectOf the project of a conversation: one named, else the active one */
    public function __construct(
        private readonly SkillImporter $importer,
        private readonly SkillLibrary $library,
        private readonly Closure $projectOf,
        /** archives sent to the chat are read from here; null — only addresses */
        private readonly ?Sandbox $sandbox = null,
    ) {}

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.skill_import.description'), [
            'type' => 'object',
            'properties' => [
                'url' => ['type' => 'string', 'minLength' => 10, 'maxLength' => 500],
                'path' => ['type' => 'string', 'maxLength' => 1024, 'description' => t('tool.skill_import.path')],
                'where' => ['type' => 'string', 'enum' => ['mine', 'project', 'global'], 'description' => t('tool.skill_save.where')],
                'project' => ['type' => 'string', 'maxLength' => 100, 'description' => t('tool.skill.project')],
                'force' => ['type' => 'boolean', 'description' => t('tool.skill_import.force')],
            ],
            'additionalProperties' => false,
        ]);
    }

    public function danger(array $args): DangerClass {
        // spec: brief/agent-loop.md#раскладка-каталогов — a change of the owners' area waits for an owner's card
        // spec: brief/skills-mcp.md#принятые-скиллы-импорт — force is a skill taken despite a finding: the owner's card
        return Args::string($args, 'where') === 'global' || self::forced($args) ? DangerClass::Irreversible : DangerClass::Write;
    }

    /** @param array<string, mixed> $args */
    private static function forced(array $args): bool {
        return ($args['force'] ?? false) === true;
    }

    /** A global skill is granted only as such: no grant of the tool, a job or a project reaches the owners' area. */
    public function grantKey(array $args): ?string {
        if (self::forced($args)) {
            // a grant for good is for this source only: another repository or archive asks again
            $url = Args::string($args, 'url');
            return 'skill-import-force:' . ($url !== null && trim($url) !== ''
                ? rtrim(strtolower(preg_replace('~^https?://~i', '', trim($url)) ?? ''), '/')
                : 'file:' . trim(Args::string($args, 'path') ?? ''));
        }
        return Args::string($args, 'where') === 'global' ? \OpenCCK\App\Agent\GrantKeys::AGENT_OWNERS_SCOPE . 'skill_import' : null;
    }

    public function describe(array $args): string {
        if (self::forced($args)) {
            return sprintf(t('tool.skill_import.force_card'), Args::string($args, 'url') ?? Args::string($args, 'path') ?? '');
        }
        return Args::string($args, 'where') === 'global'
            ? sprintf(t('tool.skill_save.global_card'), Args::string($args, 'name') ?? Args::string($args, 'url') ?? Args::string($args, 'path') ?? '')
            : 'skill_import';
    }

    /** spec: brief/agent-loop.md#внешние-данные-не-тратят-разрешений — a skill of another agent is outside text */
    public function readsOutside(array $args): bool {
        return true;
    }

    public function untrusted(): bool {
        return false;
    }

    public function timeout(): int {
        return 90;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        // a project named without a place means the project: a skill does not silently land in the member's own folder
        $where = Args::string($args, 'where') ?? (trim(Args::string($args, 'project') ?? '') !== '' ? 'project' : 'mine');
        $project = ($this->projectOf)($context->conversationId, Args::string($args, 'project'), $context->member);
        $target = $this->library->target($context->member, $project, $where);
        if ($target === null) {
            return ToolResult::error($this->library->refusal($context->member, $project, $where));
        }
        $path = Args::string($args, 'path');
        $url = Args::string($args, 'url') ?? '';
        // only the owner's yes on the card of this very call lifts a finding; force alone is nothing
        $yes = self::forced($args) && $context->approved;
        try {
            if ($path !== null && $path !== '') {
                // spec: brief/skills-mcp.md#принятые-скиллы-импорт — a skill sent to the chat as an archive lies in the sandbox (inbox/)
                $limits = $context->policy?->sandbox;
                if ($this->sandbox === null || $limits === null) {
                    return ToolResult::error(t('tool.sandbox.pesochnitsa_nedostupna_dlya_uchastnika'));
                }
                [$bundle, $findings] = $this->importer->archive($this->sandbox->fetch(\OpenCCK\App\Agent\Tool\Sandbox\SandboxTool::holderOf($context), $limits, $path, 5 * 1024 * 1024, $context->cancellation), $path, $yes);
            } elseif ($url !== '') {
                [$bundle, $findings] = $this->importer->fetch($url, new CompositeCancellation($context->cancellation, new TimeoutCancellation(80)), $yes);
            } else {
                return ToolResult::error(t('tool.skill_import.need'));
            }
            $dir = $this->library->write($bundle, $target, $context->cancellation, 'skill_import', $url === '' ? null : $url);
        } catch (InvalidArgumentException | SandboxFailure $e) {
            return ToolResult::error($e->getMessage());
        }
        return ToolResult::ok(sprintf(t('tool.skill_import.done'), $bundle->name, $dir, $bundle->all() === [] ? '—' : implode(', ', array_keys($bundle->all())), $findings === [] ? t('skill.import.clean') : self::listed($findings)) . \OpenCCK\App\Skill\SkillImporter::unread($bundle) . \OpenCCK\App\Skill\SkillLint::tail($bundle));
    }

    /**
     * The whole report, one line a rule and a file, up to forty lines; the lines are those of the source, not of the
     * copy written (its header is rewritten).
     *
     * @param list<string> $findings
     */
    private static function listed(array $findings): string {
        $shown = array_slice($findings, 0, 40);
        $more = count($findings) - count($shown);
        return t('skill.import.lines_of_source') . "\n" . implode("\n", $shown) . ($more > 0 ? "\n" . sprintf(t('skill.import.more'), $more) : '');
    }
}
