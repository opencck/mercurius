<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Model;

use Amp\Cancellation;
use Amp\CompositeCancellation;
use Amp\TimeoutCancellation;
use Closure;
use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\LlmClient;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\Message;
use OpenCCK\Domain\Agent\ModelRef;
use OpenCCK\Domain\Repository\ModelCatalogRepository;
use Throwable;

use function Amp\async;
use function Mercurius\I18n\t;

/**
 * Whether each model of the categories and of the fallback list would work if the choice reached it, without a run:
 * statically — its provider is connected, the model is in the catalog, it is not off the choice, a text model calls
 * tools; live, at the owner's word — one short request per model, in parallel, straight to its client: never through
 * the router, whose pauses and fallbacks would hide a dead model.
 *
 * spec: brief/models.md#проверка-цепочки-моделей
 *
 * ref: references/hermes-agent/hermes_cli/fallback_check.py@e96221fa:L1-L6 — static resolution, `--live` one request
 *      per entry that is not retried and never answered by another provider; L24-L26 — the prompt, the cap, the timeout
 */
final class ModelChainCheck {
    private const PROMPT = 'Reply with exactly: OK';
    private const MAX_TOKENS = 512;
    private const TIMEOUT = 30.0;

    /**
     * @param Closure(): list<string> $providers the providers connected now
     * @param array<string, LlmClient> $clients provider => its client
     */
    public function __construct(
        private readonly ModelLists $lists,
        private readonly Closure $providers,
        private readonly ModelCatalogRepository $catalog,
        private readonly array $clients,
        private readonly ?ProviderPauses $pauses = null,
    ) {}

    /**
     * The report: a line per model of each category, then a total. With names, only those models: a new model is tried
     * alone, and one that is in no list is not asked — the agent calls only the models of the categories.
     *
     * @param list<string> $only names provider:model; empty — every model of the lists
     */
    public function run(bool $live, ?Cancellation $cancellation = null, array $only = []): string {
        $rows = [];
        foreach (array_keys(ModelLists::TEXT) as $role) {
            foreach ($this->lists->of($role) as $model) {
                $rows[] = [$role, $model, true];
            }
        }
        foreach ($this->lists->fallback() as $model) {
            $rows[] = [ModelLists::FALLBACK_CATEGORY, $model, true];
        }
        if ($rows === []) {
            return t('model.check.empty');
        }
        $outside = [];
        if ($only !== []) {
            $rows = array_values(array_filter($rows, static fn(array $row): bool => in_array((string) $row[1], $only, true)));
            $listed = array_map(static fn(array $row): string => (string) $row[1], $rows);
            $outside = array_values(array_diff($only, $listed));
        }
        $static = [];
        $ready = [];
        foreach ($rows as [$category, $model, $text]) {
            $verdict = $this->static($model, $text);
            $static[(string) $model] = $verdict;
            if ($verdict === null) {
                $ready[(string) $model] = $model;
            }
        }
        $answers = $live ? $this->live($ready, $cancellation) : [];
        $lines = [$live ? t('model.check.head_live') : t('model.check.head')];
        $bad = 0;
        foreach ($rows as [$category, $model]) {
            $name = (string) $model;
            $verdict = $static[$name] ?? null;
            if ($verdict === null && $live) {
                $verdict = $answers[$name] ?? t('model.check.not_asked');
            }
            if ($verdict !== null && !str_starts_with($verdict, '✓')) {
                $bad++;
            }
            $lines[] = sprintf('- %s: %s — %s', $category, $name, $verdict ?? t('model.check.ready_static'));
        }
        foreach ($outside as $name) {
            $bad++;
            $lines[] = sprintf('- %s — %s', $name, t('model.check.not_listed'));
        }
        $lines[] = $bad === 0 ? t('model.check.all_ready') : sprintf(t('model.check.some_not'), $bad);
        if (!$live) {
            $lines[] = t('model.check.live_hint');
        }
        return implode("\n", $lines);
    }

    /** Why the model would not be called; null — it would. */
    private function static(ModelRef $model, bool $text): ?string {
        if (!in_array($model->provider, ($this->providers)(), true) || !isset($this->clients[$model->provider])) {
            return sprintf(t('model.check.no_provider'), $model->provider);
        }
        $pause = $this->pauses?->blocking($model);
        if ($pause !== null) {
            return sprintf(t('model.check.paused'), $pause['why'], gmdate('Y-m-d H:i', $pause['until']) . ' UTC');
        }
        $info = $this->catalog->find($model);
        if ($info === null) {
            return t('model.check.not_in_catalog');
        }
        if ($text && !$info->supportsTools()) {
            return t('model.check.no_tools');
        }
        return null;
    }

    /**
     * One short request per model, all at once; each with its own deadline.
     *
     * @param array<string, ModelRef> $models
     * @return array<string, string> model => the verdict
     */
    private function live(array $models, ?Cancellation $cancellation): array {
        $futures = [];
        foreach ($models as $name => $model) {
            $futures[] = async(fn() => $this->ask($model, $cancellation));
        }
        // the requests run at once: awaiting them in turn takes as long as the slowest
        $verdicts = [];
        foreach (array_keys($models) as $i => $name) {
            $verdicts[$name] = $this->ask($models[$name], null, $futures[$i]);
        }
        return $verdicts;
    }

    /**
     * The verdict of one model: asked now, or the answer of a request already running.
     *
     * @param ?\Amp\Future<string> $running
     */
    private function ask(ModelRef $model, ?Cancellation $cancellation, ?\Amp\Future $running = null): string {
        if ($running !== null) {
            return $running->await();
        }
        $timeout = new TimeoutCancellation(self::TIMEOUT);
        $started = microtime(true);
        try {
            $answer = $this->clients[$model->provider]->complete(
                new ChatRequest($model->model, [Message::user(self::PROMPT)], maxTokens: self::MAX_TOKENS),
                $cancellation === null ? $timeout : new CompositeCancellation($cancellation, $timeout),
            );
        } catch (LlmException $e) {
            return sprintf(t('model.check.failed'), $e->kind->value, mb_substr($e->getMessage(), 0, 160));
        } catch (Throwable $e) {
            return sprintf(t('model.check.failed'), 'timeout', (new \ReflectionClass($e))->getShortName());
        }
        $ms = (int) round((microtime(true) - $started) * 1000.0);
        if (trim($answer->text) === '' && $answer->toolCalls === []) {
            return sprintf(t('model.check.empty_answer'), $ms);
        }
        return sprintf(t('model.check.answered'), $ms);
    }
}
