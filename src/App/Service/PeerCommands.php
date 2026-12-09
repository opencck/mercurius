<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use DomainException;
use OpenCCK\App\Peer\PeerNetwork;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Repository\PeerRepository;

use function Mercurius\I18n\t;

/**
 * The owner's commands for the network of agents.
 *
 * spec: brief/network.md#опознание-агентов-ключи-ecdsa — the owner lets agents in by the fingerprint of their key and adds peers
 */
final class PeerCommands {
    public function __construct(
        private readonly PeerNetwork $network,
        private readonly PeerRepository $peers,
        /** the models given to peers and received from them; null — this agent gives none */
        private readonly ?\OpenCCK\App\Peer\Models\PeerModelAdmin $models = null,
    ) {}

    /**
     * Old subcommands, still understood for one release: pairing was "allow", sharing a model was "give".
     *
     * spec: brief/glossary.md#имена-хранения
     */
    private const RENAMED = ['allow' => 'pair', 'give' => 'share'];

    public function handle(Member $agentOwner, string $argument): string {
        $parts = preg_split('~\s+~', trim($argument)) ?: [];
        $action = self::RENAMED[$parts[0] ?? ''] ?? ($parts[0] ?? '');
        try {
            return match ($action) {
                '' => $this->network->text(),
                'pair' => $this->pair($parts),
                'revoke' => $this->network->revoke($parts[1] ?? '') ? sprintf(t('service.peer_commands.agent_bolshe_ne_podklyuchitsya'), $parts[1] ?? '') : t('service.peer_commands.takogo_dopuschennogo_agenta_net'),
                'add' => $this->network->add($agentOwner, $parts[1] ?? '', $parts[2] ?? '', $parts[3] ?? '', $parts[4] ?? ''),
                // spec: brief/network.md#вход-по-websocket-и-несколько-ключей — which key a peer sees
                // spec: brief/network.md#подключения-агентов
                'open' => $this->network->open($parts[1] ?? ''),
                'close' => $this->network->closeLink((int) ltrim($parts[1] ?? '0', '#')) ? t('tool.peer_links.closed') : t('tool.peer_links.no_link'),
                'key' => $this->network->useKey($parts[1] ?? '', $parts[2] ?? ''),
                'remove' => $this->network->removePeer($parts[1] ?? '') ? t('service.peer_commands.sosed_udalen') : t('service.peer_commands.takogo_soseda_net'),
                // spec: brief/network.md#справочник-сети — an agent hidden from the directory is counted, not shown
                'hide' => $this->visibility($parts[1] ?? '', true),
                'show' => $this->visibility($parts[1] ?? '', false),
                // spec: brief/network.md#предоставление-и-пределы — the models given to peers and received from them
                'models', 'share', 'take', 'alias', 'limit', 'rename', 'usage' => $this->models($agentOwner, $action, $parts),
                default => t('service.peer_commands.peers_spisok_i_moy_klyuch')
                    . t('service.peer_commands.peer_add_imya_https_adres')
                    . ($this->models === null ? '' : t('peer.models_admin.help')),
            };
        } catch (DomainException $e) {
            return $e->getMessage();
        }
    }

    /**
     * Lets an agent in with the role the owner names; without a role the owner is asked to pick one, nothing is
     * decided for them.
     *
     * spec: brief/network.md#предоставление-и-пределы
     * @param list<string> $parts
     */
    private function pair(array $parts): string {
        $roles = \OpenCCK\App\Peer\Models\PeerModelAdmin::roles();
        $name = $parts[1] ?? '';
        $fingerprint = $parts[2] ?? '';
        $named = $parts[3] ?? null;
        if ($named === null) {
            return sprintf(t('peer.models_admin.pick_role'), $name, $fingerprint, implode(', ', $roles));
        }
        $role = Role::tryFrom($named) ?? throw new DomainException(sprintf(t('peer.models_admin.unknown_role'), $named, implode(', ', $roles)));
        return $this->network->allow($name, $fingerprint, $role);
    }

    /** @param list<string> $parts */
    private function models(Member $agentOwner, string $action, array $parts): string {
        if ($this->models === null) {
            return t('peer.models_admin.no_network');
        }
        $one = $parts[1] ?? '';
        $two = $parts[2] ?? '';
        return match ($action) {
            'models' => $one === '' ? $this->models->given(null) . "\n\n" . $this->models->received() : $this->models->given($one),
            'share' => $this->models->give($agentOwner, $one, $two),
            'take' => $this->models->take($one, $two),
            'alias' => $this->models->alias($one, $two),
            'limit' => $this->models->limit($one, implode(' ', array_slice($parts, 2))),
            'rename' => $this->models->rename($agentOwner, $one, $two),
            default => $this->models->usage($one, $two === '' ? 'day' : $two),
        };
    }

    private function visibility(string $name, bool $hide): string {
        if (preg_match('~^[\w.-]{1,40}$~u', $name) !== 1) {
            return t('service.peer_commands.hide_usage');
        }
        $changed = $this->peers->setHidden($name, $hide);
        return sprintf(t(match (true) {
            $hide && $changed => 'service.peer_commands.hidden',
            $hide => 'service.peer_commands.hidden_already',
            $changed => 'service.peer_commands.shown',
            default => 'service.peer_commands.shown_already',
        }), $name);
    }
}
