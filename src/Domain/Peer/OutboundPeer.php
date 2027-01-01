<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Peer;

/**
 * An outbound peer: a peer this agent connects to. The token of its entrance is a vault secret by name, its public key
 * is pinned when it is added and checks its answers.
 *
 * spec: brief/network.md#как-сделано-связь-двух-агентов
 */
final class OutboundPeer implements \Mercurius\Peer\PeerEndpoint {
    /** why a peer is suspended: an answer at its address was signed with another key */
    public const KEY_MISMATCH = 'key_mismatch';

    /** @param array<array-key, mixed>|null $card */
    public function __construct(
        public readonly string $name,
        public readonly string $url,
        public readonly string $secret,
        public readonly string $publicKey,
        public readonly ?array $card,
        /** the name of this agent's key it presents to the peer; '' — the main key */
        public readonly string $identity = '',
        /** the connection to it is kept: opened again after a drop or a restart */
        public readonly bool $keep = false,
        /** since when it gets no token; null — it is not suspended */
        public readonly ?\DateTimeImmutable $suspendedAt = null,
        public readonly ?string $suspendedReason = null,
    ) {}

    /** spec: brief/network.md#приостановка-соседа */
    public function suspended(): bool {
        return $this->suspendedAt !== null;
    }

    public function peerName(): string {
        return $this->name;
    }

    public function peerUrl(): string {
        return $this->url;
    }

    public function peerPublicKey(): string {
        return $this->publicKey;
    }

    public function peerCard(): ?array {
        return $this->card;
    }

    public function peerIdentity(): string {
        return $this->identity;
    }
}
