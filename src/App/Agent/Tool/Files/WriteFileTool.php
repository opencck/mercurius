<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Files;

use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\Sandbox\SandboxTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\SandboxLimits;

use OpenCCK\App\Agent\Step\FileBefore;
use OpenCCK\App\Agent\Step\FileChange;
use OpenCCK\App\Agent\Step\StepDetail;

use function Mercurius\I18n\t;

final class WriteFileTool extends SandboxTool implements \OpenCCK\App\Agent\Tool\GrantKeyed {
    public const NAME = 'write_file';

    /** \var (\Closure(int, string): void)|null told of a written .mcp.json: the member and the path */
    private ?\Closure $mcpChanged = null;

    /**
     * spec: brief/skills-mcp.md#проверка-записи — a written .mcp.json is checked as an MCP file and its
     *       context reads it at once
     *
     * \param \Closure(int, string): void $changed
     */
    public function useMcpFiles(\Closure $changed): void {
        $this->mcpChanged = $changed;
    }

    /** Why the content of a .mcp.json must not be written; null — it may. */
    private static function mcpProblem(string $content): ?string {
        $file = \OpenCCK\App\Mcp\McpFile::parse($content);
        if ($file->errors !== []) {
            return implode("\n", $file->errors);
        }
        $guard = new \OpenCCK\App\Mcp\McpEntryGuard();
        foreach ($file->entries as $entry) {
            $problem = $guard->problem($entry);
            if ($problem !== null) {
                return $problem;
            }
        }
        return null;
    }

    private static function isMcpFile(string $path): bool {
        return basename(str_replace('\\', '/', $path)) === \OpenCCK\App\Mcp\McpFile::NAME;
    }

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.write_file.pishet_fayl_v_tvoem_rabochem')
            . t('tool.write_file.zamenoy_fragmenta_old_new_old'), [
            'type' => 'object',
            'properties' => [
                'area' => self::areaProperty(),
                'path' => ['type' => 'string', 'maxLength' => 4096],
                'content' => ['type' => 'string'],
                'old' => ['type' => 'string'],
                'new' => ['type' => 'string'],
                'all' => ['type' => 'boolean', 'description' => t('edit.about_all')],
                'edits' => ['type' => 'array', 'maxItems' => \OpenCCK\TextEdit\Edit::COUNT_MAX, 'description' => t('edit.about_edits'), 'items' => self::editSchema()],
            ],
            'required' => ['path'],
            'additionalProperties' => false,
        ]);
    }

    /** @param array<string, mixed> $args */
    private function ownDanger(array $args): DangerClass {
        return DangerClass::Write;
    }

    protected function run(array $args, ToolContext $context, SandboxLimits $limits): ToolResult {
        $path = Args::string($args, 'path') ?? '';
        $content = Args::string($args, 'content');
        $old = Args::string($args, 'old');
        $new = Args::string($args, 'new');
        $listed = array_key_exists('edits', $args);
        if ($content !== null && $old === null && $new === null && !$listed) {
            // spec: brief/skills-mcp.md#как-сделано-каталог-замок-и-проверка-скиллов — a SKILL.md stays a skill: a file that
            //       is not one would vanish from the index, so it is refused here and skill_save is named
            if (preg_match('~(?:^|/)\.mercurius/skills/([^/]+)/SKILL\.md$~', str_replace('\\', '/', $path), $m) === 1) {
                try {
                    $name = \OpenCCK\App\Skill\ImportedSkill::fromFiles(['SKILL.md' => $content], 'folder', '')->name;
                } catch (\InvalidArgumentException $e) {
                    return ToolResult::error(sprintf(t('tool.write_file.not_a_skill'), $e->getMessage()));
                }
                if ($name !== strtolower($m[1])) {
                    return ToolResult::error(sprintf(t('tool.write_file.not_a_skill'), sprintf(t('tool.write_file.skill_name'), $name, $m[1])));
                }
            }
            // spec: brief/client-app.md#файл-настроек — a broken file or a key nobody reads would be passed over silently
            $problem = \OpenCCK\App\Service\SettingsFile::names($path) ? \OpenCCK\App\Service\SettingsFile::problem($content) : null;
            if ($problem !== null) {
                return ToolResult::error(sprintf(t($problem['key']), $problem['value']));
            }
            if (self::isMcpFile($path)) {
                $problem = self::mcpProblem($content);
                if ($problem !== null) {
                    return ToolResult::error(sprintf(t('tool.write_file.not_an_mcp_file'), $problem));
                }
            }
            $before = FileBefore::inSandbox($this->sandbox, $this->holder($args, $context), $limits, $path, $context->cancellation);
            $this->sandbox->write($this->holder($args, $context), $limits, $path, $content, $context->cancellation);
            if (self::isMcpFile($path) && $this->mcpChanged !== null) {
                ($this->mcpChanged)($this->holder($args, $context), $path);
            }
            return ToolResult::ok(sprintf(t('tool.write_file.fayl_zapisan_bayt'), $path, strlen($content)), $this->step($args, $context, $before->changed($path, $content)));
        }
        if ($content === null && ($listed ? $old === null && $new === null : $old !== null && $new !== null)) {
            // spec: brief/agent-loop.md#точечная-правка-файла-песочницы
            $edits = $listed ? \OpenCCK\TextEdit\Edit::listFrom($args['edits']) : [new \OpenCCK\TextEdit\Edit((string) $old, (string) $new, ($args['all'] ?? false) === true)];
            if (is_string($edits)) {
                return ToolResult::error(t($edits));
            }
            $before = FileBefore::inSandbox($this->sandbox, $this->holder($args, $context), $limits, $path, $context->cancellation);
            $done = $this->sandbox->edit($this->holder($args, $context), $limits, $path, $edits, $context->cancellation);
            $words = \OpenCCK\TextEdit\EditWords::done($done['spots'], $done['changed'], $path);
            if (!$done['changed']) {
                return ToolResult::ok($words);
            }
            // a piece replaced is checked when the file is read: an entry that cannot run becomes an error there
            if (self::isMcpFile($path) && $this->mcpChanged !== null) {
                ($this->mcpChanged)($this->holder($args, $context), $path);
            }
            return ToolResult::ok($words, $this->step($args, $context, self::change($before, $path, $edits)));
        }
        return ToolResult::error(t('tool.write_file.ukazhi_content_ili_paru_old'));
    }

    /** @return array<string, mixed> one edit of the list, for the schema of a tool */
    public static function editSchema(): array {
        return [
            'type' => 'object',
            'properties' => ['old' => ['type' => 'string'], 'new' => ['type' => 'string'], 'all' => ['type' => 'boolean']],
            'required' => ['old', 'new'],
            'additionalProperties' => false,
        ];
    }

    /** @param list<\OpenCCK\TextEdit\Edit> $edits */
    private static function change(FileBefore $before, string $path, array $edits): FileChange {
        try {
            if ($before->content !== null) {
                return $before->changed($path, \OpenCCK\TextEdit\TextEdit::apply($before->content, $edits)->text);
            }
        } catch (\OpenCCK\TextEdit\EditFailure) {
            // the file changed between the reading and the edit: the pieces are still known
        }
        // a file too large to read whole: the pieces alone are known, not where they stand
        return FileChange::of($path, null, implode("\n", array_map(static fn(\OpenCCK\TextEdit\Edit $e): string => $e->new, $edits)), false);
    }

    /** @param array<string, mixed> $args */
    private function step(array $args, ToolContext $context, FileChange $change): StepDetail {
        return StepDetail::files(StepDetail::scopeOf($this->holder($args, $context)), $change);
    }

    public function danger(array $args): DangerClass {
        return self::areaDanger($args, $this->ownDanger($args));
    }

    /** @param array<string, mixed> $args a write in the owners' area has a grant of its own; in one's folder — as before */
    public function grantKey(array $args): ?string {
        return self::areaGrant($args, null, 'write_file');
    }

    /** @param array<string, mixed> $args */
    public function describe(array $args): string {
        return self::areaLabel($args, 'write_file ' . (\OpenCCK\App\Agent\Tool\Args::string($args, 'path') ?? ''));
    }
}
