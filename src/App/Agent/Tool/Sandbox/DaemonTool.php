<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Sandbox;

use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\GrantKeyed;
use OpenCCK\App\Agent\Tool\ReadsOutside;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Daemon\DaemonSupervisor;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\WorkContext;
use OpenCCK\Domain\Daemon\Daemon;
use OpenCCK\Domain\Project\ProjectLevel;
use OpenCCK\Domain\Repository\DaemonRepository;
use OpenCCK\Domain\Repository\ProjectRepository;
use OpenCCK\Domain\Repository\RunRepository;

use function Mercurius\I18n\t;

/**
 * The daemons of the context of the run: a long-lived process the platform keeps running. Making one or changing
 * what it runs, its secrets or its start is irreversible — a card shows the command, the context and the secrets;
 * starting, stopping and restarting what is kept needs none. A run that read outside data makes or changes none.
 *
 * spec: brief/agent-loop.md#службы-песочницы
 */
final class DaemonTool implements Tool, GrantKeyed, ReadsOutside {
    public const NAME = 'daemon';
    private const ACTIONS = ['list', 'status', 'log', 'create', 'edit', 'delete', 'start', 'stop', 'restart'];
    private const LOG_BYTES = 8000;

    public function __construct(
        private readonly DaemonRepository $daemons,
        private readonly DaemonSupervisor $supervisor,
        private readonly ?ProjectRepository $projects = null,
        private readonly ?RunRepository $runs = null,
    ) {}

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.daemon.about'), [
            'type' => 'object',
            'properties' => [
                'action' => ['type' => 'string', 'enum' => self::ACTIONS],
                'name' => ['type' => 'string', 'maxLength' => 32, 'description' => t('tool.daemon.name')],
                'command' => ['type' => 'string', 'maxLength' => Daemon::COMMAND_MAX, 'description' => t('tool.daemon.command')],
                'cwd' => ['type' => 'string', 'maxLength' => 500, 'description' => t('tool.daemon.cwd')],
                'secrets' => ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'maxLength' => 64], 'description' => t('tool.daemon.secrets')],
                'autostart' => ['type' => 'boolean', 'description' => t('tool.daemon.autostart')],
                'restart' => ['type' => 'string', 'enum' => Daemon::RESTART, 'description' => t('tool.daemon.restart')],
                'bytes' => ['type' => 'integer', 'minimum' => 100, 'maximum' => 50_000],
                'ports' => ['type' => 'integer', 'minimum' => 0, 'maximum' => Daemon::PORTS_MAX, 'description' => t('tool.daemon.port')],
            ],
            'required' => ['action'],
            'additionalProperties' => false,
        ]);
    }

    public function danger(array $args): DangerClass {
        return match (Args::string($args, 'action')) {
            'create', 'edit', 'delete' => DangerClass::Irreversible,
            'start', 'stop', 'restart' => DangerClass::Write,
            default => DangerClass::Read,
        };
    }

    /** The output of a daemon may carry what it read from outside. */
    public function readsOutside(array $args): bool {
        return Args::string($args, 'action') === 'log';
    }

    public function grantKey(array $args): ?string {
        $action = Args::string($args, 'action') ?? '';
        $name = Args::string($args, 'name') ?? '';
        if ($action === 'delete') {
            return 'daemon-delete:' . $name;
        }
        if ($action !== 'create' && $action !== 'edit') {
            return null;
        }
        // granted for good: this very command with these secrets and this start
        return 'daemon:' . $name . ' ' . substr(hash('sha256', json_encode([$args['command'] ?? null, $args['cwd'] ?? null, $args['secrets'] ?? null, $args['autostart'] ?? null, $args['restart'] ?? null, $args['ports'] ?? null], JSON_THROW_ON_ERROR)), 0, 16);
    }

    public function describe(array $args): string {
        $action = Args::string($args, 'action') ?? '';
        /** @var mixed $given */
        $given = $args['secrets'] ?? null;
        $secrets = is_array($given) ? array_keys($given) : [];
        return sprintf(
            t('tool.daemon.describe'),
            $action,
            Args::string($args, 'name') ?? '',
            mb_substr(Args::string($args, 'command') ?? '', 0, 300),
            $secrets === [] ? '—' : implode(', ', array_map('strval', $secrets)),
            ($args['autostart'] ?? true) === false ? t('tool.daemon.no') : t('tool.daemon.yes'),
        );
    }

    public function untrusted(): bool {
        return false;
    }

    public function timeout(): int {
        return 60;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        $action = Args::string($args, 'action') ?? 'list';
        $where = self::contextOf($context);
        $level = $this->danger($args);
        if ($level !== DangerClass::Read && !$this->manages($where, $context)) {
            return ToolResult::error(t('tool.daemon.not_yours'));
        }
        if ($action === 'list') {
            $list = $this->daemons->list($where);
            return ToolResult::ok($list === [] ? sprintf(t('tool.daemon.none'), $where) : implode("\n", array_map(self::line(...), $list)));
        }
        $name = Args::string($args, 'name') ?? '';
        if ($action === 'create') {
            // spec: brief/agent-loop.md#службы-песочницы — outside data makes no daemon
            if ($this->outside($context)) {
                return ToolResult::error(t('tool.daemon.outside'));
            }
            $made = $this->supervisor->create($context->member->id, $where, $name, Args::string($args, 'command') ?? '', trim(Args::string($args, 'cwd') ?? '.') ?: '.', self::secretsOf($args), ($args['autostart'] ?? true) !== false, Args::string($args, 'restart') ?? 'always', Args::int($args, 'ports') ?? 0);
            return is_string($made) ? ToolResult::error($made) : ToolResult::ok(sprintf(t('tool.daemon.made'), self::line($made)));
        }
        $daemon = $this->daemons->byName($where, $name);
        if ($daemon === null) {
            return ToolResult::error(sprintf(t('tool.daemon.no_daemon'), $name, $where));
        }
        return match ($action) {
            'status' => ToolResult::ok(self::line($daemon)),
            'log' => ToolResult::ok(($log = $this->supervisor->log($daemon, Args::int($args, 'bytes') ?? self::LOG_BYTES)) === '' ? t('tool.daemon.log_empty') : $log),
            'edit' => $this->edit($daemon, $args, $context),
            'delete' => $this->deleted($daemon),
            'start' => self::result($this->supervisor->start($daemon)),
            'stop' => ToolResult::ok(self::line($this->supervisor->stop($daemon))),
            'restart' => self::result($this->supervisor->restart($daemon)),
            default => ToolResult::error(t('tool.daemon.bad_action')),
        };
    }

    /** @param array<string, mixed> $args */
    private function edit(Daemon $daemon, array $args, ToolContext $context): ToolResult {
        if ($this->outside($context)) {
            return ToolResult::error(t('tool.daemon.outside'));
        }
        $changed = $this->supervisor->update(
            $daemon,
            Args::string($args, 'command') ?? $daemon->command,
            trim(Args::string($args, 'cwd') ?? $daemon->cwd) ?: '.',
            array_key_exists('secrets', $args) ? self::secretsOf($args) : $daemon->secrets,
            array_key_exists('autostart', $args) ? ($args['autostart'] !== false) : $daemon->autostart,
            Args::string($args, 'restart') ?? $daemon->restart,
            Args::int($args, 'ports'),
        );
        return self::result($changed);
    }

    private function deleted(Daemon $daemon): ToolResult {
        $this->supervisor->remove($daemon);
        return ToolResult::ok(sprintf(t('tool.daemon.deleted'), $daemon->name));
    }

    private static function result(Daemon|string $outcome): ToolResult {
        return is_string($outcome) ? ToolResult::error($outcome) : ToolResult::ok(self::line($outcome));
    }

    public static function line(Daemon $d): string {
        $secrets = $d->secrets === [] ? '' : ' · ' . t('tool.daemon.secrets_short') . ' ' . implode(', ', array_map(static fn(string $v, string $n): string => $v . '←' . $n, array_keys($d->secrets), $d->secrets));
        return sprintf(
            t('tool.daemon.line'),
            $d->name,
            t('daemon.state.' . $d->state),
            mb_substr($d->command, 0, 200),
            $d->cwd,
            $d->restart,
            $d->autostart ? t('tool.daemon.yes') : t('tool.daemon.no'),
            $d->failures,
        ) . ($d->ports === [] ? '' : ' · ' . sprintf(t('tool.daemon.port_line'), implode(', ', $d->ports))) . $secrets . ($d->note === '' ? '' : ' · ' . $d->note);
    }

    /** The context of the run: a project's, the owners' shared one, else the member's own. */
    public static function contextOf(ToolContext $context): string {
        return self::contextIn($context->policy, $context->member);
    }

    public static function contextIn(?\OpenCCK\Domain\Agent\MemberPolicy $policy, \OpenCCK\Domain\Entity\Member $member): string {
        $given = $policy->mcpContext ?? null;
        return $given !== null && (preg_match('/^(project|member):\d+$/D', $given) === 1 || $given === WorkContext::GLOBAL) ? $given : WorkContext::member($member->id);
    }

    /** A member's own: the member; a project's: write there; the shared one: the owners of the agent. */
    private function manages(string $where, ToolContext $context): bool {
        $member = $context->member;
        if ($where === WorkContext::GLOBAL) {
            return $member->isAgentOwner();
        }
        if (preg_match('/^member:(\d+)$/D', $where, $m) === 1) {
            return (int) $m[1] === $member->id;
        }
        if (preg_match('/^project:(\d+)$/D', $where, $m) === 1) {
            $project = $this->projects?->find((int) $m[1]);
            return $project?->levelOf($member, $this->projects?->memberLevel($project->id, $member->id))?->atLeast(ProjectLevel::Write) === true;
        }
        return false;
    }

    private function outside(ToolContext $context): bool {
        return $this->runs?->find($context->runId)?->outside !== null && $context->runId > 0;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, string>
     */
    private static function secretsOf(array $args): array {
        /** @var mixed $given */
        $given = $args['secrets'] ?? null;
        $secrets = [];
        /** @var mixed $name */
        foreach (is_array($given) ? $given : [] as $variable => $name) {
            if (is_string($variable) && is_string($name)) {
                $secrets[$variable] = $name;
            }
        }
        return $secrets;
    }
}
