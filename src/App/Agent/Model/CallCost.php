<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Model;

use InvalidArgumentException;
use Mercurius\Llm\Provider\Billing;
use Mercurius\Llm\Provider\Providers;
use Mercurius\Llm\Usage;
use OpenCCK\Domain\Agent\ModelRef;
use OpenCCK\Domain\Repository\ModelCatalogRepository;

/**
 * What a call that went past the router of text models cost: a picture, a transcription, a search through a model, a
 * call broken off. Unknown stays unknown: a zero would say that a paid call was free.
 *
 * ref: references/hermes-agent/agent/usage_pricing.py@e96221fa:L34-L36 (_INCLUDED_NOTE) — a subscription is a status
 *      of its own there; here the way is known by the provider, and the record keeps the 0 the call cost
 * spec: brief/operations.md#расход-что-знает-агент
 */
final class CallCost {
    /** @param list<string> $ownModules services of this installation that run a model themselves */
    public function __construct(
        private readonly ?ModelCatalogRepository $prices = null,
        private readonly ?GeminiBilling $gemini = null,
        private readonly array $ownModules = [],
    ) {}

    /**
     * Dollars; null — not known.
     *
     * @param Usage|null $usage null or without tokens — what the call took is not known
     */
    public function of(string $model, ?Usage $usage): ?float {
        if ($usage !== null && $usage->costUsd !== null) {
            return $usage->costUsd;
        }
        // spec: brief/network.md#принимающая-сторона — what a model of a peer cost is the peer's, here it is nothing;
        // a module of this installation is not a provider of the table: the name says it is ours
        if (str_starts_with($model, 'peer-') || in_array(explode(':', $model, 2)[0], $this->ownModules, true)) {
            return 0.0;
        }
        try {
            $ref = ModelRef::parse($model);
        } catch (InvalidArgumentException) {
            return null;
        }
        if (in_array(Providers::billing($ref->provider), [Billing::Subscription, Billing::Free, Billing::Local], true)
            || ($ref->provider === ModelRef::GEMINI && $this->gemini?->free() === true)) {
            return 0.0;
        }
        return $usage === null || $usage->totalTokens() <= 0 ? null : $this->prices?->find($ref)?->estimateCost($usage);
    }
}
