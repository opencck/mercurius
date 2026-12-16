<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Servers;

use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\GrantKeyed;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Server\ServerConsole;
use OpenCCK\CommandPolicy\CommandClass;
use OpenCCK\CommandPolicy\SshCommandClassifier;
use OpenCCK\Domain\Agent\DangerClass;

use function Mercurius\I18n\t;

/**
 * A command on a server of the registry. Its class decides: a proven read runs at once, a change or a raised privilege
 * waits for the owner's card, a "never" command is refused.
 *
 * spec: brief/servers.md#как-сделано-хранилище-реестр-и-ssh — a read runs at once, a change after confirmation
 */
final class SshRunTool implements Tool, GrantKeyed, \OpenCCK\App\Agent\Tool\WideGrant {
    public const NAME = 'ssh_run';

    public function __construct(private readonly ServerConsole $console) {}

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.ssh_run.vypolnyaet_komandu_na_servere_iz')
            . t('tool.ssh_run.ls_cat_df_docker_ps')
            . t('tool.ssh_run.posle_podtverzhdeniya_vladeltsa_opasnye')
            . t('tool.ssh_run.taymautom_na_servere_stdin_zakryt'), [
            'type' => 'object',
            'properties' => [
                'server' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
                'command' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 5000],
                'timeout' => ['type' => 'integer', 'minimum' => 1, 'maximum' => ServerConsole::TIMEOUT_MAX],
            ],
            'required' => ['server', 'command'],
            'additionalProperties' => false,
        ]);
    }

    public function danger(array $args): DangerClass {
        $class = $this->console->classify(Args::string($args, 'command') ?? '', Args::string($args, 'server'));
        return match ($class->class) {
            CommandClass::READ => DangerClass::Read,
            default => DangerClass::Irreversible,
        };
    }

    /**
     * A change can be granted for good — this exact command on this server, under this version of the policy; raising
     * privileges is asked every time.
     *
     * spec: brief/servers.md#как-сделано-хранилище-реестр-и-ssh — one-off grants as the base of learned preferences; a change of the policy drops
     *       the grants
     */
    /** Every changing command on this server; the "never" list and commands with raised rights stay apart. */
    public function wideGrant(array $args): ?array {
        $command = trim(Args::string($args, 'command') ?? '');
        $server = mb_strtolower(trim(Args::string($args, 'server') ?? ''));
        if ($command === '' || $server === '' || $this->console->classify($command, $server)->class !== CommandClass::CHANGE) {
            return null;
        }
        return ['ssh-any:' . $server, sprintf(t('agent.grants.wide_ssh'), $server)];
    }

    public function grantKey(array $args): ?string {
        $command = trim(Args::string($args, 'command') ?? '');
        $server = mb_strtolower(trim(Args::string($args, 'server') ?? ''));
        if ($command === '' || $server === '') {
            return null;
        }
        // spec: brief/agent-loop.md#владелец-агента-решает-обо-всём — the owner may allow even a command of the "never" list for good; its
        //      key is apart, so the list of grants shows it
        $prefix = match ($this->console->classify($command, $server)->class) {
            CommandClass::CHANGE => 'ssh',
            CommandClass::HARDLINE => rtrim(\OpenCCK\App\Agent\GrantKeys::SSH_HARDLINE, ':'),
            // spec: brief/agent-loop.md#разрешения-навсегда — everything the owner is asked may be allowed for good
            CommandClass::PRIVILEGED => rtrim(\OpenCCK\App\Agent\GrantKeys::SSH_SUDO, ':'),
            default => null,
        };
        return $prefix === null ? null : sprintf('%s:v%d:%s:%s', $prefix, SshCommandClassifier::VERSION, $server, hash('sha256', $command));
    }

    public function describe(array $args): string {
        $class = $this->console->classify(Args::string($args, 'command') ?? '', Args::string($args, 'server'));
        $danger = $class->class === CommandClass::HARDLINE ? sprintf(t('tool.ssh_run.never_warning'), $class->reason) . "
" : '';
        return $danger . sprintf(t('tool.ssh_run.komanda_na_servere'), Args::string($args, 'server') ?? '', \OpenCCK\CommandPolicy\CardText::command(Args::string($args, 'command') ?? ''));
    }

    public function untrusted(): bool {
        return true;
    }

    public function timeout(): int {
        return ServerConsole::TIMEOUT_MAX + 60;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        [$ok, $text] = $this->console->run(
            $context->member,
            $context->runId,
            Args::string($args, 'server') ?? '',
            Args::string($args, 'command') ?? '',
            Args::int($args, 'timeout') ?? 60,
            $context->cancellation,
            $context->approved,
            $context->policy?->mcpContext,
        );
        return new ToolResult($text, !$ok, \OpenCCK\App\Agent\Step\StepDetail::command(\OpenCCK\App\Agent\Step\StepDetail::scopeOfRun($context), Args::string($args, 'command') ?? '', null, $text));
    }
}
