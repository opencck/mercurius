<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Model;

use DomainException;
use Mercurius\Llm\LlmClient;
use Closure;

use function Mercurius\I18n\t;

/**
 * The providers of models that come and go while the application runs — the ones MCP servers offer and the ones
 * neighbour agents give. The providers built into the installation (by a key, a subscription, a module) stay where they
 * are made at start; their names are reserved here, so nothing that comes later takes one.
 *
 * A provider is available, or known but unavailable with a reason (its MCP is off, did not start, waits for approval).
 * The models of an unavailable provider are not called; a category that holds one goes on with its next model.
 *
 * spec: brief/models.md#реестр-провайдеров
 */
final class ProviderRegistry {
    public const MCP = 'mcp';
    public const PEER = 'peer';
    /** a module of this host that serves a model (whisper) — spec: brief/internet.md#модуль-whisper-без-настройки */
    public const MODULE = 'module';

    /** @var array<string, array{source: string, owner: string, about: string, available: bool, reason: string, client: ?LlmClient, models: list<OfferedModel>}> */
    private array $providers = [];

    /** @var list<Closure(): void> */
    private array $listeners = [];

    /** @param list<string> $reserved the names of the providers the installation knows, whether or not they have a key */
    public function __construct(private readonly array $reserved = []) {}

    /**
     * Hears every change of what the registry holds: a provider came, went, stopped or its models changed. A put
     * again that changes nothing is not told, so two agents that give each other models do not ask each other forever.
     *
     * spec: brief/network.md#цепочки-моделей
     * @param Closure(): void $listener
     */
    public function onChange(Closure $listener): void {
        $this->listeners[] = $listener;
    }

    /**
     * Who holds a name now; null — it is free for this owner.
     */
    public function takenBy(string $name, string $holder): ?string {
        if (in_array($name, $this->reserved, true)) {
            return t('model.registry.builtin');
        }
        $held = $this->providers[$name] ?? null;
        return $held === null || $held['owner'] === $holder ? null : $held['owner'];
    }

    /**
     * Puts a provider in, available; its owner may put it in again with new models.
     *
     * @param list<OfferedModel> $models
     * @throws DomainException the name is taken
     */
    public function add(string $name, string $source, string $holder, string $about, array $models, ?LlmClient $client = null): void {
        $by = $this->takenBy($name, $holder);
        if ($by !== null) {
            throw new DomainException(sprintf(t('model.registry.taken'), $name, $by));
        }
        $this->changing(function () use ($name, $source, $holder, $about, $client, $models): void {
            $this->providers[$name] = ['source' => $source, 'owner' => $holder, 'about' => $about, 'available' => true, 'reason' => '', 'client' => $client, 'models' => $models];
        });
    }

    /**
     * Puts a provider in known but unavailable: its models are seen, not called. A neighbour after a restart is known
     * by the list kept in the base until its connection is back.
     *
     * spec: brief/network.md#принимающая-сторона
     * @param list<OfferedModel> $models
     * @throws DomainException the name is taken
     */
    public function known(string $name, string $source, string $holder, string $about, array $models, string $reason): void {
        $by = $this->takenBy($name, $holder);
        if ($by !== null) {
            throw new DomainException(sprintf(t('model.registry.taken'), $name, $by));
        }
        $this->changing(function () use ($name, $source, $holder, $about, $models, $reason): void {
            $this->providers[$name] = ['source' => $source, 'owner' => $holder, 'about' => $about, 'available' => false, 'reason' => $reason, 'client' => null, 'models' => $models];
        });
    }

    /** The source of a provider of the registry (MCP, PEER); null — not one of the registry. */
    public function source(string $provider): ?string {
        return $this->providers[$provider]['source'] ?? null;
    }

    /** The provider stays known but is not called; the reason is told in the list of providers. */
    public function suspend(string $holder, string $reason): void {
        $this->changing(function () use ($holder, $reason): void {
            foreach ($this->providers as $name => $provider) {
                if ($provider['owner'] === $holder) {
                    $this->providers[$name] = ['available' => false, 'reason' => $reason] + $provider;
                }
            }
        });
    }

    /** The provider is gone altogether. */
    public function remove(string $holder): void {
        $this->changing(function () use ($holder): void {
            foreach ($this->providers as $name => $provider) {
                if ($provider['owner'] === $holder) {
                    unset($this->providers[$name]);
                }
            }
        });
    }

    /** @param Closure(): void $change */
    private function changing(Closure $change): void {
        $before = $this->state();
        $change();
        if ($this->listeners === [] || $this->state() === $before) {
            return;
        }
        foreach ($this->listeners as $listener) {
            try {
                $listener();
            } catch (\Throwable) {
                // a listener that fails does not undo the change
            }
        }
    }

    /** What a change is measured by: the providers, whether each can be called, and their models. */
    private function state(): string {
        return serialize(array_map(static fn(array $p): array => [$p['available'], $p['models']], $this->providers));
    }

    /** @return list<string> the providers that can be called now */
    public function available(): array {
        return array_keys(array_filter($this->providers, static fn(array $p): bool => $p['available']));
    }

    /** @return array<string, array{source: string, owner: string, about: string, available: bool, reason: string, client: ?LlmClient, models: list<OfferedModel>}> */
    public function all(): array {
        return $this->providers;
    }

    public function client(string $name): ?LlmClient {
        $provider = $this->providers[$name] ?? null;
        return $provider !== null && $provider['available'] ? $provider['client'] : null;
    }

    /** The model of a provider, of a kind when one is named; null — not a model of a provider here. */
    public function model(string $provider, string $id, ?string $kind = null): ?OfferedModel {
        foreach ($this->providers[$provider]['models'] ?? [] as $model) {
            if ($model->id === $id && ($kind === null || $model->kind === $kind)) {
                return $model;
            }
        }
        return null;
    }

    public function holder(string $provider): ?string {
        return $this->providers[$provider]['owner'] ?? null;
    }

    public function isAvailable(string $provider): bool {
        return ($this->providers[$provider]['available'] ?? false) === true;
    }

    public function reason(string $provider): string {
        return $this->providers[$provider]['reason'] ?? '';
    }
}
