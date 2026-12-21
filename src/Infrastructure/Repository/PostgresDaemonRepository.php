<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use Amp\Sql\SqlException;
use DateTimeImmutable;
use OpenCCK\Domain\Daemon\Daemon;
use OpenCCK\Domain\Repository\DaemonRepository;
use UnexpectedValueException;

/** spec: brief/agent-loop.md#службы-песочницы */
final class PostgresDaemonRepository implements DaemonRepository {
    private const COLUMNS = 'id, context, name, command, cwd, secrets, autostart, restart, wanted, state, failures, last_exit, extract(epoch FROM started_at)::bigint AS started, note, created_by, ports';

    public function __construct(private readonly PostgresLink $db) {}

    public function create(string $context, string $name, string $command, string $cwd, array $secrets, bool $autostart, string $restart, ?int $createdBy, array $ports = []): ?Daemon {
        try {
            $row = $this->db->execute(
                'INSERT INTO daemons (context, name, command, cwd, secrets, autostart, restart, created_by, ports) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?) ON CONFLICT DO NOTHING RETURNING ' . self::COLUMNS,
                [$context, $name, $command, $cwd, json_encode((object) $secrets, JSON_THROW_ON_ERROR), $autostart, $restart, $createdBy, implode(',', $ports)],
            )->fetchRow();
        } catch (SqlException) {
            return null;
        }
        return $row === null ? null : self::daemon($row);
    }

    public function update(int $id, string $command, string $cwd, array $secrets, bool $autostart, string $restart, array $ports = []): void {
        $this->db->execute('UPDATE daemons SET command = ?, cwd = ?, secrets = ?, autostart = ?, restart = ?, ports = ? WHERE id = ?', [$command, $cwd, json_encode((object) $secrets, JSON_THROW_ON_ERROR), $autostart, $restart, implode(',', $ports), $id]);
    }

    public function find(int $id): ?Daemon {
        $row = $this->db->execute('SELECT ' . self::COLUMNS . ' FROM daemons WHERE id = ?', [$id])->fetchRow();
        return $row === null ? null : self::daemon($row);
    }

    public function byName(string $context, string $name): ?Daemon {
        $row = $this->db->execute('SELECT ' . self::COLUMNS . ' FROM daemons WHERE context = ? AND name = ?', [$context, $name])->fetchRow();
        return $row === null ? null : self::daemon($row);
    }

    public function list(?string $context): array {
        $found = [];
        foreach ($this->db->execute('SELECT ' . self::COLUMNS . ' FROM daemons WHERE (?::text IS NULL OR context = ?) ORDER BY context, name', [$context, $context]) as $row) {
            $found[] = self::daemon($row);
        }
        return $found;
    }

    public function setWanted(int $id, string $wanted): void {
        $this->db->execute('UPDATE daemons SET wanted = ? WHERE id = ?', [$wanted, $id]);
    }

    public function setState(int $id, string $state, int $failures, ?int $lastExit, ?DateTimeImmutable $startedAt, string $note): void {
        $this->db->execute('UPDATE daemons SET state = ?, failures = ?, last_exit = ?, started_at = to_timestamp(?), note = ? WHERE id = ?', [$state, $failures, $lastExit, $startedAt?->getTimestamp(), mb_substr($note, 0, 500), $id]);
    }

    public function delete(int $id): void {
        $this->db->execute('DELETE FROM daemons WHERE id = ?', [$id]);
    }

    /** @param array<string, mixed> $row */
    private static function daemon(array $row): Daemon {
        $int = static fn(string $k): int => isset($row[$k]) && is_int($row[$k]) ? $row[$k] : throw new UnexpectedValueException('Malformed daemon row: ' . $k);
        $str = static fn(string $k): string => isset($row[$k]) && is_string($row[$k]) ? $row[$k] : throw new UnexpectedValueException('Malformed daemon row: ' . $k);
        /** @var mixed $decoded */
        $decoded = json_decode($str('secrets'), true);
        $secrets = [];
        /** @var mixed $name */
        foreach (is_array($decoded) ? $decoded : [] as $variable => $name) {
            if (is_string($variable) && is_string($name)) {
                $secrets[$variable] = $name;
            }
        }
        return new Daemon(
            $int('id'), $str('context'), $str('name'), $str('command'), $str('cwd'), $secrets,
            ($row['autostart'] ?? false) === true, $str('restart'), $str('wanted'), $str('state'), $int('failures'),
            isset($row['last_exit']) && is_int($row['last_exit']) ? $row['last_exit'] : null,
            isset($row['started']) && is_int($row['started']) ? new DateTimeImmutable('@' . $row['started']) : null,
            $str('note'),
            isset($row['created_by']) && is_int($row['created_by']) ? $row['created_by'] : null,
            array_values(array_map('intval', array_filter(explode(',', $str('ports')), static fn(string $p): bool => ctype_digit($p)))),
        );
    }
}
