<?php

declare(strict_types=1);

namespace OpenCCK\App\Peer\Models;

use Closure;
use DomainException;
use OpenCCK\App\Agent\Model\ProviderRegistry;
use OpenCCK\Domain\Agent\ModelRef;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Permission;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Repository\MemberRepository;

use function Mercurius\I18n\t;

/**
 * What the owner and the agent do with the models given to neighbours: give, take, alias, limit, rename; what is
 * given, what is received from neighbours and what was spent at a neighbour. The commands /peer and the tool
 * peer_models answer the same through it. A receiver is an agent let in by name or a role ("role:<role>"); a neighbour
 * that is not let in gets nothing until the owner picks it a role. Every change tells the receivers it touches to read
 * their lists again.
 *
 * spec: brief/network.md#предоставление-и-пределы
 * The references have no models given to neighbours: an A2A neighbour of hermes only takes tasks.
 */
final class PeerModelAdmin {
    private const ROLE = 'role:';
    private const LIMIT_ARG = '~^(usd|tokens|period)=(\S+)$~';

    /**
     * @param Closure(): list<string> $connected the providers of the installation that have a key or a module now
     * @param Closure(string): ?string $neighbour the fingerprint of a neighbour by its name, whether it is let in or not
     * @param ?Closure(?int, ?string): void $changed tells the receivers of a participant or a role (both null — every
     *        agent) to read their lists again
     * @param ?Closure(Member, string, string): int $rename renames a neighbour and its provider: how many places changed
     * @param ?Closure(string, string): ?array<array-key, mixed> $usageAt the answer of a neighbour to ModelUsage
     * @param ?Closure(string, int): array{calls: int, tokens: int, usd: ?float} $own this agent's count of the calls of a
     *        provider of a neighbour since a time: tokens and what the neighbour said they cost
     */
    public function __construct(
        private readonly ModelShares $shares,
        private readonly ModelLedger $ledger,
        private readonly MemberRepository $members,
        private readonly ProviderRegistry $registry,
        private readonly Closure $connected,
        private readonly Closure $neighbour,
        private readonly ?Closure $changed = null,
        private readonly ?Closure $rename = null,
        private readonly ?Closure $usageAt = null,
        private readonly ?Closure $own = null,
    ) {}

    /**
     * Gives a provider or a model; the answer says who pays for the calls.
     *
     * spec: brief/network.md#расход-и-стоимость-моделей-соседа
     * @throws DomainException
     */
    public function give(Member $by, string $target, string $what): string {
        [$principal, $role, $who] = $this->target($target);
        $provider = $this->provider($what);
        $this->shares->give($principal?->id, $role, $what, $by->id);
        $this->changed($principal?->id, $role);
        $text = sprintf(t('peer.models_admin.given'), $who, trim($what)) . ' ' . $this->pays($provider);
        if ($role !== null) {
            $text .= sprintf(t('peer.models_admin.role_count'), $role, count(array_filter($this->members->all(), static fn(Member $m): bool => $m->type === MemberType::Agent && $m->role->value === $role)));
        }
        return $text;
    }

    /** @throws DomainException */
    public function take(string $target, string $what): string {
        [$principal, $role, $who] = $this->target($target);
        if (!$this->shares->take($principal?->id, $role, $what)) {
            return t('peer.models_admin.not_given');
        }
        $this->changed($principal?->id, $role);
        return sprintf(t('peer.models_admin.taken'), $who, trim($what));
    }

    /**
     * The name every receiver calls a model by; "-" takes it off.
     *
     * spec: brief/network.md#имена-моделей-соседа-и-псевдонимы
     * @throws DomainException
     */
    public function alias(string $ref, string $alias): string {
        $ref = trim($ref);
        $alias = trim($alias);
        $this->shares->alias($ref, $alias === '-' ? null : $alias);
        $this->changed(null, null);
        return $alias === '-' ? sprintf(t('peer.models_admin.alias_off'), $ref) : sprintf(t('peer.models_admin.alias_set'), $ref, $alias);
    }

    /**
     * The limit of a participant or a role from "usd=… tokens=… period=day|week|month"; "-" takes it off. The period
     * is a day unless named.
     *
     * @throws DomainException
     */
    public function limit(string $target, string $spec): string {
        [$principal, $role, $who] = $this->target($target);
        $spec = trim($spec);
        if ($spec === '-') {
            $this->shares->limit($principal?->id, $role, null, null);
            $this->changed($principal?->id, $role);
            return sprintf(t('peer.models_admin.limit_off'), $who);
        }
        $usd = null;
        $tokens = null;
        $period = 'day';
        foreach (preg_split('~\s+~', $spec) ?: [] as $part) {
            if (preg_match(self::LIMIT_ARG, $part, $m) !== 1
                || ($m[1] === 'usd' && !is_numeric($m[2]))
                || ($m[1] === 'tokens' && !ctype_digit($m[2]))) {
                throw new DomainException(sprintf(t('peer.models_admin.bad_limit_arg'), $part));
            }
            match ($m[1]) {
                'usd' => $usd = (float) $m[2],
                'tokens' => $tokens = (int) $m[2],
                default => $period = $m[2],
            };
        }
        if ($usd === null && $tokens === null) {
            throw new DomainException(sprintf(t('peer.models_admin.bad_limit_arg'), $spec));
        }
        $this->shares->limit($principal?->id, $role, $usd, $tokens, $period);
        $this->changed($principal?->id, $role);
        $text = sprintf(t('peer.models_admin.limit_set'), $who, self::limitText($usd, $tokens, $period));
        if ($usd !== null && $this->givesUnpriced($principal?->id, $role)) {
            // spec: brief/network.md#расход-и-стоимость-моделей-соседа — nobody pays for a subscription: only tokens hold it
            $text .= t('peer.models_admin.tokens_only');
        }
        return $text;
    }

    /**
     * Renames a neighbour; its provider here takes the new name.
     *
     * spec: brief/network.md#имена-моделей-соседа-и-псевдонимы
     * @throws DomainException
     */
    public function rename(Member $owner, string $old, string $new): string {
        if ($this->rename === null) {
            throw new DomainException(t('peer.models_admin.no_network'));
        }
        return sprintf(t('peer.models_admin.renamed'), $old, $new, ($this->rename)($owner, trim($old), trim($new)));
    }

    /**
     * What is given: grants, aliases, limits and what each agent used in its period; with $target — of that receiver.
     *
     * @throws DomainException
     */
    public function given(?string $target): string {
        $only = $target === null || trim($target) === '' ? null : $this->target($target);
        $lines = [];
        foreach ($this->shares->all() as $grant) {
            if ($only !== null && ($grant['principal'] !== $only[0]?->id || $grant['role'] !== $only[1])) {
                continue;
            }
            $lines[] = sprintf(t('peer.models_admin.grant_row'), $this->who($grant['principal'], $grant['role']), $grant['what']);
        }
        if ($lines === []) {
            return t('peer.models_admin.given_none');
        }
        $lines = [t('peer.models_admin.given_head'), ...$lines];
        foreach ($this->shares->aliases() as $ref => $alias) {
            $lines[] = sprintf(t('peer.models_admin.alias_row'), $ref, $alias);
        }
        foreach ($this->members->all() as $member) {
            if ($member->type !== MemberType::Agent || ($only !== null && $only[0]?->id !== $member->id && $only[1] !== $member->role->value)) {
                continue;
            }
            $state = $this->ledger->state($member);
            if ($state['usd'] !== null || $state['tokens'] !== null) {
                $lines[] = sprintf(t('peer.models_admin.limit_row'), $this->who($member->id, null), self::limitText($state['usd'], $state['tokens'], $state['period']));
            }
            if ($state['usedTokens'] > 0 || $state['usedUsd'] > 0.0) {
                $lines[] = sprintf(t('peer.models_admin.used_row'), $this->who($member->id, null), self::n($state['usedTokens']), self::usd($state['usedUsd']));
            }
        }
        return implode("\n", $lines);
    }

    /** The neighbours that give this agent models: whether each can be called now and its models. */
    public function received(): string {
        $lines = [];
        foreach ($this->registry->all() as $provider => $about) {
            if ($about['source'] !== ProviderRegistry::PEER) {
                continue;
            }
            $models = implode(', ', array_map(static fn(\OpenCCK\App\Agent\Model\OfferedModel $m): string => $m->id . ($m->kind === 'chat' ? '' : ' (' . $m->kind . ')'), $about['models']));
            $lines[] = sprintf(t('peer.models_admin.received_row'), $provider, $about['available'] ? t('peer.models_admin.available') : $about['reason'], $models === '' ? '—' : $models);
        }
        return $lines === [] ? t('peer.models_admin.received_none') : implode("\n", [t('peer.models_admin.received_head'), ...$lines]);
    }

    /**
     * What the neighbour counts for this agent in a period, beside this agent's own count; a neighbour that does not
     * answer is named, and the own count is shown all the same.
     *
     * spec: brief/network.md#расход-и-стоимость-моделей-соседа — the counts are compared
     * @throws DomainException
     */
    public function usage(string $peer, string $period): string {
        $provider = str_starts_with($peer, PeerModelProviders::PREFIX) ? trim($peer) : PeerModelProviders::PREFIX . trim($peer);
        if ($this->registry->source($provider) !== ProviderRegistry::PEER) {
            throw new DomainException(sprintf(t('peer.models_admin.no_such_neighbour'), $provider));
        }
        $period = in_array($period, ModelShares::PERIODS, true) ? $period : 'day';
        $answer = $this->usageAt === null ? null : ($this->usageAt)($provider, $period);
        $lines = [];
        if ($answer === null) {
            $lines[] = sprintf(t('peer.models_admin.usage_down'), $provider);
        } else {
            $lines[] = sprintf(t('peer.models_admin.usage_head'), $provider, $period);
            /** @var mixed $models */
            $models = $answer['models'] ?? [];
            /** @var mixed $row */
            foreach (is_array($models) ? $models : [] as $row) {
                /** @var mixed $model */
                $model = is_array($row) ? $row['model'] ?? null : null;
                if (is_array($row) && is_string($model)) {
                    $lines[] = sprintf(t('peer.models_admin.usage_row'), $model, self::int($row['calls'] ?? 0), self::n(self::int($row['tokens'] ?? 0)), self::usd(self::float($row['usd'] ?? 0.0)));
                }
            }
            foreach (PeerModelProviders::quotaLines($answer) as $line) {
                $lines[] = '• ' . $line;
            }
        }
        if ($this->own !== null) {
            [$since] = ModelLedger::bounds($period, time());
            $own = ($this->own)($provider, $since);
            $lines[] = sprintf(t('peer.models_admin.usage_own'), $own['calls'], self::n($own['tokens']), $own['usd'] === null ? '?' : self::usd($own['usd']));
        }
        return implode("\n", $lines);
    }

    /**
     * A receiver: an agent let in, by name, or a role.
     *
     * @return array{?Member, ?string, string} the participant, the role, how to name them
     * @throws DomainException
     */
    private function target(string $target): array {
        $target = trim($target);
        if (str_starts_with($target, self::ROLE)) {
            $role = substr($target, strlen(self::ROLE));
            if (Role::tryFrom($role) === null) {
                throw new DomainException(sprintf(t('peer.models_admin.unknown_role'), $role, implode(', ', self::roles())));
            }
            return [null, $role, sprintf(t('peer.models_admin.role_who'), $role)];
        }
        foreach ($this->members->all() as $member) {
            if ($member->type === MemberType::Agent && $member->displayName === $target) {
                return [$member, null, $target];
            }
        }
        $fingerprint = $target === '' ? null : ($this->neighbour)($target);
        if ($fingerprint !== null) {
            // spec: brief/network.md#предоставление-и-пределы — the owner picks the role of a neighbour before it gets anything
            throw new DomainException(sprintf(t('peer.models_admin.admit_first'), $target, $target, $fingerprint, implode(', ', self::roles())));
        }
        throw new DomainException(sprintf(t('peer.models_admin.unknown_target'), $target));
    }

    /**
     * The roles an agent may take: of the list, with tools.
     *
     * @return list<string>
     */
    public static function roles(): array {
        return array_values(array_map(static fn(Role $r): string => $r->value, array_filter(Role::grantable(), static fn(Role $r): bool => $r->may(Permission::Tools))));
    }

    /** @throws DomainException the provider is not connected here */
    private function provider(string $what): string {
        $provider = explode(':', trim($what), 2)[0];
        $known = [...($this->connected)(), ...array_keys($this->registry->all())];
        if (!in_array($provider, $known, true)) {
            throw new DomainException(sprintf(t('peer.models_admin.unknown_provider'), $provider, implode(', ', array_unique($known))));
        }
        return $provider;
    }

    private function pays(string $provider): string {
        return match (true) {
            $this->registry->source($provider) === ProviderRegistry::PEER => sprintf(t('peer.models_admin.pays_neighbour'), $provider),
            // spec: brief/internet.md#модуль-whisper-без-настройки — a module of this host costs no money
            $this->registry->source($provider) === ProviderRegistry::MODULE => sprintf(t('peer.models_admin.pays_module'), $provider),
            in_array($provider, ModelRef::SUBSCRIPTIONS, true) => sprintf(t('peer.models_admin.pays_subscription'), $provider),
            default => sprintf(t('peer.models_admin.pays_key'), $provider),
        };
    }

    /** Whether a participant or a role is given a model nobody pays for: a subscription or a neighbour's free one. */
    private function givesUnpriced(?int $principal, ?string $role): bool {
        foreach ($this->shares->all() as $grant) {
            if ($grant['principal'] === $principal && $grant['role'] === $role
                && in_array(explode(':', $grant['what'], 2)[0], ModelRef::SUBSCRIPTIONS, true)) {
                return true;
            }
        }
        return false;
    }

    private function who(?int $principal, ?string $role): string {
        if ($role !== null) {
            return sprintf(t('peer.models_admin.role_who'), $role);
        }
        $member = $principal === null ? null : $this->members->find($principal);
        return $member->displayName ?? '#' . (string) $principal;
    }

    private function changed(?int $principal, ?string $role): void {
        if ($this->changed !== null) {
            ($this->changed)($principal, $role);
        }
    }

    private static function limitText(?float $usd, ?int $tokens, string $period): string {
        $parts = [];
        if ($usd !== null) {
            $parts[] = self::usd($usd);
        }
        if ($tokens !== null) {
            $parts[] = sprintf(t('peer.models_admin.tokens'), self::n($tokens));
        }
        return sprintf(t('peer.models_admin.per_period'), implode(', ', $parts), $period);
    }

    private static function int(mixed $value): int {
        return is_int($value) ? $value : (is_float($value) ? (int) $value : 0);
    }

    private static function float(mixed $value): float {
        return is_int($value) || is_float($value) ? (float) $value : 0.0;
    }

    private static function usd(float $value): string {
        return sprintf('$%.4f', $value);
    }

    private static function n(int $value): string {
        return number_format($value, 0, '.', ' ');
    }
}
