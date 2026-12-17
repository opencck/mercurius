<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Files;

use Amp\Cancellation;
use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Media\AttachmentIntake;
use OpenCCK\App\Agent\Sandbox\Sandbox;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\ExactGrantOnly;
use OpenCCK\App\Agent\Tool\Available;
use OpenCCK\App\Agent\Tool\DecidedByMember;
use OpenCCK\App\Agent\Tool\GrantKeyed;
use OpenCCK\App\Agent\Tool\Sandbox\SandboxTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Voice\KnownVoices;
use OpenCCK\CommandPolicy\CardText;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\MemberRepository;
use OpenCCK\Infrastructure\Media\VoiceprintService;

use function Mercurius\I18n\t;

/**
 * Known voices of the member: remember a voice from a sample in their folder under a name (their own or of someone
 * they name), list, forget. A voiceprint is biometric data of a person who may not have agreed: remembering is the
 * member's own card each time, with the name and the sample; only in a private chat. A recognised voice is a label in
 * a transcript and gives no rights.
 *
 * spec: brief/internet.md#известные-голоса
 */
final class VoicesTool extends SandboxTool implements GrantKeyed, DecidedByMember, Available, ExactGrantOnly {
    public const NAME = 'voices';

    public function __construct(
        Sandbox $sandbox,
        private readonly KnownVoices $voices,
        private readonly VoiceprintService $service,
        private readonly MemberRepository $members,
    ) {
        parent::__construct($sandbox);
    }

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.voices.about'), [
            'type' => 'object',
            'properties' => [
                'action' => ['type' => 'string', 'enum' => ['list', 'remember', 'forget']],
                'name' => ['type' => 'string', 'maxLength' => KnownVoices::NAME_MAX, 'description' => t('tool.voices.name')],
                'path' => ['type' => 'string', 'maxLength' => 1024, 'description' => t('tool.voices.path')],
            ],
            'required' => ['action'],
            'additionalProperties' => false,
        ]);
    }

    public function available(): bool {
        return $this->voices->enabled();
    }

    public function prepare(array $args, Member $member, MemberPolicy $policy, Cancellation $cancellation): array|string {
        $args = parent::prepare($args, $member, $policy, $cancellation);
        if (is_string($args)) {
            return $args;
        }
        $action = Args::string($args, 'action') ?? '';
        if ($action !== 'list' && trim(Args::string($args, 'name') ?? '') === '') {
            return t('tool.voices.need_name');
        }
        // the names of the people a member knows are theirs: none of it in a group, a project chat or a topic
        if (!self::privateChat($policy)) {
            return t('tool.voices.private_only');
        }
        if ($action === 'remember') {
            if (trim(Args::string($args, 'path') ?? '') === '') {
                return t('tool.voices.need_path');
            }
            if (!$this->service->up()) {
                return t($this->service->off() ? 'tool.voices.off' : 'tool.voices.no_service');
            }
        }
        $args['holder'] = $member->id;
        return $args;
    }

    public function danger(array $args): DangerClass {
        // forgetting too: words heard in a recording could ask for it, and a voice lost needs a new sample
        return match (Args::string($args, 'action')) {
            'remember', 'forget' => DangerClass::Irreversible,
            default => DangerClass::Read,
        };
    }

    /** The member's private chat: their own context or the shared one of the agent owners. */
    public static function privateChat(?MemberPolicy $policy): bool {
        $context = $policy->mcpContext ?? '';
        return str_starts_with($context, 'member:') || $context === \OpenCCK\Domain\Agent\WorkContext::GLOBAL;
    }

    /** The member's grant for good of this action ({@see ExactGrantOnly}): remembering voices, or forgetting them. */
    public function grantKey(array $args): string {
        return \OpenCCK\App\Agent\GrantKeys::VOICE . (Args::string($args, 'action') === 'forget' ? 'forget' : 'remember');
    }

    public function describe(array $args): string {
        $name = CardText::command(Args::string($args, 'name') ?? '');
        return Args::string($args, 'action') === 'forget'
            ? sprintf(t('tool.voices.describe_forget'), $name)
            : sprintf(t('tool.voices.describe'), $name, CardText::command(Args::string($args, 'path') ?? ''));
    }

    public function decider(array $args): ?Member {
        $holder = Args::int($args, 'holder');
        return $holder === null ? null : $this->members->find($holder);
    }

    public function timeout(): int {
        return 300;
    }

    protected function run(array $args, ToolContext $context, SandboxLimits $limits): ToolResult {
        $member = $context->member->id;
        $name = trim(Args::string($args, 'name') ?? '');
        switch (Args::string($args, 'action')) {
            case 'list':
                $voices = $this->voices->names($member);
                if ($voices === []) {
                    return ToolResult::ok(t('tool.voices.none'));
                }
                return ToolResult::ok(t('tool.voices.list') . "\n" . implode("\n", array_map(
                    static fn(array $v): string => sprintf('- %s (%s)%s', $v['name'], sprintf(t('tool.voices.samples'), $v['samples']), $v['current'] ? '' : ' — ' . t('tool.voices.old_model')),
                    $voices,
                )));
            case 'forget':
                return $this->voices->forget($member, $name)
                    ? ToolResult::ok(sprintf(t('tool.voices.forgotten'), $name))
                    : ToolResult::error(sprintf(t('tool.voices.unknown'), $name));
            case 'remember':
                $path = Args::string($args, 'path') ?? '';
                // the member's own folder: a sample of a project's folder is not theirs to give
                $bytes = $this->sandbox->fetch($member, $limits, $path, AttachmentIntake::SANDBOX_MAX, $context->cancellation);
                try {
                    $print = $this->service->embed($bytes, basename(str_replace('\\', '/', $path)), $context->cancellation);
                } catch (\RuntimeException $e) {
                    return ToolResult::error(sprintf(t('tool.voices.failed'), $e->getMessage()));
                }
                if (is_string($print)) {
                    return ToolResult::error(t('tool.voices.sample.' . (in_array($print, ['no_speech', 'too_short', 'several_voices'], true) ? $print : 'unreadable')));
                }
                try {
                    $samples = $this->voices->remember($member, $name, $print[0]);
                } catch (\DomainException $e) {
                    return ToolResult::error($e->getMessage());
                }
                return ToolResult::ok(sprintf(t('tool.voices.remembered'), $name, $samples, KnownVoices::SAMPLES));
            default:
                return ToolResult::error(t('tool.voices.bad_action'));
        }
    }
}
