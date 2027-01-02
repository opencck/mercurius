<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Machines;

use Amp\Cancellation;
use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\DecidedByMember;
use OpenCCK\App\Agent\Tool\GrantKeyed;
use OpenCCK\App\Agent\Tool\NeedsMachine;
use OpenCCK\App\Agent\Tool\PreparesCall;
use OpenCCK\App\Agent\Tool\ReadsOutside;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Agent\Tool\WideGrant;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\App\Machine\MachineTarget;
use OpenCCK\App\Machine\MachineWrites;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\MemberRepository;

use function Mercurius\I18n\t;

/**
 * A text of the call as a file on a connected machine: no file of the sandbox in between and no command that carries it.
 *
 * spec: brief/connections.md#запись-содержимого-и-точечная-правка
 */
final class MachineWriteTool implements Tool, GrantKeyed, WideGrant, PreparesCall, DecidedByMember, ReadsOutside, NeedsMachine, ChangesMachine {
    public const NAME = 'machine_write';

    public function __construct(
        private readonly MachineWrites $writes,
        private readonly MachineTarget $target,
        private readonly MachineHub $hub,
        private readonly MemberRepository $members,
    ) {}

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.machine_write.about'), [
            'type' => 'object',
            'properties' => [
                'machine' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'description' => t('tool.machine_run.machine')],
                'path' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 1024, 'description' => t('tool.machine_file.path')],
                'content' => ['type' => 'string', 'description' => t('tool.machine_write.content')],
                'overwrite' => ['type' => 'boolean', 'description' => t('tool.machine_write.overwrite')],
            ],
            'required' => ['machine', 'path', 'content'],
            'additionalProperties' => false,
        ]);
    }

    public function available(): bool {
        return $this->hub->reachableMachineIds() !== [];
    }

    public function prepare(array $args, Member $member, MemberPolicy $policy, Cancellation $cancellation): array|string {
        $fixed = $this->target->fix($args, Args::string($args, 'machine') ?? '', $member, $policy, $cancellation);
        $whole = is_string($fixed) ? $fixed : MachineTarget::anchor($fixed, 'path', false);
        return is_string($whole) ? $whole : $this->writes->prepareText($whole, $cancellation);
    }

    public function danger(array $args): DangerClass {
        return DangerClass::Irreversible;
    }

    public function grantKey(array $args): string {
        return MachineWrites::key($args, 'write');
    }

    public function wideGrant(array $args): ?array {
        return MachineWrites::wide($args, 'write');
    }

    public function describe(array $args): string {
        return MachineWrites::cardOfText($args);
    }

    /** The holder of the machine decides. */
    public function decider(array $args): ?Member {
        $holder = Args::int($args, 'holder');
        return $holder === null ? null : $this->members->find($holder);
    }

    public function readsOutside(array $args): bool {
        return Args::int($args, 'holder') !== Args::int($args, 'caller');
    }

    public function untrusted(): bool {
        return true;
    }

    public function timeout(): int {
        return 300;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        return $this->writes->writeText($args, $context);
    }
}
