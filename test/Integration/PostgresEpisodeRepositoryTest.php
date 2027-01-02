<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\Postgres\PostgresConnection;
use OpenCCK\Domain\Agent\HistoryScope;
use OpenCCK\Infrastructure\Repository\PostgresEpisodeRepository;
use OpenCCK\Test\Support\EpisodeRepositoryContract;
use OpenCCK\Test\Support\TestDatabase;
use PHPUnit\Framework\Assert;

/**
 * @group integration
 */
final class PostgresEpisodeRepositoryTest extends EpisodeRepositoryContract {
    private PostgresConnection $db;
    private ?int $member = null;

    protected function setUp(): void {
        parent::setUp();
        $this->db = TestDatabase::connect();
        $this->episodes = new PostgresEpisodeRepository($this->db);
    }

    protected function tearDown(): void {
        $this->db->close();
        parent::tearDown();
    }

    public function testWordFormsMatch(): void {
        $chat = $this->conversation('telegram', '10');
        $id = $this->message($chat, 'user', 'Вчера настроили резервные копии базы');
        $en = $this->message($chat, 'assistant', 'The backups are running');

        $found = $this->episodes->search(['копия базе'], HistoryScope::all(), 8, 2);
        self::assertSame($id, $found[0]->id ?? null);
        self::assertSame($en, $this->episodes->search(['backup'], HistoryScope::all(), 8, 2)[0]->id ?? null);
    }

    protected function conversation(string $messenger, string $chatId): int {
        $this->member ??= $this->member();
        $row = $this->db->execute('INSERT INTO conversations (member_id, messenger, chat_id, closed_at) VALUES (?, ?, ?, now()) RETURNING id', [$this->member, $messenger, $chatId])->fetchRow();
        $id = $row['id'] ?? null;
        Assert::assertIsInt($id);
        return $id;
    }

    protected function member(): int {
        $row = $this->db->execute("INSERT INTO members (type, role) VALUES ('human', 'user') RETURNING id")->fetchRow();
        $id = $row['id'] ?? null;
        Assert::assertIsInt($id);
        return $id;
    }

    protected function begin(int $conversationId, int $memberId): int {
        $row = $this->db->execute("INSERT INTO runs (conversation_id, member_id, status, model, max_turns, token_budget, run_timeout, tool_timeout) VALUES (?, ?, 'done', 'm', 1, 1, 1, 1) RETURNING id", [$conversationId, $memberId])->fetchRow();
        $id = $row['id'] ?? null;
        Assert::assertIsInt($id);
        return $id;
    }

    protected function result(int $runId, string $tool, string $content, ?string $cut = null): int {
        $call = 'call-' . bin2hex(random_bytes(6));
        $row = $this->db->execute(
            "INSERT INTO messages (conversation_id, run_id, role, content, compact_content, tool_call_id)
             SELECT conversation_id, id, 'tool', ?, ?, ? FROM runs WHERE id = ? RETURNING id",
            [$content, $cut, $call, $runId],
        )->fetchRow();
        $id = $row['id'] ?? null;
        Assert::assertIsInt($id);
        $this->db->execute("INSERT INTO tool_calls (run_id, call_id, name, arguments, danger, status, position) VALUES (?, ?, ?, '{}', 'read', 'done', 0)", [$runId, $call, $tool]);
        return $id;
    }

    protected function message(int $conversationId, string $role, string $content): int {
        $row = $this->db->execute('INSERT INTO messages (conversation_id, role, content) VALUES (?, ?, ?) RETURNING id', [$conversationId, $role, $content])->fetchRow();
        $id = $row['id'] ?? null;
        Assert::assertIsInt($id);
        return $id;
    }
}
