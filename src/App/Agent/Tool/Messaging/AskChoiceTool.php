<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Messaging;

use OpenCCK\App\Agent\ChoiceQuestions;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Repository\ConversationRepository;

use function Mercurius\I18n\t;

/**
 * A question with options to the person of the run, in the chat of the run, at a fork where the choice is theirs. The
 * run waits in the call for the answer (ChoiceQuestions); a run with nobody in a chat — a job, an entrance of an API, a
 * subagent, a member that is an agent — gets told to decide itself instead.
 *
 * spec: brief/agent-loop.md#вопрос-с-вариантами
 * ref: references/hermes-agent/tools/clarify_tool.py@e96221fa:L52-L88, L160-L182 (clarify) — options, a recommended
 *      one, several, an open question; not for approving dangerous actions; отступление: один вопрос за вызов
 */
final class AskChoiceTool implements Tool {
    public const NAME = 'ask_choice';

    /**
     * @param list<string> $chatMessengers the messengers with a person in a chat: a question is asked only there
     * @param positive-int $seconds how long the question waits
     */
    public function __construct(
        private readonly ChoiceQuestions $questions,
        private readonly ConversationRepository $conversations,
        private readonly array $chatMessengers,
        private readonly int $seconds = 90,
    ) {}

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.ask_choice.about'), [
            'type' => 'object',
            'properties' => [
                'question' => ['type' => 'string', 'minLength' => 1, 'maxLength' => ChoiceQuestions::QUESTION_MAX, 'description' => t('tool.ask_choice.question')],
                'options' => ['type' => 'array', 'maxItems' => ChoiceQuestions::OPTIONS_MAX, 'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => ChoiceQuestions::OPTION_MAX]],
                'recommended' => ['type' => 'integer', 'minimum' => 1, 'maximum' => ChoiceQuestions::OPTIONS_MAX],
                'multiple' => ['type' => 'boolean'],
            ],
            'required' => ['question'],
            'additionalProperties' => false,
        ]);
    }

    public function danger(array $args): DangerClass {
        return DangerClass::Read;
    }

    public function untrusted(): bool {
        return false;
    }

    public function timeout(): int {
        // the wait for the person and the time to send and close the question
        return max(1, $this->seconds) + 30;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        $meta = $this->conversations->meta($context->conversationId);
        // spec: brief/scheduler.md#вопрос-задания — a run of a job asks a person by job_question, not by deciding itself
        if ($meta !== null && $meta->messenger === \OpenCCK\App\Job\Scheduler::MESSENGER) {
            return ToolResult::error(t('tool.ask_choice.job'));
        }
        if ($meta === null || !in_array($meta->messenger, $this->chatMessengers, true) || $context->member->isAgent()) {
            return ToolResult::error(t('tool.ask_choice.nobody'));
        }
        /** @var mixed $given */
        $given = $args['options'] ?? [];
        $options = is_array($given) ? array_values(array_filter($given, 'is_string')) : [];
        return ToolResult::ok($this->questions->ask(
            $context->conversationId,
            $meta->chatId,
            $meta->threadId === '' ? null : $meta->threadId,
            $context->member,
            Args::string($args, 'question') ?? '',
            $options,
            Args::int($args, 'recommended'),
            ($args['multiple'] ?? false) === true,
            $context->cancellation,
        ));
    }
}
