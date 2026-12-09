<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Entity;

/**
 * spec: brief/participants.md#новый-посетитель — a new visitor waits for the owner's decision
 */
enum MemberStatus: string {
    case Active = 'active';
    case Pending = 'pending';
    case Rejected = 'rejected';
}
