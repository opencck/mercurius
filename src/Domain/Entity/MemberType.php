<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Entity;

/**
 * The type of a member: a person or another agent.
 *
 * spec: brief/participants.md#кто-такой-участник
 */
enum MemberType: string {
    case Human = 'human';
    case Agent = 'agent';
}
