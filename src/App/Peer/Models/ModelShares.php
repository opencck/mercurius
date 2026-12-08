<?php

declare(strict_types=1);

namespace OpenCCK\App\Peer\Models;

use Closure;
use DomainException;
use Mercurius\Llm\ModelCatalog\ModelInfo;
use Mercurius\Peer\Models\ModelId;
use Mercurius\Peer\Models\PeerModel;
use OpenCCK\App\Agent\Model\OfferedModel;
use OpenCCK\App\Agent\Model\OutputCategory;
use OpenCCK\App\Agent\Model\ProviderRegistry;
use OpenCCK\Domain\Agent\ModelRef;
use OpenCCK\Domain\Agent\SharedModel;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\MemberRepository;
use OpenCCK\Domain\Repository\ModelCatalogRepository;
use OpenCCK\Domain\Repository\PeerModelShareRepository;
use OpenCCK\Domain\Entity\MemberType;

use function Mercurius\I18n\t;

/**
 * What the owner gives to the participants of A2A: a provider whole (its catalog at the moment of the question, so new
 * models come by themselves) or one model, to a participant or to a role; aliases that hide the model behind a name;
 * limits of a participant or a role for a period.
 *
 * spec: brief/network.md#предоставление-и-пределы
 */
final class ModelShares {
    public const PERIODS = ['day', 'week', 'month'];
    private const PROVIDER = '~^[a-z0-9][a-z0-9_.-]{0,63}$~D';
    private const TITLE_MAX = 200;

    /**
     * @param Closure(): list<string> $connected the providers of the installation that have a key or a module now
     */
    public function __construct(
        private readonly PeerModelShareRepository $store,
        private readonly ModelCatalogRepository $catalog,
        private readonly Closure $connected,
        private readonly ProviderRegistry $registry,
        private readonly MemberRepository $members,
    ) {}

    /**
     * Gives a provider ("claude", "peer-east") or a model ("claude:claude-opus-5") to a participant or to a role.
     *
     * @throws DomainException not exactly one receiver, or not a provider or model name
     */
    public function give(?int $principalId, ?string $role, string $what, int $by): void {
        [$provider, $model] = $this->what($principalId, $role, $what);
        $this->store->grant($principalId, $role, $provider, $model, $by);
    }

    /** @throws DomainException not exactly one receiver, or not a provider or model name */
    public function take(?int $principalId, ?string $role, string $what): bool {
        [$provider, $model] = $this->what($principalId, $role, $what);
        return $this->store->revoke($principalId, $role, $provider, $model);
    }

    /**
     * Sets the alias of a model given here, one for every receiver; null takes it off. The alias has no colon, so it
     * never matches a name by default, which always has one.
     *
     * spec: brief/network.md#имена-моделей-соседа-и-псевдонимы
     * @throws DomainException not a model, not an alias or the alias names another model
     */
    public function alias(string $ref, ?string $alias): void {
        [$provider, $model] = self::split($ref);
        if ($model === null) {
            throw new DomainException(sprintf(t('peer.model_shares.bad_model'), $ref));
        }
        if ($alias !== null) {
            if (!ModelId::alias($alias)) {
                throw new DomainException(sprintf(t('peer.model_shares.bad_alias'), $alias));
            }
            $taken = array_search($alias, $this->store->aliases(), true);
            if ($taken !== false && $taken !== $ref) {
                throw new DomainException(sprintf(t('peer.model_shares.alias_taken'), $alias, $taken));
            }
        }
        $this->store->setAlias($provider . ':' . $model, $alias);
    }

    /** @return array<string, string> alias by the model "provider:model" */
    public function aliases(): array {
        return $this->store->aliases();
    }

    /**
     * Sets the limit of a participant or a role for a period; both null take it off. The limit of a role is the
     * limit of each of its participants apart; the personal limit is stronger than the role's.
     *
     * @throws DomainException not exactly one receiver, a negative value or not a period
     */
    public function limit(?int $principalId, ?string $role, ?float $usd, ?int $tokens, string $period = 'day'): void {
        self::receiver($principalId, $role);
        if (!in_array($period, self::PERIODS, true)) {
            throw new DomainException(sprintf(t('peer.model_shares.bad_period'), $period, implode(', ', self::PERIODS)));
        }
        if (($usd !== null && ($usd < 0.0 || !is_finite($usd))) || ($tokens !== null && $tokens < 0)) {
            throw new DomainException(t('peer.model_shares.bad_limit'));
        }
        $this->store->setLimit($principalId, $role, $usd, $tokens, $period);
    }

    /** @return array{usd: ?float, tokens: ?int, period: string}|null the personal limit, else the role's */
    public function limitOf(Member $agent): ?array {
        $byRole = null;
        foreach ($this->store->limits() as $limit) {
            if ($limit['principal'] === $agent->id) {
                return ['usd' => $limit['usd'], 'tokens' => $limit['tokens'], 'period' => $limit['period']];
            }
            if ($limit['role'] !== null && $limit['role'] === $agent->role->value) {
                $byRole = ['usd' => $limit['usd'], 'tokens' => $limit['tokens'], 'period' => $limit['period']];
            }
        }
        return $byRole;
    }

    /**
     * The models the participant may call now: its grants and its role's, the providers given whole unfolded into
     * their catalogs; only providers connected now.
     *
     * @return list<SharedModel>
     */
    public function availableTo(Member $agent): array {
        $aliases = $this->store->aliases();
        $offered = [];
        $found = [];
        foreach ($this->store->grants() as $grant) {
            if ($grant['principal'] !== $agent->id && ($grant['role'] === null || $grant['role'] !== $agent->role->value)) {
                continue;
            }
            $offered[$grant['provider']] ??= $this->offered($grant['provider']);
            foreach ($offered[$grant['provider']] as [$model, $kind, $about]) {
                if ($grant['model'] !== null && $grant['model'] !== $model) {
                    continue;
                }
                $ref = $grant['provider'] . ':' . $model;
                $name = $aliases[$ref] ?? $ref;
                $found[$kind . ' ' . $name] ??= new SharedModel($name, $ref, $kind, self::named($about, $name, $name !== $ref));
            }
        }
        return array_values($found);
    }

    /** The model the participant calls by this name; with $kind — of this kind. */
    public function find(Member $agent, string $name, ?string $kind = null): ?SharedModel {
        foreach ($this->availableTo($agent) as $model) {
            if ($model->name === $name && ($kind === null || $model->kind === $kind)) {
                return $model;
            }
        }
        return null;
    }

    /** @return list<array{principal: ?int, role: ?string, what: string}> */
    public function all(): array {
        return array_map(
            static fn(array $g): array => ['principal' => $g['principal'], 'role' => $g['role'], 'what' => $g['provider'] . ($g['model'] === null ? '' : ':' . $g['model'])],
            $this->store->grants(),
        );
    }

    /** The participant of an id, for what is given to it now. */
    public function member(int $principalId): ?Member {
        return $this->members->find($principalId);
    }

    /**
     * The participants whose models may have changed after a grant to a participant or a role changed: they are told
     * to read the list again.
     *
     * @return list<int>
     */
    public function affected(?int $principalId, ?string $role): array {
        if ($principalId !== null) {
            return [$principalId];
        }
        $ids = [];
        foreach ($this->members->all() as $member) {
            // no participant and no role: what this agent holds changed, every agent may have been given it
            if ($role !== null ? $member->role->value === $role : $member->type === MemberType::Agent) {
                $ids[] = $member->id;
            }
        }
        return $ids;
    }

    /** @return array{string, ?string} */
    private function what(?int $principalId, ?string $role, string $what): array {
        self::receiver($principalId, $role);
        return self::split($what);
    }

    /** @return array{string, ?string} */
    private static function split(string $what): array {
        $what = trim($what);
        $colon = strpos($what, ':');
        $provider = $colon === false ? $what : substr($what, 0, $colon);
        $model = $colon === false ? null : substr($what, $colon + 1);
        if (preg_match(self::PROVIDER, $provider) !== 1 || ($model !== null && !ModelId::valid($model))) {
            throw new DomainException(sprintf(t('peer.model_shares.bad_model'), $what));
        }
        return [$provider, $model];
    }

    private static function receiver(?int $principalId, ?string $role): void {
        if (($principalId === null) === ($role === null || $role === '')) {
            throw new DomainException(t('peer.model_shares.one_receiver'));
        }
    }

    /**
     * The models of a provider connected now, each with the kinds it serves: a provider of the installation by its
     * catalog, a provider of the registry (MCP, a neighbour) by its list.
     *
     * @return list<array{string, string, PeerModel}> model, kind, what is told about it
     */
    private function offered(string $provider): array {
        $models = [];
        if ($this->registry->source($provider) !== null) {
            if (!$this->registry->isAvailable($provider)) {
                return [];
            }
            foreach ($this->registry->all()[$provider]['models'] ?? [] as $model) {
                if (ModelId::valid($model->id) && in_array($model->kind, PeerModel::KINDS, true)) {
                    $models[] = [$model->id, $model->kind, self::fromOffered($model)];
                }
            }
            return $models;
        }
        if (!in_array($provider, ($this->connected)(), true)) {
            return [];
        }
        foreach ($this->catalog->models($provider) as $info) {
            if (!ModelId::valid($info->id)) {
                continue;
            }
            foreach (self::kinds($info) as $kind) {
                // spec: brief/models.md#медиа-у-провайдеров-по-ключу — a model of media whose API is not known here is not given
                if (\OpenCCK\Infrastructure\Config\MediaSettings::serves($kind, $provider . ':' . $info->id)) {
                    $models[] = [$info->id, $kind, self::fromInfo($provider, $info, $kind)];
                }
            }
        }
        return $models;
    }

    /**
     * A model of media serves its category; a text model serves chat, and vision and video when it reads them.
     *
     * @return list<string>
     */
    private static function kinds(ModelInfo $info): array {
        $category = OutputCategory::of($info);
        if ($category !== null) {
            return in_array($category, PeerModel::KINDS, true) ? [$category] : [];
        }
        if (!$info->writesText()) {
            return [];
        }
        $kinds = ['chat'];
        foreach (['vision', 'video'] as $kind) {
            if (OutputCategory::fits($kind, $info)) {
                $kinds[] = $kind;
            }
        }
        return $kinds;
    }

    /**
     * Nobody pays for a subscription, a free model or a provider without a price: such a call costs 0 and only the
     * limit of tokens holds it.
     *
     * spec: brief/network.md#расход-и-стоимость-моделей-соседа
     */
    private static function fromInfo(string $provider, ModelInfo $info, string $kind): PeerModel {
        $price = [];
        if ($info->inputPricePerToken !== null) {
            $price['mtok_in'] = $info->inputPricePerToken * 1_000_000.0;
        }
        if ($info->outputPricePerToken !== null) {
            $price['mtok_out'] = $info->outputPricePerToken * 1_000_000.0;
        }
        $free = in_array($provider, ModelRef::SUBSCRIPTIONS, true) || str_ends_with($info->id, ':free') || array_sum($price) <= 0.0;
        return new PeerModel(
            $info->id,
            $kind,
            ModelId::clean($info->name, self::TITLE_MAX),
            self::inputs($info->inputModalities),
            $info->contextLength,
            $info->maxCompletionTokens,
            $info->supportsTools(),
            [],
            [],
            $price,
            $free ? 'none' : 'key',
        );
    }

    /** A model of a neighbour given on keeps what the neighbour said: who pays and the price. */
    private static function fromOffered(OfferedModel $model): PeerModel {
        $price = array_intersect_key($model->price, array_flip(PeerModel::PRICE_UNITS));
        $paid = in_array($model->paid, PeerModel::PAID, true) ? $model->paid : (array_sum($price) > 0.0 ? 'key' : 'none');
        return new PeerModel($model->id, $model->kind, ModelId::clean($model->title, self::TITLE_MAX), self::inputs($model->input), $model->context, $model->maxOutput, $model->tools, [], [], $price, $paid);
    }

    /**
     * @param list<string> $input
     * @return list<string>
     */
    private static function inputs(array $input): array {
        $known = array_values(array_intersect(PeerModel::INPUTS, $input));
        return $known === [] ? ['text'] : $known;
    }

    /**
     * A model under the name the receiver calls it by; under an alias its title is the alias: the title of the catalog
     * would name the real model.
     *
     * spec: brief/network.md#имена-моделей-соседа-и-псевдонимы
     */
    private static function named(PeerModel $about, string $name, bool $alias): PeerModel {
        return new PeerModel($name, $about->kind, $alias ? $name : $about->title, $about->input, $about->context, $about->maxOutput, $about->tools, $about->efforts, $about->voices, $about->price, $about->paid);
    }
}
