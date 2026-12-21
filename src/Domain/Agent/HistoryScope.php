<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Agent;

/**
 * Which past conversations a reader may search: all of them (the owner in a private chat) or one chat's.
 *
 * spec: brief/members.md#контекст-по-месту-и-аудитории — the narrowest listener decides
 */
final class HistoryScope {
    private function __construct(
        public readonly ?string $messenger,
        public readonly ?string $chatId,
        /** @var list<int> members whose conversations are left out of all: former owners */
        public readonly array $hidden = [],
        /** @var list<string> other chats of the same messenger it sees, by the beginning of their ids */
        public readonly array $prefixes = [],
    ) {}

    /**
     * @param list<int> $hidden members whose conversations stay out: former owners keep their private chats
     */
    public static function all(array $hidden = []): self {
        return new self(null, null, $hidden);
    }

    /**
     * @param list<string> $prefixes the beginnings of the ids of other chats of the messenger it sees too: the runs of
     *        the jobs of a project ("job-12-"); letters, digits, "-" and "_" only
     */
    public static function chat(string $messenger, string $chatId, array $prefixes = []): self {
        return new self($messenger, $chatId, [], array_values(array_filter($prefixes, static fn(string $p): bool => preg_match('/^[A-Za-z0-9_-]{1,64}$/', $p) === 1)));
    }

    public function isAll(): bool {
        return $this->messenger === null;
    }

    public function allows(string $messenger, string $chatId): bool {
        if ($this->messenger === null) {
            return true;
        }
        if ($this->messenger !== $messenger) {
            return false;
        }
        if ($this->chatId === $chatId) {
            return true;
        }
        foreach ($this->prefixes as $prefix) {
            if (str_starts_with($chatId, $prefix)) {
                return true;
            }
        }
        return false;
    }
}
