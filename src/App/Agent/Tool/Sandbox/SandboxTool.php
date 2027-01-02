<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Sandbox;

use OpenCCK\App\Agent\Sandbox\Sandbox;
use OpenCCK\App\Agent\Sandbox\SandboxFailure;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\Domain\Agent\SandboxLimits;

use function Mercurius\I18n\t;

/**
 * Common part of the tools that work in the member's sandbox home. Without sandbox limits in the policy the
 * member has no sandbox; a sandbox refusal is a result for the model.
 *
 * spec: brief/agent-loop.md#инструменты — file and command tools run in the sandbox
 */
abstract class SandboxTool implements Tool, \OpenCCK\App\Agent\Tool\PreparesCall {
    /**
     * spec: brief/members.md#контекст-беседы-в-личном-чате — in the shared context of the owners a call without an
     * area works in the root: the area goes into the arguments, so the card and the grant see it as asked
     */
    public function prepare(array $args, \OpenCCK\Domain\Entity\Member $member, \OpenCCK\Domain\Agent\MemberPolicy $policy, \Amp\Cancellation $cancellation): array|string {
        if (!isset($args['area']) && $policy->mcpContext === \OpenCCK\App\Service\ConversationContext::GLOBAL && $member->isAgentOwner()) {
            $args['area'] = 'owners';
        }
        return $args;
    }

    public function __construct(protected readonly Sandbox $sandbox) {}

    public function untrusted(): bool {
        return false;
    }

    public function timeout(): int {
        return 60;
    }

    /** the holder of the owners' area in the sandbox: the root, where every member's folder lies */
    public const AGENT_OWNERS_AREA = 0;

    public function execute(array $args, ToolContext $context): ToolResult {
        $limits = $context->policy?->sandbox;
        if ($limits === null) {
            return ToolResult::error(t('tool.sandbox.pesochnitsa_nedostupna_dlya_uchastnika'));
        }
        // spec: brief/agent-loop.md#раскладка-каталогов — the root is the owners' area: only an owner of the agent works there
        if (self::inAgentOwnersArea($args) && !$context->member->isAgentOwner()) {
            return ToolResult::error(t('tool.sandbox.area_owners_only'));
        }
        try {
            return $this->run($args, $context, $limits);
        } catch (SandboxFailure $e) {
            return ToolResult::error($e->getMessage());
        }
    }

    /** seconds a command is stopped before the limit of its call: the executor ends it, reads what it printed and answers */
    private const COMMAND_MARGIN = 8;
    /** seconds a command may wait for a place among those of its folder (CommandSlots) */
    public const QUEUE_SECONDS = \OpenCCK\Infrastructure\Sandbox\CommandSlots::WAIT;

    /**
     * Seconds a command of this call may run: what was asked or the default, kept under the limit of the call. Cut off
     * from outside, a command took what it had printed with it.
     *
     * spec: brief/agent-loop.md#лимиты
     * ref: references/hermes-agent/tools/terminal_tool.py@e96221fa:L1247-L1252, L1319-L1335 — a command that asks for more
     *      than the limit goes to the background there; here it is stopped with its output, and the model is told
     * @return positive-int
     */
    protected static function commandSeconds(?int $asked, int $default, ToolContext $context): int {
        $seconds = max(1, $asked ?? $default);
        $limit = $context->seconds;
        return $limit === null ? $seconds : min($seconds, max(1, $limit - min(self::COMMAND_MARGIN, intdiv($limit, 2))));
    }

    /** What the model is told of a command stopped after $given seconds. */
    protected static function timedOutNote(?int $asked, int $given, ToolContext $context): string {
        $above = $asked !== null && $context->seconds !== null && $asked > $context->seconds;
        return sprintf(t('tool.run_command.komanda_ne_ulozhilas_v_otvedennoe'), $given) . ($above ? ' ' . sprintf(t('tool.run_command.timeout_above_limit'), $asked) : '');
    }

    /** @param array<string, mixed> $args */
    protected static function inAgentOwnersArea(array $args): bool {
        return ($args['area'] ?? null) === 'owners';
    }

    /**
     * Whose folder the call works in: the owners' area or the caller's own. Only for the sandbox: grants, secrets and
     * approvals stay the caller's.
     *
     * @param array<string, mixed> $args
     */
    protected function holder(array $args, ToolContext $context): int {
        return self::inAgentOwnersArea($args) ? self::AGENT_OWNERS_AREA : self::holderOf($context);
    }

    /**
     * The folder of the run: its context's — the root, the member's, the project's by its own user; without a context,
     * the caller's own. For every part of the app that keeps or reads a file of a run.
     *
     * spec: brief/agent-loop.md#папка-контекста
     */
    public static function holderOf(ToolContext $context): int {
        $holder = $context->policy->holder ?? $context->member->id;
        // the root is only an owner's, whatever a policy says
        return $holder === self::AGENT_OWNERS_AREA && !$context->member->isAgentOwner() ? $context->member->id : $holder;
    }

    /**
     * A grant in the owners' area is a grant there only: neither a grant of any call of the tool, nor of a job or a
     * project, nor one given in one's own folder reaches the root.
     *
     * spec: brief/agent-loop.md#разрешения-навсегда
     *
     * @param array<string, mixed> $args
     */
    protected static function areaGrant(array $args, ?string $key, string $tool): ?string {
        return self::inAgentOwnersArea($args) ? \OpenCCK\App\Agent\GrantKeys::AGENT_OWNERS_SCOPE . ($key ?? 'tool:' . $tool) : $key;
    }

    /**
     * The card says the call works in the owners' area.
     *
     * @param array<string, mixed> $args
     */
    protected static function areaLabel(array $args, string $label): string {
        return self::inAgentOwnersArea($args) ? t('tool.sandbox.in_owners_area') . ' ' . $label : $label;
    }

    /**
     * A change in the owners' area reaches every member's folder: it waits for the card of an owner, a read stays a read.
     *
     * @param array<string, mixed> $args
     */
    protected static function areaDanger(array $args, \OpenCCK\Domain\Agent\DangerClass $danger): \OpenCCK\Domain\Agent\DangerClass {
        return self::inAgentOwnersArea($args) && $danger === \OpenCCK\Domain\Agent\DangerClass::Write ? \OpenCCK\Domain\Agent\DangerClass::Irreversible : $danger;
    }

    /** @param array<string, mixed> $args whether a call works in the owners' area */
    public static function worksInAgentOwnersArea(array $args): bool {
        return self::inAgentOwnersArea($args);
    }

    /** @return array<string, mixed> the argument of the tools that may work in the owners' area */
    protected static function areaProperty(): array {
        return ['type' => 'string', 'enum' => ['own', 'owners'], 'description' => t('tool.sandbox.area')];
    }

    /**
     * @param array<string, mixed> $args
     * @throws SandboxFailure
     */
    abstract protected function run(array $args, ToolContext $context, SandboxLimits $limits): ToolResult;
}
