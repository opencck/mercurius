<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Projects;

use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Sandbox\Sandbox;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\Sandbox\SandboxTool;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Job\JobQuestions;
use OpenCCK\App\Job\Scheduler;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Job\JobQuestion;
use OpenCCK\Domain\Repository\ConversationRepository;
use OpenCCK\Domain\Repository\JobRepository;
use Throwable;

use function Mercurius\I18n\t;

/**
 * A run of a job asks a person (ask): the question goes to the place of the job's report, the run finishes what it can
 * without the answer and writes its result. The conversation of that place takes the answer and closes the question
 * (answered).
 *
 * spec: brief/scheduler.md#вопрос-задания
 */
final class JobQuestionTool implements Tool {
    public const NAME = 'job_question';
    private const IMAGE_MAX = 5_000_000;
    private const IMAGE_TYPES = ['png', 'jpg', 'jpeg', 'webp', 'gif'];

    public function __construct(
        private readonly JobQuestions $questions,
        private readonly JobRepository $jobs,
        private readonly ConversationRepository $conversations,
        private readonly ?Sandbox $sandbox = null,
        /** the browser whose tabs a question hands to the place; null — no tabs */
        private readonly ?\OpenCCK\App\Agent\Tool\Web\BrowserTool $browser = null,
    ) {}

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.job_question.about'), [
            'type' => 'object',
            'properties' => [
                'action' => ['type' => 'string', 'enum' => ['ask', 'answered']],
                'text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => JobQuestions::TEXT_MAX, 'description' => t('tool.job_question.text')],
                'then' => ['type' => 'string', 'maxLength' => JobQuestions::THEN_MAX, 'description' => t('tool.job_question.then')],
                'minutes' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 60 * 24 * 30, 'description' => t('tool.job_question.minutes')],
                'run_after' => ['type' => 'boolean', 'description' => t('tool.job_question.run_after')],
                'image' => ['type' => 'string', 'maxLength' => 500, 'description' => t('tool.job_question.image')],
                'id' => ['type' => 'integer', 'minimum' => 1, 'description' => t('tool.job_question.id')],
                'answer' => ['type' => 'string', 'maxLength' => JobQuestions::ANSWER_MAX, 'description' => t('tool.job_question.answer')],
                'run_now' => ['type' => 'boolean'],
                'tabs' => ['type' => 'array', 'maxItems' => 4, 'items' => ['type' => 'string', 'pattern' => \OpenCCK\App\Agent\Tool\Web\BrowserTool::TAB], 'description' => t('tool.job_question.tabs')],
                'profile' => ['type' => 'string', 'pattern' => '^[a-z0-9][a-z0-9_-]{0,31}$', 'description' => t('tool.job_question.profile')],
            ],
            'required' => ['action'],
            'additionalProperties' => false,
        ]);
    }

    public function danger(array $args): DangerClass {
        // the question goes where the job's reports go anyway; closing one lets the job run again
        return DangerClass::Write;
    }

    public function untrusted(): bool {
        return false;
    }

    public function timeout(): int {
        return 60;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        $meta = $this->conversations->meta($context->conversationId);
        if ($meta === null) {
            return ToolResult::error(t('tool.job_create.beseda_ne_naydena'));
        }
        $run = $meta->messenger === Scheduler::MESSENGER && preg_match('~^job-(\d+)-(\d+)$~', $meta->chatId, $m) === 1 ? [(int) $m[1], (int) $m[2]] : null;
        if ((Args::string($args, 'action') ?? '') === 'ask') {
            if ($run === null) {
                return ToolResult::error(t('tool.job_question.ask_in_job'));
            }
            return $this->ask($run[0], $run[1], $args, $context);
        }
        if ($run !== null) {
            return ToolResult::error(t('tool.job_question.answered_in_place'));
        }
        $id = Args::int($args, 'id');
        if ($id === null) {
            return ToolResult::error(t('tool.job_question.id_needed'));
        }
        /** @var mixed $runNow */
        $runNow = $args['run_now'] ?? null;
        $said = $this->questions->answered($context->member, $id, $meta->chatId, $meta->threadId, Args::string($args, 'answer') ?? '', is_bool($runNow) ? $runNow : null);
        return ToolResult::ok($said);
    }

    /** @param array<string, mixed> $args */
    private function ask(int $jobId, int $run, array $args, ToolContext $context): ToolResult {
        $job = $this->jobs->find($jobId);
        $text = trim(Args::string($args, 'text') ?? '');
        if ($job === null || $text === '') {
            return ToolResult::error(t('tool.job_question.text_needed'));
        }
        $image = null;
        $path = trim(Args::string($args, 'image') ?? '');
        if ($path !== '') {
            $image = $this->image($path, $context);
            if (is_string($image)) {
                return ToolResult::error($image);
            }
        }
        // spec: brief/internet.md#вкладки-браузера — the tabs named in the question are handed to the place: marked, they
        //       wait for the person and the conversation of the place works in them
        //       None named — every tab the job holds in the profile goes
        $handed = null;
        /** @var mixed $given */
        $given = $args['tabs'] ?? [];
        $tabs = is_array($given) ? array_values(array_unique(array_filter($given, 'is_string'))) : [];
        if ($tabs !== [] && $this->browser === null) {
            return ToolResult::error(t('tool.job_question.no_browser'));
        }
        if ($this->browser !== null) {
            $where = $this->browser->handoff($context, Args::string($args, 'profile') ?? 'main', $tabs);
            if (is_string($where)) {
                return ToolResult::error($where);
            }
            $handed = $where['tabs'] === [] ? null : ['profile' => $where['profile'], 'tabs' => $where['tabs'], 'ids' => $where['ids']];
        }
        $minutes = Args::int($args, 'minutes') ?? JobQuestions::MINUTES_DEFAULT;
        /** @var mixed $after */
        $after = $args['run_after'] ?? false;
        $asked = $this->questions->ask($job, $run, $text, Args::string($args, 'then') ?? '', max(0, $minutes), $after === true, $image, $handed);
        if (is_string($asked)) {
            return ToolResult::error($asked);
        }
        return ToolResult::ok(sprintf(t('tool.job_question.asked'), $asked->id, $asked->deadline === null ? t('job.question.no_deadline') : sprintf(t('tool.job_question.minutes_left'), $minutes)));
    }

    /** @return array{string, string}|string the name and the bytes of the picture, or why not */
    private function image(string $path, ToolContext $context): array|string {
        $limits = $context->policy?->sandbox;
        if ($this->sandbox === null || $limits === null) {
            return t('tool.job_question.no_sandbox');
        }
        $type = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (!in_array($type, self::IMAGE_TYPES, true)) {
            return t('tool.job_question.not_image');
        }
        try {
            $bytes = $this->sandbox->fetch(SandboxTool::holderOf($context), $limits, $path, self::IMAGE_MAX, $context->cancellation);
        } catch (Throwable $e) {
            return sprintf(t('tool.job_question.image_unread'), $path);
        }
        return [basename($path), $bytes];
    }

    /** The question a job asked: whether it is still open, for the list of jobs. */
    public static function line(?JobQuestion $question): string {
        return $question === null ? '' : ' · ' . sprintf(t('tool.job_question.waits'), $question->id, mb_substr($question->text, 0, 200));
    }
}
