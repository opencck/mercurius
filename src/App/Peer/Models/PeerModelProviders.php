<?php

declare(strict_types=1);

namespace OpenCCK\App\Peer\Models;

use Amp\CancelledException;
use Closure;
use Mercurius\Llm\LlmClient;
use Mercurius\Llm\ModelCatalog\ModelInfo;
use Mercurius\Peer\Models\PeerModel;
use Mercurius\Peer\Models\PeerModelList;
use OpenCCK\App\Agent\Model\OfferedModel;
use OpenCCK\App\Agent\Model\ProviderRegistry;
use OpenCCK\Domain\Repository\ModelCatalogRepository;
use OpenCCK\Domain\Repository\PeerModelRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function Mercurius\I18n\t;

/**
 * A neighbour that gives this agent models is a provider of models here: `peer-<name of the neighbour>`. Its list is
 * read when its connection opens, when it says the list changed, and every five minutes for a neighbour over HTTP
 * (it cannot tell). The list is kept in the base: after a restart the provider is known at once, unavailable until the
 * connection is back. The models go into the catalog with the neighbour's window and price, so the choice of a model
 * treats them as any other.
 *
 * ref: src/App/Mcp/McpModelProviders.php — the same registry and catalog as a provider of an MCP; the neighbour is
 *      reached over A2A instead of by the tools of a server
 * The references have no models of a neighbour: an A2A neighbour of hermes only takes tasks.
 *
 * spec: brief/network.md#принимающая-сторона
 */
final class PeerModelProviders {
    public const PREFIX = 'peer-';
    /** seconds between the readings of the list of a neighbour over HTTP */
    public const REFRESH = 300.0;
    private const AGENT_OWNER = 'peer:';

    /** @var array<string, string> the provider of each neighbour: by fingerprint */
    private array $names = [];

    /**
     * @param Closure(string): ?array{name: string, declares: bool} $neighbour who the neighbour of a fingerprint is and
     *        whether its card declares models; null — it is not a neighbour any more
     * @param Closure(string): PeerModelList $list asks the neighbour for its list (ListModels)
     * @param Closure(): list<string> $polled the neighbours reached over HTTP that declare models: their lists are read
     *        by the clock
     * @param ?Closure(string, string): LlmClient $chatClient the client of the text models of a provider: provider, fingerprint
     * @param ?Closure(string, string): array<array-key, mixed> $usage the spend at the neighbour in a period (ModelUsage)
     */
    public function __construct(
        private readonly ProviderRegistry $registry,
        private readonly ModelCatalogRepository $catalog,
        private readonly PeerModelRepository $store,
        private readonly Closure $neighbour,
        private readonly Closure $list,
        private readonly Closure $polled,
        private readonly ?Closure $chatClient = null,
        private readonly ?Closure $usage = null,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {}

    /** The providers kept in the base: known, unavailable — the connections are not open yet. */
    public function atStart(): void {
        try {
            $kept = $this->store->all();
        } catch (Throwable $e) {
            $this->logger->warning('The kept models of the neighbours were not read', ['error' => $e::class]);
            return;
        }
        foreach ($kept as $fingerprint => $row) {
            $this->restore($fingerprint, $row['models']);
        }
    }

    /**
     * The neighbour was renamed: its provider takes the new name with the models kept, and the list is read anew.
     *
     * spec: brief/network.md#имена-моделей-соседа-и-псевдонимы
     */
    public function renamed(string $fingerprint): void {
        $old = $this->names[$fingerprint] ?? null;
        $this->registry->remove(self::AGENT_OWNER . $fingerprint);
        unset($this->names[$fingerprint]);
        $models = $this->store->all()[$fingerprint]['models'] ?? [];
        if ($old !== null) {
            $this->catalog->replace($old, []);
        }
        $this->restore($fingerprint, $models);
        $this->read($fingerprint);
    }

    /**
     * A provider from its kept list: known, unavailable until the neighbour answers.
     *
     * @param list<PeerModel> $models
     */
    private function restore(string $fingerprint, array $models): void {
        $peer = ($this->neighbour)($fingerprint);
        if ($peer === null) {
            $this->store->remove($fingerprint);
            return;
        }
        if ($models === []) {
            return;
        }
        $provider = $this->nameFor($fingerprint, $peer['name']);
        try {
            $this->registry->known($provider, ProviderRegistry::PEER, self::AGENT_OWNER . $fingerprint, sprintf(t('peer.models.provider_about'), $peer['name']), array_map(self::offered(...), $models), t('peer.models.no_link'));
            $this->catalog->replace($provider, array_map(self::info(...), $models));
            $this->store->replace($fingerprint, $provider, $models);
        } catch (Throwable $e) {
            $this->logger->warning('A kept provider of a neighbour was not put in', ['provider' => $provider, 'error' => $e::class]);
        }
    }

    /** The connection with the neighbour opened: its list is read. */
    public function linked(string $fingerprint): void {
        $this->read($fingerprint);
    }

    /** The connection closed: the provider stays known, unavailable. */
    public function unlinked(string $fingerprint): void {
        $this->registry->suspend(self::AGENT_OWNER . $fingerprint, t('peer.models.no_link'));
    }

    /** The neighbour said its list changed, or a call learnt it did: the list is read anew. */
    public function changed(string $fingerprint): void {
        $this->read($fingerprint);
    }

    /** The neighbour was removed or revoked: so is its provider; its models in the categories stay names. */
    public function removed(string $fingerprint): void {
        $provider = $this->names[$fingerprint] ?? null;
        $this->registry->remove(self::AGENT_OWNER . $fingerprint);
        unset($this->names[$fingerprint]);
        try {
            $this->store->remove($fingerprint);
            if ($provider !== null) {
                $this->catalog->replace($provider, []);
            }
        } catch (Throwable $e) {
            $this->logger->warning('The models of a removed neighbour were not dropped', ['error' => $e::class]);
        }
    }

    /** The lists of the neighbours over HTTP: no notice comes from them, so they are read by the clock. */
    public function pollHttp(): void {
        foreach (($this->polled)() as $fingerprint) {
            $this->read($fingerprint);
        }
    }

    /** The neighbour behind a provider of the registry; null — not a provider of a neighbour. */
    public function fingerprintOf(string $provider): ?string {
        $holder = $this->registry->source($provider) === ProviderRegistry::PEER ? $this->registry->holder($provider) : null;
        return $holder !== null && str_starts_with($holder, self::AGENT_OWNER) ? substr($holder, strlen(self::AGENT_OWNER)) : null;
    }

    /**
     * What this agent spent at the neighbour in a period and what is left of its limit.
     *
     * @return array<array-key, mixed>|null null — the neighbour did not answer
     */
    public function usageAt(string $provider, string $period): ?array {
        $fingerprint = $this->fingerprintOf($provider);
        if ($fingerprint === null || $this->usage === null) {
            return null;
        }
        try {
            return ($this->usage)($fingerprint, $period);
        } catch (CancelledException $e) {
            throw $e;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The neighbours that give this agent models, as sources of what is left: the limit at each, what was used and
     * when it resets.
     *
     * spec: brief/network.md#расход-и-стоимость-моделей-соседа
     * @return array<string, Closure(\Amp\Cancellation): list<string>>
     */
    public function quotaSources(): array {
        $sources = [];
        foreach ($this->registry->all() as $provider => $about) {
            if ($about['source'] === ProviderRegistry::PEER) {
                $sources[$provider] = fn(\Amp\Cancellation $cancellation): array => self::quotaLines($this->usageAt($provider, 'day'));
            }
        }
        return $sources;
    }

    /**
     * The lines of what is left at a neighbour from its answer to ModelUsage; null — it did not answer.
     *
     * @param array<array-key, mixed>|null $usage
     * @return list<string>
     */
    public static function quotaLines(?array $usage): array {
        /** @var mixed $limit */
        $limit = $usage['limit'] ?? null;
        if (!is_array($limit)) {
            return [t('quota.peer_down')];
        }
        $usedUsd = self::number($limit['usedUsd'] ?? null) ?? 0.0;
        $usedTokens = (int) (self::number($limit['usedTokens'] ?? null) ?? 0);
        $usd = self::number($limit['usd'] ?? null);
        $tokens = self::number($limit['tokens'] ?? null);
        if ($usd === null && $tokens === null) {
            return [sprintf(t('quota.peer_free'), self::n($usedTokens), self::usd($usedUsd))];
        }
        $lines = [];
        if ($usd !== null) {
            $lines[] = sprintf(t('quota.peer_usd'), self::usd($usd), self::usd($usedUsd));
        }
        if ($tokens !== null) {
            $lines[] = sprintf(t('quota.peer_tokens'), self::n((int) $tokens), self::n($usedTokens));
        }
        $resets = self::number($limit['resetsAt'] ?? null);
        if ($resets !== null) {
            $lines[] = sprintf(t('quota.peer_resets'), gmdate('Y-m-d H:i', (int) $resets) . ' UTC');
        }
        return $lines;
    }

    private static function number(mixed $value): ?float {
        return is_int($value) || is_float($value) ? (float) $value : null;
    }

    private static function usd(float $value): string {
        return sprintf('$%.4f', $value);
    }

    private static function n(int $value): string {
        return number_format($value, 0, '.', ' ');
    }

    private function read(string $fingerprint): void {
        $peer = ($this->neighbour)($fingerprint);
        if ($peer === null || !$peer['declares']) {
            return;
        }
        $provider = $this->nameFor($fingerprint, $peer['name']);
        $holder = self::AGENT_OWNER . $fingerprint;
        try {
            $list = ($this->list)($fingerprint);
        } catch (CancelledException $e) {
            throw $e;
        } catch (Throwable $e) {
            $this->logger->notice('The list of a neighbour was not read', ['provider' => $provider, 'error' => mb_substr($e->getMessage(), 0, 200)]);
            $this->registry->suspend($holder, t('peer.models.no_link'));
            return;
        }
        if ($list->models === [] && $this->registry->source($provider) === null) {
            // an agent that never gave models is not a provider: every agent that connects is asked
            return;
        }
        $about = sprintf(t('peer.models.provider_about'), $peer['name']);
        try {
            if ($list->models === []) {
                // one change, not "available" and then "suspended": every change tells the neighbours, and two agents
                // that tell each other would read each other's empty lists without end
                $this->registry->known($provider, ProviderRegistry::PEER, $holder, $about, [], t('peer.models.none_given'));
            } else {
                $this->registry->add($provider, ProviderRegistry::PEER, $holder, $about, array_map(self::offered(...), $list->models), $this->chatClient === null ? null : ($this->chatClient)($provider, $fingerprint));
            }
        } catch (\DomainException $e) {
            $this->logger->warning('The name of a neighbour\'s provider is taken', ['provider' => $provider, 'error' => $e->getMessage()]);
            return;
        }
        try {
            $this->catalog->replace($provider, array_map(self::info(...), $list->models));
            $this->store->replace($fingerprint, $provider, $list->models);
        } catch (Throwable $e) {
            $this->logger->warning('The list of a neighbour was not kept', ['provider' => $provider, 'error' => $e::class]);
        }
        $this->logger->info('Provider of a neighbour', ['provider' => $provider, 'models' => count($list->models)]);
    }

    /**
     * The provider of a neighbour: `peer-<name>`; a name another neighbour holds gets the start of the fingerprint, as
     * an admission does, and a longer start while that one is held too.
     */
    private function nameFor(string $fingerprint, string $name): string {
        if (isset($this->names[$fingerprint])) {
            return $this->names[$fingerprint];
        }
        $free = fn(string $candidate): bool => $this->registry->takenBy(self::PREFIX . $candidate, self::AGENT_OWNER . $fingerprint) === null
            && !in_array(self::PREFIX . $candidate, $this->names, true);
        return $this->names[$fingerprint] = self::PREFIX . PeerRename::firstFree($name, $fingerprint, $free);
    }

    /** A model of a neighbour as the registry knows it. */
    private static function offered(PeerModel $model): OfferedModel {
        return new OfferedModel($model->id, $model->kind, $model->title, $model->input, $model->context, $model->price, false, $model->tools, $model->maxOutput, $model->paid);
    }

    /** A model of a neighbour as a row of the catalog: the price is the neighbour's, per token. */
    private static function info(PeerModel $model): ModelInfo {
        $output = match ($model->kind) {
            'image' => ['image'],
            'voice' => ['audio'],
            'film' => ['video'],
            default => ['text'],
        };
        $in = isset($model->price['mtok_in']) ? $model->price['mtok_in'] / 1_000_000.0 : null;
        $out = isset($model->price['mtok_out']) ? $model->price['mtok_out'] / 1_000_000.0 : null;
        return new ModelInfo(
            $model->id,
            $model->title,
            $model->context,
            $in,
            $out,
            $model->input === [] ? ['text'] : $model->input,
            $output,
            $model->tools ? ['tools'] : [],
            $model->maxOutput,
        );
    }
}
