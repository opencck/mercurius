<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Mercurius\Messenger\IncomingMessage;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\MemberRepository;

/**
 * Who is writing — a person or another agent. The owner is recognised by the configured channel account
 * and created on first contact. A visitor writing in a private chat becomes a pending visitor shown to the owner;
 * without the visitor service, or in a group, a visitor is refused.
 *
 * spec: brief/participants.md#участники-люди-и-агенты
 */
final class SenderResolver {
    public function __construct(
        private readonly MemberRepository $members,
        /** the owner's accounts from the configuration, or the channel of the one account */
        private readonly AgentOwnerAccounts|string $agentOwnerChannel,
        private readonly string $agentOwnerExternalId = '',
        private readonly ?VisitorService $visitors = null,
    ) {}

    public function resolve(string $channel, string $externalId, ?string $displayName): ?Member {
        $member = $this->members->findByMessengerAccount($channel, $externalId);
        if ($member !== null) {
            return $member;
        }
        // spec: brief/participants.md#связь-аккаунтов — every configured account of the owner is the owner's
        $owns = $this->agentOwnerChannel instanceof AgentOwnerAccounts
            ? $this->agentOwnerChannel->owns($channel, $externalId)
            : $channel === $this->agentOwnerChannel && $externalId === $this->agentOwnerExternalId;
        if ($owns) {
            return $this->members->ensureAgentOwner($channel, $externalId, $displayName);
        }
        return null;
    }

    public function resolveMessage(IncomingMessage $message): ?Member {
        $member = $this->resolve($message->channel, $message->userId, $message->displayName ?? $message->userName);
        if ($member !== null || $this->visitors === null || !$message->isPrivateChat) {
            return $member;
        }
        return $this->visitors->admit($message);
    }
}
