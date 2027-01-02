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
 * spec: brief/members.md#новый-посетитель
 */
final class SenderResolver {
    public function __construct(
        private readonly MemberRepository $members,
        /** the owner's accounts from the configuration, or the channel of the one account */
        private readonly AgentOwnerAccounts|string $agentOwnerMessenger,
        private readonly string $agentOwnerExternalId = '',
        private readonly ?VisitorService $visitors = null,
    ) {}

    /** Whether the account is of an active member; nobody is made or changed. */
    public function active(string $messenger, string $externalId): bool {
        return $this->members->findByMessengerAccount($messenger, $externalId)?->status === \OpenCCK\Domain\Entity\MemberStatus::Active;
    }

    public function resolve(string $messenger, string $externalId, ?string $displayName): ?Member {
        $member = $this->members->findByMessengerAccount($messenger, $externalId);
        if ($member !== null) {
            return $member;
        }
        // spec: brief/members.md#связь-аккаунтов — every configured account of the owner is the owner's
        $owns = $this->agentOwnerMessenger instanceof AgentOwnerAccounts
            ? $this->agentOwnerMessenger->owns($messenger, $externalId)
            : $messenger === $this->agentOwnerMessenger && $externalId === $this->agentOwnerExternalId;
        if ($owns) {
            return $this->members->ensureAgentOwner($messenger, $externalId, $displayName);
        }
        return null;
    }

    public function resolveMessage(IncomingMessage $message): ?Member {
        $member = $this->resolve($message->messenger, $message->userId, $message->displayName ?? $message->userName);
        if ($member !== null || $this->visitors === null || !$message->isPrivateChat) {
            return $member;
        }
        return $this->visitors->admit($message);
    }
}
