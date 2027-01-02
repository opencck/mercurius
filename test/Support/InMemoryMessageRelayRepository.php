<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use DateTimeImmutable;
use OpenCCK\Domain\Relay\MessageRelay;
use OpenCCK\Domain\Repository\MessageRelayRepository;

final class InMemoryMessageRelayRepository implements MessageRelayRepository {
    /** @var array<int, MessageRelay> open questions by id */
    public array $relays = [];
    private int $next = 1;

    /** @var array<int, MessageRelay> messages without an answer the agent was not told of */
    public array $untold = [];

    public function create(string $messenger, string $recipientChatId, int $recipientMemberId, int $originConversationId, int $originMemberId, ?int $originRunId, string $question, ?string $messageId = null, bool $expectsReply = true, bool $trusted = false): int {
        $id = $this->next++;
        $made = new MessageRelay($id, $messenger, $recipientChatId, $recipientMemberId, $originConversationId, $originMemberId, $originRunId, $question, $messageId, $trusted, new DateTimeImmutable());
        if (!$expectsReply) {
            $this->untold[$id] = $made;
            return $id;
        }
        foreach ($this->relays as $old => $relay) {
            if ($relay->messenger === $messenger && $relay->recipientChatId === $recipientChatId && $relay->originConversationId === $originConversationId) {
                unset($this->relays[$old]);
            }
        }
        $this->relays[$id] = $made;
        return $id;
    }

    public function takeOpen(string $messenger, string $recipientChatId, DateTimeImmutable $since, ?string $quoted = null): ?MessageRelay {
        $open = array_filter($this->relays, static fn(MessageRelay $r): bool => $r->messenger === $messenger && $r->recipientChatId === $recipientChatId && ($quoted === null || $r->messageId === null || $r->messageId === $quoted));
        $exact = array_filter($open, static fn(MessageRelay $r): bool => $quoted !== null && $r->messageId === $quoted);
        $taken = array_values($exact === [] ? $open : $exact)[0] ?? null;
        if ($taken !== null) {
            unset($this->relays[$taken->id]);
        }
        return $taken;
    }

    public function takeUntold(string $messenger, string $recipientChatId, int $recipientMemberId, DateTimeImmutable $since, int $limit): array {
        $found = array_filter($this->untold, static fn(MessageRelay $r): bool => $r->messenger === $messenger && $r->recipientChatId === $recipientChatId && $r->recipientMemberId === $recipientMemberId);
        $this->untold = array_diff_key($this->untold, $found);
        return array_slice(array_values(array_filter($found, static fn(MessageRelay $r): bool => $r->createdAt >= $since)), -$limit);
    }

    public function tell(string $messenger, string $recipientChatId, string $messageId): bool {
        foreach ([...$this->untold, ...$this->relays] as $relay) {
            if ($relay->messenger === $messenger && $relay->recipientChatId === $recipientChatId && $relay->messageId === $messageId) {
                unset($this->untold[$relay->id]);
                return true;
            }
        }
        return false;
    }

    public function prune(int $days): void {}
}
