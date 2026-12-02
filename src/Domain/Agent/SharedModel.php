<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Agent;

use Mercurius\Peer\Models\PeerModel;

/**
 * A model a participant of A2A may call here: the name it is called by (the alias, or the reference), the model of
 * this agent behind it and what the participant is told about it.
 *
 * spec: brief/network.md#предоставление-и-пределы
 */
final class SharedModel {
    public function __construct(
        /** the name the receiver calls it by */
        public readonly string $name,
        /** the model here: "provider:model" */
        public readonly string $ref,
        /** one of PeerModel::KINDS */
        public readonly string $kind,
        public readonly PeerModel $about,
    ) {}
}
