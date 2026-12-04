<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\PHPUnit\AsyncTestCase;
use Amp\Postgres\PostgresConnection;
use InvalidArgumentException;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Infrastructure\Repository\PostgresMemberRepository;
use OpenCCK\Infrastructure\Repository\PostgresPrincipalMerge;
use OpenCCK\Test\Support\TestDatabase;

/**
 * Two participants become one: nothing either held is lost.
 *
 * spec: brief/participants.md#связь-учётных-записей
 *
 * @group integration
 */
final class PostgresPrincipalMergeTest extends AsyncTestCase {
    private PostgresConnection $db;
    private PostgresPrincipalMerge $merge;
    private int $from;
    private int $into;
    private int $fromConversation;

    protected function setUp(): void {
        parent::setUp();
        $this->db = TestDatabase::connect();
        $this->merge = new PostgresPrincipalMerge($this->db);
        [$this->from, $this->fromConversation] = TestDatabase::conversation($this->db, 'a');
        [$this->into] = TestDatabase::conversation($this->db, 'b');
        $this->db->execute("INSERT INTO channel_identities (channel, external_id, principal_id) VALUES ('telegram', 'f', ?), ('ws', 'i', ?)", [$this->from, $this->into]);
    }

    protected function tearDown(): void {
        $this->db->close();
        parent::tearDown();
    }

    private function project(string $name, int $owner): int {
        $id = $this->db->execute('INSERT INTO projects (name, owner_id) VALUES (?, ?) RETURNING id', [$name, $owner])->fetchRow()['id'] ?? null;
        self::assertIsInt($id);
        return $id;
    }

    public function testMergeKeepsProjectsOfOneName(): void {
        $this->project('Сайт', $this->from);
        $this->project('сайт', $this->into);

        $report = $this->merge->merge($this->from, $this->into, Role::user(), MemberStatus::Active);

        self::assertSame(['Сайт (2)'], $report['renamed']);
        $names = [];
        foreach ($this->db->execute('SELECT name FROM projects WHERE owner_id = ?', [$this->into]) as $row) {
            $names[] = $row['name'];
        }
        sort($names);
        self::assertSame(['Сайт (2)', 'сайт'], $names);
    }

    public function testMergeTakesTheGivenRoleAndMovesTheAccounts(): void {
        $this->merge->merge($this->from, $this->into, Role::admin(), MemberStatus::Active);

        $members = new PostgresMemberRepository($this->db);
        self::assertNull($members->find($this->from));
        self::assertSame('admin', $members->find($this->into)?->role->value);
        self::assertSame(['telegram' => 'f', 'ws' => 'i'], $members->identities($this->into));
    }

    public function testMergeTakesTheHigherProjectLevel(): void {
        $shared = $this->project('Третий', TestDatabase::conversation($this->db, 'c')[0]);
        $this->db->execute("INSERT INTO project_members (project_id, principal_id, access) VALUES (?, ?, 'full'), (?, ?, 'read')", [$shared, $this->from, $shared, $this->into]);

        $this->merge->merge($this->from, $this->into, Role::user(), MemberStatus::Active);

        $rows = [];
        foreach ($this->db->execute('SELECT principal_id, access FROM project_members WHERE project_id = ?', [$shared]) as $row) {
            $rows[] = [$row['principal_id'], $row['access']];
        }
        self::assertSame([[$this->into, 'full']], $rows);
    }

    public function testMergeMovesFactsCookiesAndConversations(): void {
        $this->db->execute("INSERT INTO http_cookies (scope, host, name, value, expires_at) VALUES (?, 'h', 'n', 'from', now() + interval '1 day'), (?, 'h', 'n', 'into', now() + interval '1 day'), (?, 'h', 'other', 'v', now() + interval '1 day')", ['p' . $this->from, 'p' . $this->into, 'p' . $this->from]);

        $this->merge->merge($this->from, $this->into, Role::user(), MemberStatus::Active);

        $conversation = $this->db->execute('SELECT principal_id FROM conversations WHERE id = ?', [$this->fromConversation])->fetchRow();
        self::assertSame($this->into, $conversation['principal_id'] ?? null);
        $cookies = [];
        foreach ($this->db->execute('SELECT name, value FROM http_cookies WHERE scope = ? ORDER BY name', ['p' . $this->into]) as $row) {
            $cookies[] = [$row['name'], $row['value']];
        }
        self::assertSame([['n', 'into'], ['other', 'v']], $cookies);
    }

    public function testMergeSettlesBansGrantsLimitsUsageAndCodes(): void {
        foreach ([$this->from, $this->into] as $who) {
            $this->db->execute("INSERT INTO approval_bans (principal_id, area, key) VALUES (?, 'tool', 'x')", [$who]);
            $this->db->execute("INSERT INTO peer_model_grants (principal_id, provider) VALUES (?, 'openrouter')", [$who]);
            $this->db->execute("INSERT INTO peer_model_limits (principal_id, tokens) VALUES (?, 100)", [$who]);
            $this->db->execute("INSERT INTO peer_model_usage (principal_id, period_start, tokens, usd) VALUES (?, '2026-12-01', 10, 1)", [$who]);
            $this->db->execute("INSERT INTO link_codes (principal_id, code_hash, expires_at) VALUES (?, ?, now() + interval '10 minutes')", [$who, 'h' . $who]);
        }

        $this->merge->merge($this->from, $this->into, Role::user(), MemberStatus::Active);

        $usage = $this->db->execute('SELECT tokens, usd::text AS usd FROM peer_model_usage WHERE principal_id = ?', [$this->into])->fetchRow();
        self::assertSame(20, $usage['tokens'] ?? null, 'the spend of the period is counted for both');
        $bans = $this->db->execute('SELECT count(*) AS n FROM approval_bans WHERE principal_id = ? AND removed_at IS NULL', [$this->into])->fetchRow();
        self::assertSame(1, $bans['n'] ?? null);
        $codes = $this->db->execute('SELECT count(*) AS n FROM link_codes WHERE principal_id = ?', [$this->into])->fetchRow();
        self::assertSame(1, $codes['n'] ?? null, 'the code of the one who stays stays');
    }

    public function testAnAgentIsNotMerged(): void {
        $agent = (new PostgresMemberRepository($this->db))->createAgent('peer-' . bin2hex(random_bytes(3)), Role::user());

        $this->expectException(InvalidArgumentException::class);
        try {
            $this->merge->merge($agent->id, $this->into, Role::user(), MemberStatus::Active);
        } finally {
            self::assertNotNull((new PostgresMemberRepository($this->db))->find($agent->id), 'nothing changed');
        }
    }
}
