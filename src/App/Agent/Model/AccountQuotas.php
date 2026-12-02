<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Model;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\TimeoutCancellation;
use Closure;
use Throwable;

use function Amp\async;
use function Amp\Future\awaitAll;
use function Mercurius\I18n\t;

/**
 * What is left on the subscriptions and keys of the agent: every connected provider is asked at once, each within its
 * time, and an answer is kept a minute so that frequent questions do not hit the APIs. A provider that tells nothing is
 * named as such; the pauses of a provider come with its quota.
 *
 * spec: brief/models.md#остатки-подписок-и-ключей
 * ref: references/hermes-agent/agent/account_usage.py@e96221f:L570-L620 (fetch_account_usage) — one snapshot per
 *      provider, a failure of one is a line; here the providers are asked at once, not in turn
 */
final class AccountQuotas {
    public const KEEP = 60.0;

    /** @var array<string, array{float, ProviderQuota}> */
    private array $kept = [];
    /** @var Closure(): float */
    private readonly Closure $clock;

    /**
     * @param array<string, Closure(Cancellation): list<string>> $sources the providers that tell, by name
     * @param list<string> $silent the connected providers that do not tell
     * @param ?Closure(): float $clock
     */
    public function __construct(
        private readonly array $sources,
        private readonly array $silent = [],
        private readonly ?ProviderPauses $pauses = null,
        ?Closure $clock = null,
        private readonly float $timeout = 8.0,
    ) {
        $this->clock = $clock ?? static fn(): float => microtime(true);
    }

    /** @var (Closure(): array<string, Closure(Cancellation): list<string>>)|null */
    private ?Closure $more = null;

    /**
     * Providers that come and go: the neighbours that give models, asked for their list at every question.
     *
     * spec: brief/network.md#расход-и-стоимость-моделей-соседа
     * @param Closure(): array<string, Closure(Cancellation): list<string>> $more
     */
    public function useMore(Closure $more): void {
        $this->more = $more;
    }

    /** @return list<string> every provider that is answered for */
    public function providers(): array {
        return [...array_keys($this->sources), ...$this->silent, ...array_keys($this->more())];
    }

    /** @return array<string, Closure(Cancellation): list<string>> */
    private function more(): array {
        if ($this->more === null) {
            return [];
        }
        try {
            return array_diff_key(($this->more)(), $this->sources);
        } catch (Throwable) {
            return [];
        }
    }

    /** @return list<ProviderQuota> every provider, in the order of providers() */
    public function all(): array {
        $futures = [];
        foreach ($this->providers() as $provider) {
            $futures[$provider] = async(fn(): ?ProviderQuota => $this->of($provider));
        }
        [, $quotas] = awaitAll($futures);
        $all = [];
        foreach ($quotas as $quota) {
            if ($quota instanceof ProviderQuota) {
                $all[] = $quota;
            }
        }
        return $all;
    }

    /** null — no such provider */
    public function of(string $provider): ?ProviderQuota {
        $provider = strtolower(trim($provider));
        if (!isset($this->sources[$provider]) && !in_array($provider, $this->silent, true) && !isset($this->more()[$provider])) {
            return null;
        }
        $now = ($this->clock)();
        $kept = $this->kept[$provider] ?? null;
        if ($kept === null || $now - $kept[0] > self::KEEP) {
            $quota = $this->ask($provider);
            // a failure or a timeout is asked again at the next question: only an answer is kept
            if ($quota->lines !== [] || $quota->note === t('quota.not_reported')) {
                $this->kept[$provider] = [$now, $quota];
            }
            $kept = [$now, $quota];
        }
        return $kept[1]->withPauses($this->pausesOf($provider));
    }

    /** @param list<?ProviderQuota> $quotas */
    public static function render(array $quotas): string {
        $lines = [t('quota.head')];
        foreach ($quotas as $quota) {
            if ($quota === null) {
                continue;
            }
            $lines[] = '• ' . $quota->provider . ': ' . ($quota->lines === [] ? ($quota->note ?? '—') : implode('; ', $quota->lines));
            foreach ($quota->pauses as $pause) {
                $lines[] = '  ' . $pause;
            }
        }
        return implode("\n", $lines);
    }

    private function ask(string $provider): ProviderQuota {
        $source = $this->sources[$provider] ?? $this->more()[$provider] ?? null;
        if ($source === null) {
            return new ProviderQuota($provider, note: t('quota.not_reported'));
        }
        $cancellation = new TimeoutCancellation($this->timeout);
        try {
            // the source may not stop on its own: the answer is not waited for longer than its time
            /** @var list<string> $lines */
            $lines = async(static fn(): array => $source($cancellation))->await($cancellation);
            $lines = array_values(array_filter($lines, static fn(string $l): bool => $l !== ''));
            return new ProviderQuota($provider, $lines, $lines === [] ? t('quota.empty') : null);
        } catch (CancelledException) {
            return new ProviderQuota($provider, note: t('quota.timeout'));
        } catch (Throwable $e) {
            return new ProviderQuota($provider, note: sprintf(t('quota.failed'), mb_substr($e->getMessage(), 0, 200)));
        }
    }

    /** @return list<string> */
    private function pausesOf(string $provider): array {
        if ($this->pauses === null) {
            return [];
        }
        $lines = [];
        $pause = $this->pauses->anyOf($provider);
        if ($pause !== null) {
            $at = gmdate('Y-m-d H:i', $pause['until']) . ' UTC';
            $lines[] = match ($pause['why']) {
                ProviderPauses::LIMIT => sprintf(t('model.catalog.paused_limit'), $at),
                ProviderPauses::SIGN_IN => sprintf(t('model.catalog.paused_sign_in'), ProviderPauses::signIn($provider)),
                default => t('model.catalog.paused_account'),
            };
        }
        return [...$lines, ...$this->pauses->planLines($provider)];
    }
}
