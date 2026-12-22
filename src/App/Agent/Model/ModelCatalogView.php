<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Model;

use DomainException;
use Mercurius\Llm\Provider\Billing;
use Mercurius\Llm\Provider\Providers;
use OpenCCK\Domain\Agent\ProviderProfile;
use Mercurius\Llm\ModelCatalog\ModelInfo;
use OpenCCK\Domain\Agent\ModelRef;
use OpenCCK\Domain\Agent\ModelRole;
use OpenCCK\Domain\Repository\ModelCatalogRepository;

use function Mercurius\I18n\t;

/**
 * What the agent can read about the providers of models: which of them it has now, and the catalog of each — narrowed
 * by words of the name and by what the model reads. The owner chooses the models of a category from this; the lists
 * that stand now say only what was chosen before.
 *
 * spec: brief/models.md#каталог-провайдеров-для-агента
 */
final class ModelCatalogView {
    public const DEFAULT = 40;
    /** lines of one answer at most: a longer catalog is narrowed by words, not read whole */
    public const MAX = 100;
    /** what a model may read besides text */
    public const INPUTS = ['image', 'audio', 'video', 'file'];
    /** what a model makes: text, or the kind of a category of media (image, speech — voice, video — film, transcription — speech) */
    public const OUTPUTS = ['text', 'image', 'speech', 'video', 'transcription', 'embeddings'];
    /** the providers the application knows besides the ones by a key: the subscriptions with a sign-in or a module */
    public const SIGNED_IN = [ModelRef::CODEX, ModelRef::GROK, ModelRef::MINIMAX_PLAN, ModelRef::COPILOT, ModelRef::CLAUDE, ModelRef::ANTIGRAVITY];
    /**
     * The providers checked live by the developers: a call, tools, the catalog. The others are made by the documentation
     * and the code of Hermes and say so.
     *
     * spec: brief/models.md#работа-без-ключей-и-подписок
     */
    public const LIVE = [ModelRef::OPENROUTER, ModelRef::OPENAI, ModelRef::GEMINI, ModelRef::KIMI, ModelRef::CODEX, ModelRef::CLAUDE, ModelRef::COPILOT, 'groq', 'alibaba', 'llamacpp', 'kilocode', 'nvidia'];
    /** the owner's command of a subscription: its sign-in and its quota */
    private const COMMANDS = [ModelRef::CODEX => '/codex', ModelRef::GROK => '/grok', ModelRef::MINIMAX_PLAN => '/minimax', ModelRef::COPILOT => '/copilot', ModelRef::CLAUDE => '/claude', ModelRef::ANTIGRAVITY => '/antigravity', ModelRef::KIMI => '/kimi'];

    /**
     * @param list<string>|(\Closure(): list<string>) $providers the providers of the installation that have a key or a module now
     * @param ?ProviderRegistry $registry the providers that come and go (MCP)
     * @param (\Closure(): array<string, list<string>>)|null $placed the models in each category now: where a model of an
     *        unavailable provider stands is told
     */
    public function __construct(
        private readonly ModelCatalogRepository $catalog,
        private readonly array|\Closure $providers,
        private readonly ?ProviderPauses $pauses = null,
        private readonly ?ProviderRegistry $registry = null,
        private readonly ?\Closure $placed = null,
    ) {}

    /**
     * Every provider the application knows, in the order they are told: the profiles by a key, then the subscriptions.
     *
     * @return list<string>
     */
    public static function known(): array {
        return array_values(array_unique([...array_keys(ProviderProfile::all()), ...self::SIGNED_IN]));
    }

    /**
     * How the calls of a provider are paid, in words for the agent: a subscription is not free of limits, an unchecked
     * provider says so.
     *
     * spec: brief/models.md#способ-оплаты-провайдера
     */
    public static function billing(string $provider): string {
        $words = t('model.catalog.billing.' . Providers::billing($provider)->value);
        return in_array($provider, self::LIVE, true) || Providers::billing($provider) === Billing::Owner ? $words : $words . '; ' . t('model.catalog.not_live');
    }

    /** @return list<string> */
    private function builtin(): array {
        return $this->providers instanceof \Closure ? ($this->providers)() : $this->providers;
    }

    /**
     * The providers in three parts: the ones that can be called now, the known ones that cannot (with why and what to
     * do), and the ones not connected at all. A model of an unavailable provider that stands in a category is named.
     *
     * spec: brief/models.md#каталог-провайдеров-для-агента
     */
    public function providers(): string {
        $available = [];
        $unavailable = [];
        $off = [];
        foreach ($this->builtin() as $provider) {
            $count = count($this->catalog->models($provider));
            $command = self::COMMANDS[$provider] ?? null;
            $line = '- ' . $provider . ': ' . ($command === null ? sprintf(t('model.catalog.by_key'), $count) : sprintf(t('model.catalog.by_subscription'), $count, $command))
                . '; ' . self::billing($provider);
            $pause = $this->pauses?->anyOf($provider);
            // spec: brief/models.md#модель-вне-плана-подписки — one model off its plan leaves the provider available
            if ($pause === null || $pause['why'] === ProviderPauses::PLAN) {
                $available[] = $line;
                continue;
            }
            $unavailable[] = $line . '; ' . match ($pause['why']) {
                ProviderPauses::SIGN_IN => sprintf(t('model.catalog.paused_sign_in'), ($command ?? '') . ' login'),
                ProviderPauses::LIMIT => sprintf(t('model.catalog.paused_limit'), gmdate('Y-m-d H:i', $pause['until']) . ' UTC'),
                default => t('model.catalog.paused_account'),
            };
            $off[] = $provider;
        }
        foreach ($this->registry?->all() ?? [] as $name => $provider) {
            $kinds = array_values(array_unique(array_map(static fn(OfferedModel $m): string => $m->kind, $provider['models'])));
            $line = '- ' . $name . ': ' . sprintf(t('model.catalog.by_mcp'), $provider['about'], count($provider['models']), implode(', ', $kinds) ?: '—');
            if ($provider['available']) {
                $available[] = $line . (in_array('chat', $kinds, true) ? ' ' . t('model.catalog.chat_risk') : '');
            } else {
                $unavailable[] = $line . '; ' . sprintf(t('model.catalog.mcp_off'), $provider['reason'] === '' ? '—' : $provider['reason']);
                $off[] = $name;
            }
        }
        $lines = [t('model.catalog.available_head'), ...($available === [] ? ['—'] : $available)];
        if ($unavailable !== []) {
            $lines[] = t('model.catalog.unavailable_head');
            array_push($lines, ...$unavailable);
            foreach ($this->placed === null ? [] : ($this->placed)() as $category => $models) {
                foreach ($models as $model) {
                    $provider = str_contains($model, ':') ? (string) strstr($model, ':', true) : ModelRef::OPENROUTER;
                    if (in_array($provider, $off, true)) {
                        $lines[] = sprintf(t('model.catalog.placed'), $category, $model);
                    }
                }
            }
        }
        $missing = array_values(array_diff(self::known(), $this->builtin()));
        if ($missing !== []) {
            $lines[] = sprintf(t('model.catalog.missing'), implode(', ', $missing));
        }
        $lines[] = t('model.catalog.hint');
        return implode("\n", $lines);
    }

    /**
     * The models of one provider, by their full names.
     *
     * @param ?string $query words looked for in the id and the name; every word must be there
     * @param ?string $input what the model must read: one of INPUTS
     * @param ?string $output what the model must make: one of OUTPUTS
     * @throws DomainException the agent has no such provider
     */
    public function catalog(string $provider, ?string $query, ?string $input, int $limit, ?string $output = null): string {
        $provider = strtolower(trim($provider));
        if ($this->registry !== null && array_key_exists($provider, $this->registry->all()) && !$this->registry->isAvailable($provider)) {
            throw new DomainException(sprintf(t('model.catalog.mcp_unavailable'), $provider, $this->registry->reason($provider) ?: '—'));
        }
        $known = [...$this->builtin(), ...($this->registry?->available() ?? [])];
        if (!in_array($provider, $known, true)) {
            throw new DomainException(sprintf(t('model.catalog.no_provider'), $provider === '' ? '—' : $provider, implode(', ', $known)));
        }
        $all = $this->catalog->models($provider);
        if ($all === []) {
            return sprintf(t('model.catalog.empty'), $provider);
        }
        $split = preg_split('~[\s,]+~u', mb_strtolower(trim($query ?? '')), -1, PREG_SPLIT_NO_EMPTY);
        $words = $split === false ? [] : $split;
        $input = $input === null || trim($input) === '' ? null : strtolower(trim($input));
        $output = $output === null || trim($output) === '' ? null : strtolower(trim($output));
        $fit = array_values(array_filter($all, static function (ModelInfo $model) use ($words, $input, $output): bool {
            if ($input !== null && !in_array($input, $model->inputModalities, true)) {
                return false;
            }
            if ($output !== null && !($output === 'text' ? $model->writesText() : $model->outputs($output))) {
                return false;
            }
            $text = mb_strtolower($model->id . ' ' . $model->name);
            foreach ($words as $word) {
                if (!str_contains($text, $word)) {
                    return false;
                }
            }
            return true;
        }));
        if ($fit === []) {
            return sprintf(t('model.catalog.none'), $provider, $words === [] ? '—' : implode(' ', $words), $input ?? '—', count($all));
        }
        $limit = max(1, min(self::MAX, $limit));
        $shown = array_slice($fit, 0, $limit);
        $lines = [sprintf(t('model.catalog.head'), $provider, count($fit), count($shown))];
        foreach ($shown as $model) {
            $pause = $this->pauses?->of($provider . ':' . $model->id);
            $lines[] = '- ' . self::line($provider, $model) . ($pause !== null && $pause['why'] === ProviderPauses::PLAN ? '; ' . sprintf(t('model.catalog.paused_plan'), gmdate('Y-m-d H:i', $pause['until']) . ' UTC') : '');
        }
        if (count($shown) < count($fit)) {
            $lines[] = sprintf(t('model.catalog.more'), self::MAX);
        }
        return implode("\n", $lines);
    }

    /**
     * The models of the connected providers that fit a category, for a choice in the client app: full names, what each
     * is in a few words; a query narrows them (every word in the name). Not more than `$limit`.
     *
     * spec: brief/models.md#списки-категорий-в-клиентском-приложении
     *
     * @return list<array{id: string, detail: string}>
     */
    public function fitting(string $category, string $query, int $limit = self::MAX): array {
        $split = preg_split('~[\s,]+~u', mb_strtolower(trim($query)), -1, PREG_SPLIT_NO_EMPTY);
        $words = $split === false ? [] : $split;
        $text = in_array($category, [ModelRole::CHEAP, ModelRole::MAIN, ModelRole::STRONG, ModelLists::FALLBACK_CATEGORY, 'sleep', ModelLists::SUGGEST], true);
        $out = [];
        foreach ([...$this->builtin(), ...($this->registry?->available() ?? [])] as $provider) {
            foreach ($this->catalog->models($provider) as $model) {
                $fits = $text ? $model->writesText() && (in_array($category, [ModelRole::CHEAP, ModelLists::SUGGEST], true) || in_array('tools', $model->supportedParameters, true) || $model->supportedParameters === [])
                    : ($category === 'search' ? $model->writesText() : OutputCategory::fits($category, $model) && (isset(OutputCategory::OUTPUT[$category]) || $model->writesText()));
                if (!$fits) {
                    continue;
                }
                $name = mb_strtolower($provider . ':' . $model->id . ' ' . $model->name);
                foreach ($words as $word) {
                    if (!str_contains($name, $word)) {
                        continue 2;
                    }
                }
                $out[] = ['id' => $provider . ':' . $model->id, 'detail' => self::short($model)];
                if (count($out) >= max(1, min(self::MAX, $limit))) {
                    return $out;
                }
            }
        }
        return $out;
    }

    /** A model of the catalog in a few words, as the section «Модели» of the client shows it; null — not in the catalog. */
    public function detail(string $ref): ?string {
        try {
            $model = $this->catalog->find(ModelRef::parse($ref));
        } catch (\InvalidArgumentException) {
            return null;
        }
        return $model === null ? null : self::short($model);
    }

    /** What a model is in a few words: its window and its price per million tokens. */
    private static function short(ModelInfo $model): string {
        $parts = [];
        if ($model->contextLength !== null) {
            $parts[] = intdiv($model->contextLength, 1000) . 'K';
        }
        // a model priced otherwise (by the second of video, by the picture) has no price per token
        if ($model->inputPricePerToken !== null && $model->outputPricePerToken !== null && $model->inputPricePerToken + $model->outputPricePerToken > 0.0) {
            $parts[] = '$' . self::perMillion($model->inputPricePerToken) . '/$' . self::perMillion($model->outputPricePerToken);
        }
        return implode(' · ', $parts);
    }

    private static function line(string $provider, ModelInfo $model): string {
        $parts = [$provider . ':' . $model->id];
        if ($model->contextLength !== null) {
            $parts[] = 'ctx ' . $model->contextLength;
        }
        $parts[] = 'in: ' . ($model->inputModalities === [] ? 'text' : implode(',', $model->inputModalities));
        if (!$model->writesText() || count($model->outputModalities) > 1) {
            // spec: brief/models.md#что-выдаёт-модель — a model of media says which category it is for
            $category = OutputCategory::of($model);
            $parts[] = 'out: ' . implode(',', $model->outputModalities) . ($category === null ? '' : ' → ' . $category);
        }
        if ($model->inputPricePerToken !== null && $model->outputPricePerToken !== null) {
            $parts[] = '$' . self::perMillion($model->inputPricePerToken) . '/$' . self::perMillion($model->outputPricePerToken);
        }
        if (in_array('tools', $model->supportedParameters, true)) {
            $parts[] = 'tools';
        }
        return implode('; ', $parts);
    }

    private static function perMillion(float $perToken): string {
        $text = rtrim(rtrim(number_format($perToken * 1_000_000.0, 4, '.', ''), '0'), '.');
        return $text === '' ? '0' : $text;
    }
}
