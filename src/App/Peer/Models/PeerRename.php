<?php

declare(strict_types=1);

namespace OpenCCK\App\Peer\Models;

use DomainException;
use Mercurius\Peer\AgentIdentity;
use OpenCCK\App\Agent\Model\ProviderPauses;
use OpenCCK\App\Peer\PeerNetwork;
use OpenCCK\App\Settings\SettingsCatalog;
use OpenCCK\App\Settings\SettingsService;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\PeerRepository;

use function Mercurius\I18n\t;

/**
 * The provider of a neighbour is named by the neighbour: "peer-" and the name given by `/peer add`, or, for an agent
 * that is only admitted, its admission name. Two agents with one name are told apart by the start of the fingerprint.
 * Renaming the neighbour renames the provider in the lists of models, the roles, the conversations and the pauses;
 * the history (calls, runs) keeps the name it had.
 *
 * spec: brief/network.md#имена-моделей-соседа-и-псевдонимы
 */
final class PeerRename {
    public const PREFIX = 'peer-';
    /** the name part of a provider is at most 40 characters, as a neighbour name */
    private const NAME_MAX = 40;

    public function __construct(
        private readonly PeerRepository $peers,
        private readonly SettingsService $settings,
        private readonly ProviderPauses $pauses,
        /** @var ?\Closure(string): void the provider of the neighbour's models takes the new name: by fingerprint */
        private readonly ?\Closure $renamed = null,
    ) {}

    /** The provider of the agent with this key; null for an agent this one does not know. */
    public function providerOf(string $fingerprint): ?string {
        $name = $this->nameOf($fingerprint);
        return $name === null ? null : self::PREFIX . $name;
    }

    /**
     * Renames a neighbour (or an agent that is only admitted) and every list that names its models.
     *
     * @return int how many places were rewritten
     * @throws DomainException the old name is not known or the new one is taken or not a name
     */
    public function rename(Member $agentOwner, string $old, string $new): int {
        if (preg_match(PeerNetwork::NAME_PATTERN, $new) !== 1) {
            throw new DomainException(t('peer.peer_network.imya_soseda_latinitsa_tsifry_defis'));
        }
        $fingerprint = null;
        $admission = false;
        $peer = $this->peers->peer($old);
        if ($peer !== null) {
            $fingerprint = AgentIdentity::fingerprintOf($peer->publicKey);
        } else {
            foreach ($this->peers->keys() as $key) {
                if (!$key['revoked'] && self::clean($key['name']) === $old) {
                    $fingerprint = $key['fingerprint'];
                    $old = $key['name'];
                    $admission = true;
                    break;
                }
            }
            if ($fingerprint === null) {
                throw new DomainException(sprintf(t('peer.peer_network.soseda_net'), $old));
            }
        }
        if ($new !== $old && $this->taken($new, $fingerprint)) {
            throw new DomainException(sprintf(t('peer.peer_rename.taken'), $new));
        }
        $from = $fingerprint === null ? self::PREFIX . $old : ($this->providerOf($fingerprint) ?? self::PREFIX . $old);

        $rows = $this->peers->renameNeighbour($old, $new, $admission);
        $to = $fingerprint === null ? self::PREFIX . $new : ($this->providerOf($fingerprint) ?? self::PREFIX . $new);
        if ($to !== $from) {
            $rows += $this->peers->renameProvider($from, $to);
        }
        $rows += $this->rewriteSettings($agentOwner, $from, $to) + $this->pauses->rekey($from, $to);
        if ($fingerprint !== null && $this->renamed !== null) {
            ($this->renamed)($fingerprint);
        }
        return $rows;
    }

    /** Replaces the provider $from by $to in a list of "provider:model": the colon ends the name. */
    public static function rewrite(string $value, string $from, string $to): string {
        return preg_replace('~(^|[,;\s])' . preg_quote($from, '~') . ':~', '${1}' . $to . ':', $value) ?? $value;
    }

    private function rewriteSettings(Member $agentOwner, string $from, string $to): int {
        $count = 0;
        foreach (array_keys(SettingsCatalog::ALL) as $key) {
            if (SettingsCatalog::secret($key)) {
                continue;
            }
            $value = $this->settings->current($key) ?? '';
            if (!str_contains($value, $from . ':')) {
                continue;
            }
            $rewritten = self::rewrite($value, $from, $to);
            if ($rewritten !== $value) {
                $this->settings->set($agentOwner, $key, $rewritten);
                $count++;
            }
        }
        return $count;
    }

    private function nameOf(string $fingerprint): ?string {
        foreach ($this->peers->peers() as $peer) {
            if (AgentIdentity::fingerprintOf($peer->publicKey) === $fingerprint) {
                return $peer->name;
            }
        }
        foreach ($this->peers->keys() as $key) {
            if ($key['fingerprint'] !== $fingerprint || $key['revoked']) {
                continue;
            }
            return self::firstFree(self::clean($key['name']), $fingerprint, fn(string $name): bool => !$this->taken($name, $fingerprint));
        }
        return null;
    }

    /**
     * The name itself, or, while another agent holds it, the name with a longer and longer start of the fingerprint:
     * a neighbour may be named so that it holds the suffixed name too. The last one (32 characters of the hash) is
     * taken whatever $free says.
     *
     * @param \Closure(string): bool $free
     */
    public static function firstFree(string $name, string $fingerprint, \Closure $free): string {
        if ($free($name)) {
            return $name;
        }
        $hex = str_replace('SHA256:', '', $fingerprint);
        foreach ([8, 16, 24] as $length) {
            $candidate = substr($name, 0, self::NAME_MAX - 1 - $length) . '-' . substr($hex, 0, $length);
            if ($free($candidate)) {
                return $candidate;
            }
        }
        return substr($name, 0, self::NAME_MAX - 33) . '-' . substr($hex, 0, 32);
    }

    /** The name is used by another agent: a neighbour or an admission. */
    private function taken(string $name, ?string $fingerprint): bool {
        foreach ($this->peers->peers() as $peer) {
            if ($peer->name === $name && ($fingerprint === null || AgentIdentity::fingerprintOf($peer->publicKey) !== $fingerprint)) {
                return true;
            }
        }
        foreach ($this->peers->keys() as $key) {
            if ($key['fingerprint'] !== $fingerprint && self::clean($key['name']) === $name) {
                return true;
            }
        }
        return false;
    }

    /** An admission name as a provider name: lower case, other characters as hyphens. */
    private static function clean(string $name): string {
        $clean = trim(preg_replace('~[^a-z0-9_-]+~', '-', strtolower($name)) ?? '', '-_');
        return substr($clean === '' ? 'agent' : $clean, 0, self::NAME_MAX);
    }
}
