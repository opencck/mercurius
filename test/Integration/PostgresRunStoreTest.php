<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\Postgres\PostgresConnection;
use OpenCCK\Infrastructure\Repository\PostgresConversationRepository;
use OpenCCK\Infrastructure\Repository\PostgresRunRepository;
use OpenCCK\Infrastructure\Repository\PostgresTranscriptRepository;
use OpenCCK\Test\Support\RunStoreContract;
use OpenCCK\Test\Support\TestDatabase;

/**
 * @group integration
 */
final class PostgresRunStoreTest extends RunStoreContract {
    private PostgresConnection $db;

    protected function setUp(): void {
        parent::setUp();
        $this->db = TestDatabase::connect();
        [$this->memberId, $this->conversationId] = TestDatabase::conversation($this->db);
        $this->runs = new PostgresRunRepository($this->db);
        $this->transcript = new PostgresTranscriptRepository($this->db);
        $this->conversations = new PostgresConversationRepository($this->db, true);
    }

    /** spec: brief/operations.md#шаги-и-хранение */
    public function testAToolResultKeepsTheTimeOfItsOwnCall(): void {
        $run = $this->runs->start($this->conversationId, $this->memberId, 'a/one', new \OpenCCK\Domain\Agent\RunLimits(30, 100_000, 900, 120));
        self::assertNotNull($run);
        $call = static fn(string $id, int $position): \OpenCCK\Domain\Agent\StoredToolCall => new \OpenCCK\Domain\Agent\StoredToolCall($id, $position, 'fake', [], '{}', \OpenCCK\Domain\Agent\DangerClass::Read, \OpenCCK\Domain\Agent\ToolCallStatus::Pending);
        $this->transcript->appendAssistant($this->conversationId, $run->id, '', [$call('c1', 0), $call('c2', 1)]);
        $this->transcript->appendToolResult($this->conversationId, $run->id, 'c1', \OpenCCK\Domain\Agent\ToolCallStatus::Done, 'r', false, 120);
        $this->transcript->appendToolResult($this->conversationId, $run->id, 'c2', \OpenCCK\Domain\Agent\ToolCallStatus::Failed, 'r');

        $kept = [];
        foreach ($this->db->execute('SELECT call_id, duration_ms FROM tool_calls WHERE run_id = ? ORDER BY position', [$run->id]) as $row) {
            $kept[] = [$row['call_id'] ?? null, $row['duration_ms'] ?? null];
        }
        self::assertSame([['c1', 120], ['c2', null]], $kept);
    }

    protected function tearDown(): void {
        $this->db->close();
        parent::tearDown();
    }

    protected function forgetStart(): void {
        $this->db->execute('UPDATE conversations SET history_start = NULL');
    }
}
