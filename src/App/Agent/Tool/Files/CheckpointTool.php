<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Files;

use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Sandbox\Checkpoints;
use OpenCCK\App\Agent\Sandbox\GitReading;
use OpenCCK\App\Agent\Sandbox\Sandbox;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\Sandbox\SandboxTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\SandboxLimits;

use function Mercurius\I18n\t;

/**
 * Snapshots of the repositories of the working folder, taken before the first change of every run: the list, what changed
 * since one, and a restore of a repository or of one path (what is there now is kept first, so a restore can be undone).
 *
 * spec: brief/scheduler.md#снимки-в-настоящем-репозитории
 */
final class CheckpointTool extends SandboxTool {
    public const NAME = 'checkpoint';

    public function __construct(Sandbox $sandbox, private readonly Checkpoints $checkpoints) {
        parent::__construct($sandbox);
    }

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.checkpoint.about'), [
            'type' => 'object',
            'properties' => [
                'action' => ['type' => 'string', 'enum' => ['list', 'diff', 'restore']],
                'repo' => ['type' => 'string', 'maxLength' => 1024, 'description' => t('tool.checkpoint.repo')],
                'id' => ['type' => 'string', 'maxLength' => 9, 'description' => t('tool.checkpoint.id')],
                'path' => ['type' => 'string', 'maxLength' => 1024, 'description' => t('tool.checkpoint.path')],
            ],
            'required' => ['action'],
            'additionalProperties' => false,
        ]);
    }

    public function danger(array $args): DangerClass {
        return Args::string($args, 'action') === 'restore' ? DangerClass::Write : DangerClass::Read;
    }

    protected function run(array $args, ToolContext $context, SandboxLimits $limits): ToolResult {
        $action = Args::string($args, 'action') ?? 'list';
        if ($action === 'list') {
            $out = $this->checkpoints->list(SandboxTool::holderOf($context), $limits, $context->cancellation);
            return ToolResult::ok(trim($out->stdout) === '' ? t('tool.checkpoint.none') : t('tool.checkpoint.list') . "\n" . trim($out->stdout));
        }
        $id = GitReading::snapshot(ltrim(trim(Args::string($args, 'id') ?? ''), '#'));
        $path = Args::string($args, 'path');
        $repo = preg_replace('~^\./|/+$~', '', trim(Args::string($args, 'repo') ?? '')) ?? '';
        $repo = $repo === '.' ? '' : $repo;
        if ($id === null || ($path !== null && !Checkpoints::validPath($path)) || ($repo !== '' && !Checkpoints::validPath($repo))) {
            return ToolResult::error(t('tool.checkpoint.bad'));
        }
        if ($action === 'diff') {
            $out = $this->checkpoints->diff(SandboxTool::holderOf($context), $limits, $repo, $id, $context->cancellation);
            return $out->exitCode === 0 ? ToolResult::ok(trim($out->stdout) === '' ? t('tool.checkpoint.same') : trim($out->stdout)) : ToolResult::error(trim($out->stdout . $out->stderr));
        }
        $out = $this->checkpoints->restore(SandboxTool::holderOf($context), $limits, $repo, $id, $path, $context->cancellation);
        return $out->exitCode === 0
            ? ToolResult::ok(sprintf(t('tool.checkpoint.restored'), ($repo === '' ? '' : $repo . '/') . ($path ?? '.'), (string) $id))
            : ToolResult::error(mb_substr(trim($out->stdout . "\n" . $out->stderr), 0, 500));
    }
}
