<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Agent;

/**
 * Which past conversations a reader may search: all of them (the owner in a private chat) or one chat's.
 *
 * spec: brief/participants.md#контекст-по-месту-и-аудитории — the narrowest listener decides
 */
final class HistoryScope {
    private function __construct(
        public readonly ?string $messenger,
        public readonly ?string $chatId,
        /** @var list<int> members whose conversations are left out of all: former owners */
        public readonly array $hidden = [],
    ) {}

    /**
     * @param list<int> $hidden members whose conversations stay out: former owners keep their private chats
     */
    public static function all(array $hidden = []): self {
        return new self(null, null, $hidden);
    }

    public static function chat(string $messenger, string $chatId): self {
        return new self($messenger, $chatId);
    }

    public function isAll(): bool {
        return $this->messenger === null;
    }

    public function allows(string $messenger, string $chatId): bool {
        return $this->messenger === null || ($this->messenger === $messenger && $this->chatId === $chatId);
    }
}
