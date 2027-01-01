<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Web;

use Mercurius\Llm\ToolDefinition;
use Mercurius\Search\SearchException;
use Mercurius\Search\SearchProvider;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\ReadsOutside;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\Domain\Agent\DangerClass;

use function Mercurius\I18n\t;

/**
 * Searching the web: the agent picks a provider from the configured ones by what the task needs, or leaves it to the
 * order of SEARCH_PROVIDERS (a failed one hands over to the next); answers are cached for a while. The answer and the
 * pages are untrusted data; to check a fact, open the page with web_read.
 *
 * spec: brief/members.md#решения-владельца-о-правах — search through an interface with pluggable providers
 */
final class WebSearchTool implements Tool, ReadsOutside, \OpenCCK\App\Agent\Tool\Available {
    public const NAME = 'web_search';

    /**
     * @param array<string, SearchProvider> $providers each configured provider by name
     * @param array<string, string> $about what each is good for
     */
    public function __construct(
        private ?SearchProvider $search,
        private array $providers = [],
        private readonly array $about = [],
    ) {}

    /** @var (\Closure(): array{?SearchProvider, array<string, SearchProvider>})|null */
    private ?\Closure $live = null;

    /**
     * From here on the search is taken at each use: the search in order and each provider by name, as the settings
     * are now. The model of the search is the owner's list, and a list changed in the dialog works without a restart.
     *
     * spec: brief/models.md#когда-список-начинает-действовать — the list of the search works at once
     *
     * @param \Closure(): array{?SearchProvider, array<string, SearchProvider>} $live
     */
    public function follow(\Closure $live): void {
        $this->live = $live;
    }

    private function refresh(): void {
        if ($this->live !== null) {
            [$this->search, $this->providers] = ($this->live)();
        }
    }

    /** spec: brief/models.md#пустая-категория-и-провайдер-модели — the search is offered only while there is one to ask */
    public function available(): bool {
        $this->refresh();
        return $this->search !== null;
    }

    private ?\OpenCCK\Domain\Repository\LlmCallRepository $calls = null;
    private ?\OpenCCK\Domain\Repository\RunRepository $runs = null;
    private ?\OpenCCK\App\Agent\Model\CallCost $cost = null;

    /**
     * A search that calls a model (OpenRouter with its web plugin) is a model call of the run: it goes to llm_calls with
     * the run and its tokens into the run's budget.
     *
     * spec: brief/internet.md#как-сделано-поиск-чтение-и-браузер — the spend of web_search in llm_calls and the run budget
     */
    public function useAccounting(\OpenCCK\Domain\Repository\LlmCallRepository $calls, \OpenCCK\Domain\Repository\RunRepository $runs, ?\OpenCCK\App\Agent\Model\CallCost $cost = null): void {
        $this->calls = $calls;
        $this->runs = $runs;
        $this->cost = $cost;
    }

    public function definition(): ToolDefinition {
        $this->refresh();
        $properties = [
            'query' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 500],
            'results' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10],
        ];
        $choice = '';
        if (count($this->providers) > 1) {
            $properties['provider'] = ['type' => 'string', 'enum' => array_keys($this->providers)];
            $choice = t('tool.web_search.provider_kakoy_poisk_vzyat_bez') . implode('; ', array_map(
                fn(string $name): string => $name . ' — ' . ($this->about[$name] ?? ''),
                array_keys($this->providers),
            )) . t('tool.web_search.dlya_prostogo_fakta_hvatit_deshevogo');
        }
        return new ToolDefinition(self::NAME, t('tool.web_search.ischet_v_internete_vozvraschaet_spisok')
            . t('tool.web_search.otvet_poiska_mozhet_oshibatsya_vazhnoe') . $choice, [
            'type' => 'object',
            'properties' => $properties,
            'required' => ['query'],
            'additionalProperties' => false,
        ]);
    }

    public function danger(array $args): DangerClass {
        return DangerClass::Read;
    }

    /** spec: brief/agent-loop.md#внешние-данные-не-тратят-разрешений — search results are written by others */
    public function readsOutside(array $args): bool {
        return true;
    }

    public function untrusted(): bool {
        return true;
    }

    public function timeout(): int {
        return 90;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        $limit = max(1, min(10, Args::int($args, 'results') ?? 5));
        $this->refresh();
        $name = Args::string($args, 'provider');
        $search = $name === null ? $this->search : ($this->providers[$name] ?? null);
        if ($search === null) {
            return ToolResult::error(sprintf(t('tool.web_search.poiska_net_est'), (string) $name, implode(', ', array_keys($this->providers))));
        }
        $started = hrtime(true);
        try {
            $result = $search->search(Args::string($args, 'query') ?? '', $limit, $context->cancellation);
        } catch (SearchException $e) {
            $this->accountFailed($e->spent, $context);
            return ToolResult::error($e->getMessage());
        }
        $this->accountFailed($result->failed, $context);
        if ($result->usage !== null) {
            $this->account($result->provider, $result->usage, $context, intdiv(hrtime(true) - $started, 1_000_000), $result->cut ? 'length' : 'stop');
        }
        return ToolResult::ok($result->toText())->withNotice($result->cut ? t('tool.web_search.cut_note') : null);
    }

    /** @param list<array{string, \Mercurius\Search\SearchUsage}> $failed calls that were paid and gave no answer */
    private function accountFailed(array $failed, ToolContext $context): void {
        foreach ($failed as [$provider, $usage]) {
            $this->account($provider, $usage, $context, 0, 'length', 'empty');
        }
    }

    private function account(string $provider, \Mercurius\Search\SearchUsage $usage, ToolContext $context, int $ms, string $finish, ?string $error = null): void {
        $model = $provider . ':' . $usage->model;
        try {
            $this->calls?->record(new \OpenCCK\Domain\Entity\LlmCall(
                $context->conversationId,
                self::NAME,
                $model,
                $finish,
                $error,
                max(0, $usage->inputTokens),
                max(0, $usage->outputTokens),
                0,
                0,
                max(0, $usage->reasoningTokens),
                // spec: brief/operations.md#расход-что-знает-агент — a provider that names no price is estimated by the catalog
                $usage->costUsd ?? $this->cost?->of($model, new \Mercurius\Llm\Usage(max(0, $usage->inputTokens), max(0, $usage->outputTokens))),
                max(0, $ms),
                $context->runId,
            ));
            $this->runs?->settleAuxiliary($context->runId, 0, $usage->inputTokens + $usage->outputTokens);
        } catch (\Throwable) {
            // the answer matters more than its accounting: a failed record does not take it away
        }
    }
}
