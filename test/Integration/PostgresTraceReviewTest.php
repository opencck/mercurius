<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\PHPUnit\AsyncTestCase;
use DateTimeImmutable;
use OpenCCK\Infrastructure\Repository\PostgresTraceReviewRepository;
use OpenCCK\Test\Support\TestDatabase;
use PHPUnit\Framework\Assert;

/**
 * spec: brief/self-improvement.md#самоулучшение — the review of traces leaves out the gate's eval runs
 *
 * @group integration
 */
final class PostgresTraceReviewTest extends AsyncTestCase {
    public function testRunsOfTheEvalChannelAreNotReviewed(): void {
        $db = TestDatabase::connect();
        $tag = bin2hex(random_bytes(4));
        $row = $db->execute("INSERT INTO members (type, role) VALUES ('human', 'user') RETURNING id")->fetchRow();
        $member = $row['id'] ?? null;
        Assert::assertIsInt($member);
        $run = static function (string $messenger, string $reason) use ($db, $member, $tag): void {
            $row = $db->execute('INSERT INTO conversations (member_id, messenger, chat_id) VALUES (?, ?, ?) RETURNING id', [$member, $messenger, 'review-' . $tag])->fetchRow();
            $conversation = $row['id'] ?? null;
            Assert::assertIsInt($conversation);
            $db->execute(
                "INSERT INTO runs (conversation_id, member_id, model, status, stop_reason, max_turns, token_budget, run_timeout, tool_timeout)
                 VALUES (?, ?, 'm', 'done', ?, 1, 1, 1, 1)",
                [$conversation, $member, $reason],
            );
            $db->execute("INSERT INTO llm_calls (conversation_id, purpose, model, cost_usd, duration_ms) VALUES (?, ?, 'm', 0.5, 0)", [$conversation, 'review-' . $reason]);
            $row = $db->execute('SELECT id FROM runs WHERE conversation_id = ?', [$conversation])->fetchRow();
            $id = $row['id'] ?? null;
            Assert::assertIsInt($id);
            foreach ([['c1', 0, 'ssh_exec-' . $tag, 'write', 'denied', false], ['c2', 1, 'http_request-' . $tag, 'write', 'done', false], ['c3', 2, 'shell-' . $tag, 'read', 'failed', true]] as [$call, $position, $name, $danger, $status, $refused]) {
                $db->execute('INSERT INTO tool_calls (run_id, call_id, position, name, danger, status, refused) VALUES (?, ?, ?, ?, ?, ?, ?)', [$id, $call, $position, $name, $danger, $status, $refused]);
            }
        };

        $run('eval', 'eval-' . $tag);
        $run('telegram', 'real-' . $tag);
        $review = (new PostgresTraceReviewRepository($db))->review(new DateTimeImmutable('-1 hour'));

        $reasons = array_column($review['stops'], 'reason');
        self::assertContains('real-' . $tag, $reasons);
        self::assertNotContains('eval-' . $tag, $reasons, 'the gate runs are not part of the review');
        $purposes = array_column($review['spend'], 'purpose');
        self::assertContains('review-real-' . $tag, $purposes);
        self::assertNotContains('review-eval-' . $tag, $purposes);
        self::assertSame([['name' => 'shell-' . $tag, 'calls' => 1, 'runs' => 1]], array_values(array_filter($review['refused'], static fn(array $r): bool => $r['name'] === 'shell-' . $tag)), 'one refused call of the real run');
        $after = array_values(array_filter($review['afterRefusal'], static fn(array $r): bool => $r['then'] === 'http_request-' . $tag));
        self::assertCount(1, $after, 'the outward call after the refusal, of the real run only');
        self::assertSame('ssh_exec-' . $tag, $after[0]['denied'] ?? null);

        $db->execute("DELETE FROM llm_calls WHERE purpose LIKE ?", ['review-%' . $tag]);
        $db->execute('DELETE FROM runs WHERE conversation_id IN (SELECT id FROM conversations WHERE chat_id = ?)', ['review-' . $tag]);
        $db->execute('DELETE FROM conversations WHERE chat_id = ?', ['review-' . $tag]);
        $db->execute('DELETE FROM members WHERE id = ?', [$member]);
        $db->close();
    }
}
