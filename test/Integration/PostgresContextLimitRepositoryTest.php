<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\PHPUnit\AsyncTestCase;
use Amp\Postgres\PostgresConnection;
use OpenCCK\Domain\Repository\ContextLimitRepository;
use OpenCCK\Infrastructure\Repository\PostgresContextLimitRepository;
use OpenCCK\Test\Support\TestDatabase;

/**
 * The compaction point of a project and of a member in the database, and the former pair of a row of before.
 *
 * spec: brief/agent-loop.md#объём-беседы-и-порог-сжатия
 *
 * @group integration
 */
final class PostgresContextLimitRepositoryTest extends AsyncTestCase {
    private PostgresConnection $db;

    protected function setUp(): void {
        parent::setUp();
        $this->db = TestDatabase::connect();
    }

    public function testLimitsAreKeptAndClearedByKindAndId(): void {
        $limits = new PostgresContextLimitRepository($this->db);
        $id = random_int(1_000_000, 9_000_000);
        self::assertSame([null, null], $limits->get(ContextLimitRepository::PROJECT, $id));

        $this->db->execute('INSERT INTO context_limits (kind, ref_id, max_tokens, compact_percent) VALUES (?, ?, 60000, 70)', [ContextLimitRepository::PROJECT, $id]);
        self::assertSame([60_000, 70], $limits->get(ContextLimitRepository::PROJECT, $id));
        self::assertNull($limits->point(ContextLimitRepository::PROJECT, $id), 'a row of before has the pair alone');

        $limits->setPoint(ContextLimitRepository::PROJECT, $id, '40%');
        $limits->setPoint(ContextLimitRepository::MEMBER, $id, 'auto');
        self::assertSame(['40%', [null, null]], [$limits->point(ContextLimitRepository::PROJECT, $id), $limits->get(ContextLimitRepository::PROJECT, $id)], 'the value takes the place of the pair');
        self::assertSame('auto', $limits->point(ContextLimitRepository::MEMBER, $id));

        $limits->setPoint(ContextLimitRepository::PROJECT, $id, null);
        $limits->setPoint(ContextLimitRepository::MEMBER, $id, null);
        $row = $this->db->execute('SELECT count(*) AS n FROM context_limits WHERE ref_id = ?', [$id])->fetchRow();
        self::assertSame(0, $row['n'] ?? null);
    }

    protected function tearDown(): void {
        $this->db->close();
        parent::tearDown();
    }
}
