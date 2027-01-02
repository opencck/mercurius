<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Sandbox;

use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Sandbox\Sandbox;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\GrantKeyed;
use OpenCCK\App\Agent\Tool\Guard\Classification;
use OpenCCK\App\Agent\Tool\Guard\OutwardActionClassifier;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\SandboxLimits;

use function Mercurius\I18n\t;

/**
 * A shell command in the member's sandbox home. Each command is a new shell: it starts in the folder the last one ended in,
 * variables are not kept, other state lives in files. Commands that act outside (git push, ssh, uploads) become irreversible with approvals.
 *
 * spec: brief/agent-loop.md#инструменты — run_command
 * spec: brief/agent-loop.md#исполнитель — a new shell for each command
 * spec: brief/agent-loop.md#секреты-маскирование-и-вызовы-с-секретом — a secret goes into a command as a variable of
 *       its environment, never into its text; the call is a card with the secrets and the command, the output masked
 * ref: references/hermes-agent/tools/mcp_tool_config.py@e96221fa:L199-L246 (_build_safe_env) — a credential reaches a
 *      child process through its own environment only; here per call, by name, after the owner's card
 */
final class RunCommandTool extends SandboxTool implements GrantKeyed, \OpenCCK\App\Agent\Tool\WideGrant, \OpenCCK\App\Agent\Tool\PreparesCall, \OpenCCK\App\Agent\Tool\ReadsOutside, \OpenCCK\App\Agent\Tool\HeadAndTail, \OpenCCK\App\Agent\Tool\StartsInShellFolder {
    public const NAME = 'run_command';

    /** @param positive-int $defaultTimeout seconds when the model gives none (AGENT_TOOL_TIMEOUT) */
    /** variables a command may take secrets in: one call, a few */
    private const SECRETS_MAX = 8;
    private const VARIABLE = '~^[A-Z_][A-Z0-9_]{0,63}$~';

    private ?\OpenCCK\App\Agent\Sandbox\SandboxEnv $env = null;
    /** @var (\Closure(string, ToolContext): ?string)|null */
    private ?\Closure $secret = null;
    private ?\OpenCCK\App\Agent\Sandbox\CommitIdentity $identity = null;

    /** @param positive-int $defaultTimeout seconds when the model gives none (AGENT_TOOL_TIMEOUT) */
    public function __construct(Sandbox $sandbox, private readonly int $defaultTimeout) {
        parent::__construct($sandbox);
    }

    /** spec: brief/client-app.md#автор-коммитов-участника */
    public function useIdentity(\OpenCCK\App\Agent\Sandbox\SandboxEnv $env, \OpenCCK\App\Agent\Sandbox\CommitIdentity $identity): void {
        $this->env = $env;
        $this->identity = $identity;
    }

    /**
     * Secrets for commands: the value of a name for the caller, from their own secrets and the wider layers of the
     * context they inherit.
     *
     * @param \Closure(string, ToolContext): ?string $secret
     */
    public function useSecrets(\OpenCCK\App\Agent\Sandbox\SandboxEnv $env, \Closure $secret): void {
        $this->env = $env;
        $this->secret = $secret;
    }

    /** spec: brief/agent-loop.md#запуск-начатый-внешними-данными — a kept result may hold outside data */
    public function readsOutside(array $args): bool {
        return \OpenCCK\App\Agent\Tool\ResultFiles::mentionedIn(Args::string($args, 'command') ?? '')
            || \OpenCCK\App\Agent\Tool\ResultFiles::covers(Args::string($args, 'cwd') ?? '');
    }

    private ?\OpenCCK\App\Agent\Sandbox\BackgroundCommands $background = null;

    /** spec: brief/agent-loop.md#фоновые-команды */
    public function useBackground(\OpenCCK\App\Agent\Sandbox\BackgroundCommands $background): void {
        $this->background = $background;
    }

    private ?\OpenCCK\App\Agent\Shell\ShellFolders $shell = null;

    /** spec: brief/connections.md#текущий-каталог-оболочки */
    public function useShellFolders(\OpenCCK\App\Agent\Shell\ShellFolders $shell): void {
        $this->shell = $shell;
    }

    public function startIn(array $args, \OpenCCK\Domain\Entity\Member $member, \OpenCCK\Domain\Agent\MemberPolicy $policy, int $conversationId): array {
        if (trim(Args::string($args, 'cwd') ?? '') !== '') {
            return $args;
        }
        $holder = $policy->holder ?? $member->id;
        $holder = self::inAgentOwnersArea($args) || ($holder === self::AGENT_OWNERS_AREA && $member->isAgentOwner()) ? self::AGENT_OWNERS_AREA : ($holder === self::AGENT_OWNERS_AREA ? $member->id : $holder);
        $folder = $this->shell?->start(self::shellKey($conversationId, $member->id, $holder), '.');
        return $folder === null ? $args : ['cwd' => $folder] + $args;
    }

    private static function shellKey(int $conversationId, int $memberId, int $holder): \OpenCCK\Domain\Agent\ShellKey {
        return new \OpenCCK\Domain\Agent\ShellKey($conversationId, $memberId, \OpenCCK\Domain\Agent\ShellKey::SANDBOX, $holder, 'bash');
    }

    /** What the model is told of the folder the command ran and ended in. */
    private function folderLine(ToolContext $context, int $holder, string $cwd, \OpenCCK\App\Agent\Sandbox\CommandOutcome $outcome): string {
        if ($this->shell === null) {
            return '';
        }
        $key = self::shellKey($context->conversationId, $context->member->id, $holder);
        $started = rtrim($cwd, '/');
        $started = $started === '' ? '.' : $started;
        return $outcome->folderGone
            ? ($started === '.' ? '' : $this->shell->lost($key, $started))
            : $this->shell->ended($key, '.', $started, $outcome->folder, $outcome->folderOut);
    }

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.run_command.vypolnyaet_komandu_bash_v_tvoem')
            . t('tool.run_command.php_s_composer_python3_node')
            . t('tool.run_command.sohranyayutsya_vyvod_kod_vyhoda_stdout'), [
            'type' => 'object',
            'properties' => [
                'area' => self::areaProperty(),
                'command' => ['type' => 'string', 'maxLength' => 10000],
                'cwd' => ['type' => 'string', 'maxLength' => 4096, 'description' => t('tool.run_command.katalog_po_umolchaniyu_rabochiy')],
                'timeout' => ['type' => 'integer', 'minimum' => 1, 'maximum' => \OpenCCK\App\Agent\Sandbox\BackgroundCommands::LIFE_MAX, 'description' => t('tool.run_command.sekundy')],
                // spec: brief/agent-loop.md#фоновые-команды
                'background' => ['type' => 'boolean', 'description' => t('tool.run_command.background')],
                'secrets' => ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'maxLength' => 64], 'description' => t('tool.run_command.secrets')],
            ],
            'required' => ['command'],
            'additionalProperties' => false,
        ]);
    }

    /** @param array<string, mixed> $args */
    private function ownDanger(array $args): DangerClass {
        // a command with a secret can send it anywhere: always the owner's card
        return self::secretsOf($args) !== [] ? DangerClass::Irreversible : $this->classify($args)->danger;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, string> variable => name of the secret
     */
    private static function secretsOf(array $args): array {
        $found = [];
        /** @psalm-suppress MixedAssignment the arguments come from the model; each value is checked below */
        $given = $args['secrets'] ?? null;
        if (is_array($given)) {
            /** @psalm-suppress MixedAssignment */
            foreach ($given as $variable => $name) {
                if (is_string($name) && $name !== '') {
                    $found[(string) $variable] = $name;
                }
            }
        }
        return $found;
    }

    /** @param array<string, mixed> $args */
    private function ownGrantKey(array $args): ?string {
        $secrets = self::secretsOf($args);
        if ($secrets !== []) {
            // spec: brief/agent-loop.md#разрешения-навсегда — a grant for these secrets in this exact command
            $names = array_values(array_unique($secrets));
            sort($names);
            return 'cmd-secret:' . implode(',', $names) . ' ' . substr(hash('sha256', trim(Args::string($args, 'command') ?? '')), 0, 16);
        }
        $found = $this->classify($args);
        // spec: brief/agent-loop.md#разрешения-навсегда — a command that has no key of its own is granted as this exact text
        return $found->key ?? ($this->danger($args) === \OpenCCK\Domain\Agent\DangerClass::Irreversible
            ? 'cmd:' . substr(hash('sha256', trim(Args::string($args, 'command') ?? '')), 0, 16)
            : null);
    }

    /** @param array<string, mixed> $args */
    private function ownDescribe(array $args): string {
        $secrets = self::secretsOf($args);
        $label = $this->classify($args)->label;
        $asked = Args::int($args, 'timeout');
        if (($args['background'] ?? false) === true || ($asked !== null && $asked > $this->timeout())) {
            // the card says that the command outlives its call; its key is that of the same command
            $label .= ' ' . sprintf(t('tool.run_command.in_background'), intdiv($asked ?? \OpenCCK\App\Agent\Sandbox\BackgroundCommands::LIFE_DEFAULT, 60));
        }
        if ($secrets === []) {
            return $label;
        }
        $pairs = [];
        foreach ($secrets as $variable => $name) {
            $pairs[] = $variable . ' ← ' . $name;
        }
        return sprintf(t('tool.run_command.with_secrets'), $label, implode(', ', $pairs));
    }

    /** @param array<string, mixed> $args */
    private function classify(array $args): Classification {
        return (new OutwardActionClassifier())->classify(Args::string($args, 'command') ?? '');
    }

    public function timeout(): int {
        return 600;
    }

    protected function run(array $args, ToolContext $context, SandboxLimits $limits): ToolResult {
        $secrets = self::secretsOf($args);
        $env = [];
        if ($secrets !== []) {
            $secret = $this->secret;
            if ($secret === null || $this->env === null) {
                return ToolResult::error(t('tool.run_command.secrets_off'));
            }
            if (count($secrets) > self::SECRETS_MAX) {
                return ToolResult::error(sprintf(t('tool.run_command.secrets_many'), self::SECRETS_MAX));
            }
            foreach ($secrets as $variable => $name) {
                if (preg_match(self::VARIABLE, $variable) !== 1) {
                    return ToolResult::error(sprintf(t('tool.run_command.secret_variable'), mb_substr($variable, 0, 64)));
                }
                $value = $secret($name, $context);
                if ($value === null || $value === '') {
                    return ToolResult::error(sprintf(t('tool.run_command.no_secret'), $name) . ' ' . \OpenCCK\App\Service\SecretCommand::hint($context->policy->mcpContext ?? null, $name));
                }
                $env[$variable] = $value;
            }
        }
        $command = Args::string($args, 'command') ?? '';
        $cwd = Args::string($args, 'cwd') ?? '.';
        $asked = Args::int($args, 'timeout');
        $timeout = self::commandSeconds($asked, $this->defaultTimeout, $context);
        // an environment has a bound of its own: what the call asked for goes first
        $author = $this->identity?->env($context->member, $command) ?? [];
        $all = count($env) + count($author) > \OpenCCK\Sandbox\CommandRunner::ENV_MAX ? $env : $env + $author;
        $holder = $this->holder($args, $context);
        // spec: brief/agent-loop.md#фоновые-команды — a command with secrets never outlives its call: what it prints later could
        //       not be masked by the values
        $kept = $secrets === [] ? $this->background : null;
        $wanted = ($args['background'] ?? false) === true;
        if ($wanted && $kept === null) {
            return ToolResult::error(t($secrets === [] ? 'tool.run_command.background_off' : 'tool.run_command.background_secrets'));
        }
        $refused = null;
        if ($kept !== null) {
            $same = $kept->same($context->conversationId, $holder, $command, $cwd);
            if ($same !== null) {
                return ToolResult::error(sprintf(t('tool.run_command.already_running'), $same->id));
            }
            $refused = $kept->refusal($context);
            if ($wanted && $refused !== null) {
                return ToolResult::error($refused);
            }
            // ref: references/hermes-agent/tools/terminal_tool.py@e96221fa:L1247-L1252, L1318-L1335 (_PROMOTED_NOTE,
            //      _plan_execution) — a wish above the limit is no refusal: the command goes on, tracked, and the model is told
            //      not to start it again; here it is waited for first, as long as the call may
            // ref: references/kimi-code/packages/agent-core-v2/src/agent/tools/os/bash/bashTool.ts@a6ac07d:L96-L98
            //      (autoBackgroundOnTimeout) — a command at its term goes to the background; one given a short term of its own
            //      is stopped here
            $detach = $refused === null && ($wanted || $asked === null || $asked > $timeout);
            $life = \OpenCCK\App\Agent\Sandbox\BackgroundCommands::life($asked, $context);
            $outcome = $kept->exec($context, $holder, $limits, $command, $cwd, $wanted ? min(self::FIRST_LOOK, $timeout) : $timeout, $all, $detach, $life);
            if ($outcome->detached) {
                $row = $kept->adopt($context, $holder, $command, $cwd, $life, $outcome->durationMs);
                return new ToolResult(implode("\n\n", [$kept->goesOn($row), ...self::streams($outcome->stdout, $outcome->stderr)]), false, \OpenCCK\App\Agent\Step\StepDetail::command(
                    \OpenCCK\App\Agent\Step\StepDetail::scopeOf($holder),
                    $command,
                    0,
                    rtrim($outcome->stdout . $outcome->stderr, "\n"),
                ));
            }
        } else {
            $outcome = $all === [] || $this->env === null
                ? $this->sandbox->exec($holder, $limits, $context->callId, $command, $cwd, $timeout, $context->cancellation)
                : $this->env->execEnv($holder, $limits, $context->callId, $command, $cwd, $timeout, $all, $context->cancellation);
        }
        // the values put in are masked whatever their length: the command may print them
        $values = array_values($env);
        usort($values, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        $hide = static fn(string $text): string => $values === [] ? $text : str_replace($values, '***', $text);
        $folder = $this->folderLine($context, $holder, $cwd, $outcome);
        // above the output: what a command prints cannot pass for a line of ours
        $parts = [($folder === '' ? '' : $folder . "\n") . sprintf(t('tool.run_command.kod_vyhoda'), $outcome->exitCode), ...self::streams($hide($outcome->stdout), $hide($outcome->stderr))];
        if ($outcome->timedOut) {
            $parts[] = self::timedOutNote($asked, $timeout, $context) . ($refused === null ? '' : ' ' . $refused);
        }
        if ($outcome->overQuota) {
            $parts[] = t('tool.run_command.rabochiy_katalog_prevysil_limit_osvobodi');
        }
        if (preg_match(self::COUNTS_HOST, $command) === 1) {
            $parts[] = t('tool.run_command.host_numbers');
        }
        return new ToolResult(implode("\n\n", $parts), $outcome->exitCode !== 0 || $outcome->timedOut, \OpenCCK\App\Agent\Step\StepDetail::command(
            \OpenCCK\App\Agent\Step\StepDetail::scopeOf($this->holder($args, $context)),
            $command,
            $outcome->exitCode,
            rtrim($hide($outcome->stdout), "\n") . ($outcome->stdout !== '' && $outcome->stderr !== '' ? "\n" : '') . $hide($outcome->stderr),
        ));
    }

    /**
     * Commands that count the memory and the cores of the server, not those of the container the sandbox lives in.
     *
     * spec: brief/agent-loop.md#ресурсы-сервера-и-песочницы
     */
    private const COUNTS_HOST = '~(?:^|[\n;|&(`])\s*(?:free|nproc|lscpu)(?![\w.-])|/proc/(?:meminfo|cpuinfo)\b~';

    /** seconds a command asked for the background is watched: a mistake in it shows at once */
    private const FIRST_LOOK = 5;

    /** @return list<string> what the command printed, each stream under its name */
    private static function streams(string $stdout, string $stderr): array {
        $parts = [];
        foreach (['stdout' => $stdout, 'stderr' => $stderr] as $name => $text) {
            if ($text !== '') {
                $parts[] = $name . ":\n" . rtrim($text, "\n");
            }
        }
        return $parts;
    }

    public function grantKey(array $args): ?string {
        return self::areaGrant($args, $this->ownGrantKey($args), self::NAME);
    }

    /** A run of one script of a folder: an interpreter or none, the file, plain arguments — no shell around it. */
    private const SCRIPT = '~^\s*(?:(?:bash|sh|python3?|node|php|ruby)\s+)?((?:\./)?[A-Za-z0-9_][A-Za-z0-9_./-]*\.(?:sh|py|js|mjs|cjs|php|rb))((?:\s+[A-Za-z0-9_@%+=:,./-]+)*)\s*$~';
    private ?\OpenCCK\App\Agent\Grants\RepoFolders $folders = null;

    /** spec: brief/agent-loop.md#разрешение-на-папку-скриптов */
    public function useFolders(\OpenCCK\App\Agent\Grants\RepoFolders $folders): void {
        $this->folders = $folders;
    }

    /**
     * A command that needs a grant and runs one script of a repository gets the repository of that script: the card
     * offers the grant of its folder, and a saved one is checked against the remote branch.
     *
     * spec: brief/agent-loop.md#разрешение-на-папку-скриптов
     */
    public function prepare(array $args, \OpenCCK\Domain\Entity\Member $member, \OpenCCK\Domain\Agent\MemberPolicy $policy, \Amp\Cancellation $cancellation): array {
        unset($args['folder']);
        $path = self::scriptOf($args);
        $limits = $policy->sandbox;
        if ($this->folders === null || $path === null || $limits === null || self::inAgentOwnersArea($args) || $this->danger($args) !== DangerClass::Irreversible) {
            return $args;
        }
        $holder = $policy->holder ?? $member->id;
        $holder = $holder === self::AGENT_OWNERS_AREA && !$member->isAgentOwner() ? $member->id : $holder;
        $folder = $this->folders->locate($holder, $limits, $path, 'prepare', $cancellation);
        return $folder === null ? $args : $args + ['folder' => $folder];
    }

    /**
     * The path of the script a command runs, from the folder of the run; null — not one plain script.
     *
     * @param array<string, mixed> $args
     */
    public static function scriptOf(array $args): ?string {
        if (preg_match(self::SCRIPT, Args::string($args, 'command') ?? '', $m) !== 1) {
            return null;
        }
        $cwd = trim(Args::string($args, 'cwd') ?? '');
        return \OpenCCK\App\Agent\Grants\RepoFolders::plain(($cwd === '' || $cwd === '.' ? '' : rtrim($cwd, '/') . '/') . $m[1]);
    }

    public function wideGrant(array $args): ?array {
        $folder = \OpenCCK\App\Agent\Grants\RepoFolders::given($args['folder'] ?? null);
        if ($folder === null || $folder['path'] !== self::scriptOf($args)) {
            return null;
        }
        $names = array_values(array_unique(self::secretsOf($args)));
        sort($names);
        return [
            \OpenCCK\App\Agent\Grants\RepoFolders::key($folder) . ($names === [] ? '' : ' secrets:' . implode(',', $names)),
            \OpenCCK\App\Agent\Grants\RepoFolders::label($folder) . ($names === [] ? '' : ' + ' . implode(', ', $names)),
        ];
    }

    public function describe(array $args): string {
        return self::areaLabel($args, $this->ownDescribe($args));
    }

    public function danger(array $args): DangerClass {
        return self::areaDanger($args, $this->ownDanger($args));
    }
}
