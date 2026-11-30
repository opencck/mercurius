<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Model;

/**
 * What one provider tells of what is left: the lines of its windows and balance, or a note why there are none (it does
 * not report, it failed, it took too long), and the pauses of its models now.
 *
 * spec: brief/models.md#остатки-подписок-и-ключей
 */
final class ProviderQuota {
    /**
     * @param list<string> $lines
     * @param list<string> $pauses
     */
    public function __construct(
        public readonly string $provider,
        public readonly array $lines = [],
        public readonly ?string $note = null,
        public readonly array $pauses = [],
    ) {}

    /** @param list<string> $pauses */
    public function withPauses(array $pauses): self {
        return new self($this->provider, $this->lines, $this->note, $pauses);
    }
}
