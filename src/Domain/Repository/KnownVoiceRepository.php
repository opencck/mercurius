<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

/**
 * Known voices of members: a name and an encrypted voiceprint each. The repository never sees a print in the clear.
 *
 * spec: brief/internet.md#известные-голоса
 */
interface KnownVoiceRepository {
    /**
     * @return list<array{id: int, member: int, name: string, model: string, nonce: string, ciphertext: string, samples: int}>
     *         the member's voices, by name
     */
    public function ofMember(int $memberId): array;

    /**
     * The member's voice by its name (case aside); null — none.
     *
     * @return ?array{id: int, member: int, name: string, model: string, nonce: string, ciphertext: string, samples: int}
     */
    public function find(int $memberId, string $name): ?array;

    public function count(): int;

    /** A new voice; its id. */
    public function add(int $memberId, string $name, string $model, string $nonce, string $ciphertext): int;

    /** A voice's print and the number of samples in it, replaced. */
    public function update(int $id, string $model, string $nonce, string $ciphertext, int $samples): void;

    public function delete(int $memberId, string $name): bool;
}
