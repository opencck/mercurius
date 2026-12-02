<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use Mercurius\Peer\Models\PeerModel;
use Mercurius\Peer\Models\PeerModelList;
use OpenCCK\Domain\Repository\PeerModelRepository;

/**
 * spec: brief/network.md#принимающая-сторона — the lists of the neighbours' models, kept for a restart. A row is read
 * back through the parser of the protocol: what the base holds came from a neighbour.
 */
final class PostgresPeerModelRepository implements PeerModelRepository {
    public function __construct(private readonly PostgresLink $db) {}

    public function replace(string $fingerprint, string $provider, array $models): void {
        $tx = $this->db->beginTransaction();
        try {
            $tx->execute('DELETE FROM peer_models WHERE fingerprint = ?', [$fingerprint]);
            foreach ($models as $model) {
                $tx->execute(
                    'INSERT INTO peer_models (fingerprint, provider, id, kind, about) VALUES (?, ?, ?, ?, ?::jsonb)',
                    [$fingerprint, $provider, $model->id, $model->kind, json_encode($model->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
                );
            }
            $tx->commit();
        } finally {
            if ($tx->isActive()) {
                $tx->rollback();
            }
        }
    }

    public function all(): array {
        $rows = [];
        foreach ($this->db->query('SELECT fingerprint, provider, about FROM peer_models ORDER BY fingerprint, kind, id') as $row) {
            $fingerprint = $row['fingerprint'] ?? null;
            $provider = $row['provider'] ?? null;
            $about = $row['about'] ?? null;
            if (!is_string($fingerprint) || !is_string($provider) || !is_string($about)) {
                continue;
            }
            /** @var mixed $item */
            $item = json_decode($about, true, 16);
            $rows[$fingerprint] ??= ['provider' => $provider, 'items' => []];
            $rows[$fingerprint]['items'][] = is_array($item) ? $item : [];
        }
        $all = [];
        foreach ($rows as $fingerprint => $row) {
            $all[$fingerprint] = ['provider' => $row['provider'], 'models' => PeerModelList::parse(['models' => $row['items']])->models];
        }
        return $all;
    }

    public function remove(string $fingerprint): void {
        $this->db->execute('DELETE FROM peer_models WHERE fingerprint = ?', [$fingerprint]);
    }
}
