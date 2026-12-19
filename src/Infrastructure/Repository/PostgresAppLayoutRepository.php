<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Repository\AppLayoutRepository;
use UnexpectedValueException;

/** spec: brief/client-app.md#раскладка-панелей */
final class PostgresAppLayoutRepository implements AppLayoutRepository {
    public function __construct(private readonly PostgresLink $db) {}

    public function get(int $memberId, int $projectKey, string $window = 'main'): ?array {
        foreach ($this->db->execute('SELECT layout, schema, version FROM app_layouts WHERE member_id = ? AND project_key = ? AND window_key = ?', [$memberId, $projectKey, $window]) as $row) {
            $layout = $row['layout'] ?? null;
            $schema = $row['schema'] ?? null;
            $version = $row['version'] ?? null;
            if (is_string($layout) && is_int($schema) && is_int($version)) {
                return ['layout' => $layout, 'schema' => $schema, 'version' => $version];
            }
        }
        return null;
    }

    public function put(int $memberId, int $projectKey, string $layout, int $schema, string $window = 'main'): int {
        $row = $this->db->execute(
            'INSERT INTO app_layouts (member_id, project_key, window_key, schema, layout) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (member_id, project_key, window_key) DO UPDATE SET schema = EXCLUDED.schema, layout = EXCLUDED.layout,
                 version = app_layouts.version + 1, updated_at = now()
             RETURNING version',
            [$memberId, $projectKey, $window, $schema, $layout],
        )->fetchRow();
        $version = $row['version'] ?? null;
        if (!is_int($version)) {
            throw new UnexpectedValueException('Could not keep the layout');
        }
        return $version;
    }
}
