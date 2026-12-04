<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Mercurius\Messenger\IncomingMessage;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\MemberRepository;

/**
 * Who is writing — a person or another agent. The owner is recognised by the configured channel account
 * and created on first contact. A stranger writing in a private chat becomes a pending visitor shown to the owner;
 * without the visitor service, or in a group, a stranger is refused.
 *
 * spec: brief/participants.md#участники-люди-и-агенты
 */
final class AccessService {
    public function __construct(
        private readonly MemberRepository $principals,
        /** the owner's accounts from the configuration, or the channel of the one account */
        private readonly OwnerAccounts|string $ownerChannel,
        private readonly string $ownerExternalId = '',
        private readonly ?VisitorService $visitors = null,
    ) {}

    public function resolve(string $channel, string $externalId, ?string $displayName): ?Member {
        $principal = $this->principals->findByIdentity($channel, $externalId);
        if ($principal !== null) {
            return $principal;
        }
        // spec: brief/participants.md#связь-учётных-записей — every configured account of the owner is the owner's
        $owns = $this->ownerChannel instanceof OwnerAccounts
            ? $this->ownerChannel->owns($channel, $externalId)
            : $channel === $this->ownerChannel && $externalId === $this->ownerExternalId;
        if ($owns) {
            return $this->principals->ensureOwner($channel, $externalId, $displayName);
        }
        return null;
    }

    public function resolveMessage(IncomingMessage $message): ?Member {
        $principal = $this->resolve($message->channel, $message->userId, $message->displayName ?? $message->userName);
        if ($principal !== null || $this->visitors === null || !$message->isPrivateChat) {
            return $principal;
        }
        return $this->visitors->admit($message);
    }
}
