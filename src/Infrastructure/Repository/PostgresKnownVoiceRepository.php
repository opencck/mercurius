<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresByteA;
use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Repository\KnownVoiceRepository;
use UnexpectedValueException;

/**
 * spec: brief/internet.md#известные-голоса
 */
final class PostgresKnownVoiceRepository implements KnownVoiceRepository {
    private const COLUMNS = "id, member_id, name, model, encode(nonce, 'base64') AS nonce, encode(ciphertext, 'base64') AS ciphertext, samples";

    public function __construct(private readonly PostgresLink $db) {}

    public function ofMember(int $memberId): array {
        $found = [];
        foreach ($this->db->execute('SELECT ' . self::COLUMNS . ' FROM known_voices WHERE member_id = ? ORDER BY lower(name)', [$memberId]) as $row) {
            $voice = self::voice($row);
            if ($voice !== null) {
                $found[] = $voice;
            }
        }
        return $found;
    }

    public function find(int $memberId, string $name): ?array {
        $row = $this->db->execute('SELECT ' . self::COLUMNS . ' FROM known_voices WHERE member_id = ? AND lower(name) = lower(?)', [$memberId, $name])->fetchRow();
        return $row === null ? null : self::voice($row);
    }

    public function count(): int {
        $count = $this->db->query('SELECT count(*) AS n FROM known_voices')->fetchRow()['n'] ?? 0;
        return is_int($count) ? $count : 0;
    }

    public function add(int $memberId, string $name, string $model, string $nonce, string $ciphertext): int {
        $id = $this->db->execute(
            'INSERT INTO known_voices (member_id, name, model, nonce, ciphertext) VALUES (?, ?, ?, ?, ?) RETURNING id',
            [$memberId, $name, $model, new PostgresByteA($nonce), new PostgresByteA($ciphertext)],
        )->fetchRow()['id'] ?? null;
        return is_int($id) ? $id : throw new UnexpectedValueException('The voice was not stored');
    }

    public function update(int $id, string $model, string $nonce, string $ciphertext, int $samples): void {
        $this->db->execute(
            'UPDATE known_voices SET model = ?, nonce = ?, ciphertext = ?, samples = ?, updated_at = now() WHERE id = ?',
            [$model, new PostgresByteA($nonce), new PostgresByteA($ciphertext), $samples, $id],
        );
    }

    public function delete(int $memberId, string $name): bool {
        return $this->db->execute('DELETE FROM known_voices WHERE member_id = ? AND lower(name) = lower(?) RETURNING id', [$memberId, $name])->fetchRow() !== null;
    }

    /**
     * @param array<string, mixed> $row
     * @return ?array{id: int, member: int, name: string, model: string, nonce: string, ciphertext: string, samples: int}
     */
    private static function voice(array $row): ?array {
        $id = $row['id'] ?? null;
        $member = $row['member_id'] ?? null;
        $name = $row['name'] ?? null;
        $model = $row['model'] ?? null;
        $samples = $row['samples'] ?? null;
        $nonce = $row['nonce'] ?? null;
        $ciphertext = $row['ciphertext'] ?? null;
        if (!is_int($id) || !is_int($member) || !is_string($name) || !is_string($model) || !is_int($samples) || !is_string($nonce) || !is_string($ciphertext)) {
            return null;
        }
        $nonce = base64_decode(str_replace("\n", '', $nonce), true);
        $ciphertext = base64_decode(str_replace("\n", '', $ciphertext), true);
        if ($nonce === false || $ciphertext === false) {
            return null;
        }
        return ['id' => $id, 'member' => $member, 'name' => $name, 'model' => $model, 'nonce' => $nonce, 'ciphertext' => $ciphertext, 'samples' => $samples];
    }
}
