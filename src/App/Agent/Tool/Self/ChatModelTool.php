<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Self;

use DomainException;
use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Model\ReasoningEfforts;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Service\ChatChoices;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Repository\ConversationRepository;

use function Mercurius\I18n\t;

/**
 * The model and the thinking effort of this chat in words: show what leads the chat and what can be chosen, choose a
 * model or an effort, or give the choice back ("auto"). The choice is the member's who asks: without the permission
 * models nothing changes.
 *
 * spec: brief/models.md#команды-model-и-effort
 */
final class ChatModelTool implements Tool {
    public const NAME = 'chat_model';

    public function __construct(
        private readonly ChatChoices $choices,
        private readonly ConversationRepository $conversations,
    ) {}

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.chat_model.about'), [
            'type' => 'object',
            'properties' => [
                'action' => ['type' => 'string', 'enum' => ['show', 'set']],
                'model' => ['type' => 'string', 'maxLength' => 200, 'description' => t('tool.chat_model.model')],
                'effort' => ['type' => 'string', 'enum' => [...ReasoningEfforts::LEVELS, ChatChoices::AUTO], 'description' => t('tool.chat_model.effort')],
                // spec: brief/models.md#модель-чата-по-категориям
                'category' => ['type' => 'string', 'enum' => [\OpenCCK\App\Agent\Model\ChatModels::TEXT, ...\OpenCCK\App\Agent\Model\ChatModels::OTHER], 'description' => t('tool.chat_model.category')],
            ],
            'required' => ['action'],
            'additionalProperties' => false,
        ]);
    }

    public function danger(array $args): DangerClass {
        return Args::string($args, 'action') === 'set' ? DangerClass::Write : DangerClass::Read;
    }

    public function untrusted(): bool {
        return false;
    }

    public function timeout(): int {
        return 15;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        $meta = $this->conversations->meta($context->conversationId);
        if ($meta === null) {
            return ToolResult::error(t('tool.chat_model.no_chat'));
        }
        if (!ChatChoices::may($context->member)) {
            return ToolResult::error(t('chat_choice.no_right'));
        }
        $place = [$meta->messenger, $meta->chatId, $meta->threadId];
        if (Args::string($args, 'action') !== 'set') {
            return new ToolResult($this->choices->show(...$place));
        }
        $model = Args::string($args, 'model');
        $effort = Args::string($args, 'effort');
        if ($model === null && $effort === null) {
            return ToolResult::error(t('tool.chat_model.nothing'));
        }
        try {
            $category = Args::string($args, 'category') ?? \OpenCCK\App\Agent\Model\ChatModels::TEXT;
            if ($model !== null && $category !== \OpenCCK\App\Agent\Model\ChatModels::TEXT) {
                $this->choices->chooseIn($context->member, $category, $place[0], $place[1], $place[2], $model);
            } elseif ($model !== null) {
                $this->choices->chooseModel($context->member, $place[0], $place[1], $place[2], $model);
            }
            if ($effort !== null) {
                $this->choices->chooseEffort($context->member, $place[0], $place[1], $place[2], $effort);
            }
        } catch (DomainException $e) {
            return ToolResult::error($e->getMessage() . "\n\n" . $this->choices->show(...$place));
        }
        return new ToolResult(t('tool.chat_model.done') . "\n\n" . $this->choices->show(...$place));
    }
}
