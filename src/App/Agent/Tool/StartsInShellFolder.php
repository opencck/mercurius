<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool;

use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Entity\Member;

/**
 * A command whose call may leave the folder out: it is filled in from the conversation before anything else of the call is
 * prepared, so the card, the grant and the checks of its place see the folder it runs in.
 *
 * spec: brief/connections.md#текущий-каталог-оболочки
 */
interface StartsInShellFolder {
    /**
     * @param array<string, mixed> $args the validated arguments
     * @return array<string, mixed>
     */
    public function startIn(array $args, Member $member, MemberPolicy $policy, int $conversationId): array;
}
