<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Self;

use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Service\ConversationContexts;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Project\Project;
use OpenCCK\Domain\Repository\ConversationRepository;

use function Mercurius\I18n\t;

/**
 * The context of this private conversation in words: show where it works and what it may switch to, switch it. The
 * run in progress keeps its context; the next message works in the new one.
 *
 * spec: brief/participants.md#контекст-беседы-в-личном-чате
 */
final class ConversationContextTool implements Tool {
    public const NAME = 'conversation_context';

    public function __construct(
        private readonly ConversationContexts $places,
        private readonly ConversationRepository $conversations,
        private readonly ?\OpenCCK\App\Service\EffortCommands $effort = null,
    ) {}

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.conversation_context.about'), [
            'type' => 'object',
            'properties' => [
                'action' => ['type' => 'string', 'enum' => $this->effort === null ? ['show', 'switch'] : ['show', 'switch', 'effort']],
                'target' => ['type' => 'string', 'maxLength' => 100, 'description' => t('tool.conversation_context.target')],
                // spec: brief/models.md#усилие-мышления — the owner overrides the effort of a role in this context in words
                'role' => ['type' => 'string', 'enum' => \OpenCCK\App\Agent\Model\ReasoningEfforts::ROLES, 'description' => t('tool.conversation_context.effort_role')],
                'effort' => ['type' => 'string', 'enum' => [...\OpenCCK\App\Agent\Model\ReasoningEfforts::LEVELS, 'reset'], 'description' => t('tool.conversation_context.effort')],
            ],
            'required' => ['action'],
            'additionalProperties' => false,
        ]);
    }

    public function danger(array $args): DangerClass {
        $action = Args::string($args, 'action');
        return $action === 'switch' || ($action === 'effort' && (Args::string($args, 'effort') ?? '') !== '') ? DangerClass::Write : DangerClass::Read;
    }

    public function untrusted(): bool {
        return false;
    }

    public function timeout(): int {
        return 15;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        $meta = $this->conversations->meta($context->conversationId);
        if ($meta !== null && $this->effort !== null && Args::string($args, 'action') === 'effort') {
            $effort = Args::string($args, 'effort') ?? '';
            $answer = $effort === ''
                ? ($context->member->isAgentOwner() ? $this->effort->summary($context->member, $meta) : t('effort.owner_only'))
                : $this->effort->set($context->member, $meta, Args::string($args, 'role') ?? '', $effort);
            return new ToolResult($answer, $answer === t('effort.owner_only'));
        }
        if ($meta === null || !ConversationContexts::isPrivate($meta->chatId, $meta->threadId)) {
            return ToolResult::error(t('place.private_only'));
        }
        $sender = $context->member;
        if (Args::string($args, 'action') === 'switch') {
            [$done, $answer] = $this->places->switchTo($sender, $meta->messenger, $meta->chatId, Args::string($args, 'target') ?? '');
            return new ToolResult($done ? $answer . ' ' . t('tool.conversation_context.next') : $answer, !$done);
        }
        $names = array_map(static fn(Project $p): string => $p->name . ' (#' . $p->id . ')', $this->places->choices($sender));
        return new ToolResult(sprintf(t('place.now'), $this->places->of($sender, $meta->messenger, $meta->chatId)->title())
            . "\n" . sprintf(t('tool.conversation_context.choices'), $sender->isAgentOwner() ? 'personal, global' : 'personal', $names === [] ? '—' : implode(', ', $names)));
    }
}
