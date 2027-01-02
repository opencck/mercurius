<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Machines;

use Amp\Cancellation;
use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Step\FileBefore;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\ChecksBeforeApproval;
use OpenCCK\App\Agent\Tool\DecidedByMember;
use OpenCCK\App\Agent\Tool\Files\WriteFileTool;
use OpenCCK\App\Agent\Tool\GrantKeyed;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Agent\Tool\NeedsMachine;
use OpenCCK\App\Agent\Tool\PreparesCall;
use OpenCCK\App\Agent\Tool\ReadsOutside;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Agent\Tool\WideGrant;
use OpenCCK\App\Machine\MachineFailure;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\App\Machine\MachinePaths;
use OpenCCK\App\Machine\MachineTarget;
use OpenCCK\App\Machine\MachineWrites;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\MemberRepository;
use OpenCCK\TextEdit\Edit;
use OpenCCK\TextEdit\EditFailure;
use OpenCCK\TextEdit\EditWords;
use OpenCCK\TextEdit\TextEdit;

use function Amp\File\write;
use function Mercurius\I18n\t;

/**
 * Edits of a text file on a connected machine: read here, edited here, put back only when the file there is still the one that
 * was read. A file that may be read without a card is read before it, so a miss is told at once and the card names the lines;
 * a file with secrets and a file of another member's machine are read after their card.
 *
 * spec: brief/connections.md#запись-содержимого-и-точечная-правка
 * ref: references/hermes-agent/tools/file_tools.py@e96221fa:L1197-L1240 (PATCH_SCHEMA) — old_string, new_string,
 *      replace_all; here several edits in a call, all of them or none
 */
final class MachineEditTool implements Tool, GrantKeyed, WideGrant, PreparesCall, ChecksBeforeApproval, DecidedByMember, ReadsOutside, NeedsMachine, ChangesMachine {
    public const NAME = 'machine_edit';

    public function __construct(
        private readonly MachineWrites $writes,
        private readonly MachineTarget $target,
        private readonly MachineHub $hub,
        private readonly MemberRepository $members,
    ) {}

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.machine_edit.about'), [
            'type' => 'object',
            'properties' => [
                'machine' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'description' => t('tool.machine_run.machine')],
                'path' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 1024, 'description' => t('tool.machine_file.path')],
                'edits' => ['type' => 'array', 'minItems' => 1, 'maxItems' => Edit::COUNT_MAX, 'items' => WriteFileTool::editSchema()],
            ],
            'required' => ['machine', 'path', 'edits'],
            'additionalProperties' => false,
        ]);
    }

    public function available(): bool {
        return $this->hub->reachableMachineIds() !== [];
    }

    public function prepare(array $args, Member $member, MemberPolicy $policy, Cancellation $cancellation): array|string {
        $edits = Edit::listFrom($args['edits'] ?? null);
        if (is_string($edits)) {
            return t($edits);
        }
        $fixed = $this->target->fix($args, Args::string($args, 'machine') ?? '', $member, $policy, $cancellation);
        $whole = is_string($fixed) ? $fixed : MachineTarget::anchor($fixed, 'path', false);
        if (is_string($whole)) {
            return $whole;
        }
        if (($whole['machine_expects'] ?? false) !== true) {
            return sprintf(t('tool.machine_edit.old_client'), Args::string($whole, 'machine_name') ?? '', Args::int($whole, 'machine_id') ?? 0);
        }
        $marks = $this->writes->inFolder($whole, $cancellation) ? ['machine_in_folder' => true] : [];
        $machine = MachineWrites::readable($whole) ? $this->writes->machine($whole) : null;
        if ($machine !== null) {
            try {
                $text = $this->read($machine, $whole, $member->id, null, $cancellation);
                $marks['machine_expect'] = hash('sha256', $text);
                $done = TextEdit::apply($text, $edits);
                $marks += $done->changed ? ['machine_spots' => $done->spots] : ['machine_noop' => true];
            } catch (MachineFailure $e) {
                return SecretMasker::mask($e->getMessage());
            } catch (EditFailure $e) {
                // what the file holds is told after the bans, not here: these arguments are kept and shown
                $marks['machine_miss'] = ['index' => $e->index, 'why' => $e->why->value, 'count' => $e->count];
            }
        }
        return $marks + $whole;
    }

    /** A miss needs no card: nobody has anything to decide. */
    public function refuseEarly(array $args, ToolContext $context): ?ToolResult {
        $edits = Edit::listFrom($args['edits'] ?? null);
        $machine = isset($args['machine_miss']) && MachineWrites::readable($args) ? $this->writes->machine($args) : null;
        if ($machine === null || is_string($edits)) {
            return null;
        }
        $path = Args::string($args, 'path') ?? '';
        try {
            TextEdit::apply($this->read($machine, $args, $context->member->id, $context->runId, $context->cancellation), $edits);
            return ToolResult::error(sprintf(t('tool.machine_edit.changed'), $path));
        } catch (EditFailure $e) {
            return ToolResult::error(SecretMasker::mask(EditWords::failure($e, $path)));
        } catch (MachineFailure $e) {
            return ToolResult::error(SecretMasker::mask($e->getMessage()));
        }
    }

    public function danger(array $args): DangerClass {
        return ($args['machine_noop'] ?? false) === true ? DangerClass::Read : DangerClass::Irreversible;
    }

    public function grantKey(array $args): ?string {
        return $this->danger($args) === DangerClass::Read ? null : MachineWrites::key($args, 'edit');
    }

    public function wideGrant(array $args): ?array {
        return MachineWrites::wide($args, 'edit');
    }

    public function describe(array $args): string {
        return MachineWrites::cardOfEdits($args);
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
        $path = Args::string($args, 'path') ?? '';
        if (($args['machine_noop'] ?? false) === true) {
            return ToolResult::ok(sprintf(t('edit.noop'), $path));
        }
        $machine = $this->writes->machine($args);
        $edits = Edit::listFrom($args['edits'] ?? null);
        if ($machine === null || is_string($edits)) {
            return ToolResult::error(is_string($edits) ? t($edits) : sprintf(t('tool.machine_run.not_found'), Args::string($args, 'machine') ?? ''));
        }
        // a "never" place is not read either until its card allows it
        $refused = $this->writes->refusedNever($machine, $args, 'edit', $context);
        if ($refused !== null) {
            return $refused;
        }
        $secret = MachinePaths::secret($path);
        try {
            $text = $this->read($machine, $args, $context->member->id, $context->runId, $context->cancellation);
            $sum = hash('sha256', $text);
            if ($sum !== (Args::string($args, 'machine_expect') ?? $sum)) {
                return ToolResult::error(sprintf(t('tool.machine_edit.changed'), $path));
            }
            $done = TextEdit::apply($text, $edits);
        } catch (MachineFailure $e) {
            return ToolResult::error(SecretMasker::mask($e->getMessage()));
        } catch (EditFailure $e) {
            return ToolResult::error(SecretMasker::mask(EditWords::failure($e, $path, !$secret)) . ($secret ? ' ' . t('tool.machine_edit.no_hint') : ''));
        }
        if (!$done->changed) {
            return ToolResult::ok(sprintf(t('edit.noop'), $path));
        }
        return $this->writes->deliver(
            $machine,
            $args,
            'edit',
            static fn(string $local) => write($local, $done->text),
            static fn(int $size): string => EditWords::done($done->spots, true, $path),
            new FileBefore(true, $text),
            $sum,
            $context,
        );
    }

    /**
     * @param array<string, mixed> $args
     * @throws MachineFailure
     */
    private function read(Machine $machine, array $args, int $member, ?int $run, Cancellation $cancellation): string {
        $path = Args::string($args, 'path') ?? '';
        $large = sprintf(t('edit.too_large'), $path, 1);
        try {
            return $this->writes->read($machine, $path, MachineWrites::EDIT_MAX, $large, $member, $run, $cancellation);
        } catch (MachineFailure $e) {
            throw $e->getMessage() === $large ? $e : new MachineFailure(sprintf(t('tool.machine_edit.no_file'), $path, $e->getMessage()), $e->refused);
        }
    }
}
