<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Repository\KnownVoiceRepository;

final class InMemoryKnownVoiceRepository implements KnownVoiceRepository {
    /** @var array<int, array{id: int, member: int, name: string, model: string, nonce: string, ciphertext: string, samples: int}> */
    public array $rows = [];
    private int $next = 1;

    public function ofMember(int $memberId): array {
        $found = array_values(array_filter($this->rows, static fn(array $r): bool => $r['member'] === $memberId));
        usort($found, static fn(array $a, array $b): int => strcmp(mb_strtolower((string) $a['name']), mb_strtolower((string) $b['name'])));
        return $found;
    }

    public function find(int $memberId, string $name): ?array {
        foreach ($this->rows as $r) {
            if ($r['member'] === $memberId && mb_strtolower($r['name']) === mb_strtolower($name)) {
                return $r;
            }
        }
        return null;
    }

    public function count(): int {
        return count($this->rows);
    }

    public function add(int $memberId, string $name, string $model, string $nonce, string $ciphertext): int {
        $id = $this->next++;
        $this->rows[$id] = ['id' => $id, 'member' => $memberId, 'name' => $name, 'model' => $model, 'nonce' => $nonce, 'ciphertext' => $ciphertext, 'samples' => 1];
        return $id;
    }

    public function update(int $id, string $model, string $nonce, string $ciphertext, int $samples): void {
        $this->rows[$id] = ['model' => $model, 'nonce' => $nonce, 'ciphertext' => $ciphertext, 'samples' => $samples] + $this->rows[$id];
    }

    public function delete(int $memberId, string $name): bool {
        $found = $this->find($memberId, $name);
        if ($found === null) {
            return false;
        }
        unset($this->rows[$found['id']]);
        return true;
    }
}
