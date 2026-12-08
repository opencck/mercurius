<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\Postgres\PostgresConnection;
use OpenCCK\App\Service\AgentOwnerRoleUpgrade;
use OpenCCK\Test\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * A running instance moves to roles with the permission owner: the member of TELEGRAM_AGENT_OWNER_ID and the owner keep
 * the agent as administrators, the other administrators become users.
 *
 * spec: brief/participants.md#свои-роли
 *
 * @group integration
 */
final class AgentOwnerRoleUpgradeTest extends TestCase {
    private PostgresConnection $db;

    protected function setUp(): void {
        $this->db = TestDatabase::connect();
    }

    private function member(string $role, ?string $telegram = null): int {
        $id = $this->db->execute("INSERT INTO members (type, role, display_name) VALUES ('human', ?, ?) RETURNING id", [$role, $role])->fetchRow()['id'] ?? null;
        self::assertIsInt($id);
        if ($telegram !== null) {
            $this->db->execute("INSERT INTO messenger_accounts (messenger, external_id, member_id) VALUES ('telegram', ?, ?)", [$telegram, $id]);
        }
        return $id;
    }

    private function role(int $id): ?string {
        $role = $this->db->execute('SELECT role FROM members WHERE id = ?', [$id])->fetchRow()['role'] ?? null;
        return is_string($role) ? $role : null;
    }

    public function testEnvAdminAndCurrentAgentOwnerBecomeAdmins(): void {
        $agentOwner = $this->member('owner', '100');
        $admin = $this->member('admin');
        $user = $this->member('user');
        $reader = $this->member('reader');

        self::assertSame(2, (new AgentOwnerRoleUpgrade($this->db))->run('telegram', '100'));

        self::assertSame(['admin', 'user', 'user', 'reader'], array_map($this->role(...), [$agentOwner, $admin, $user, $reader]));
    }

    public function testTransferredAgentOwnershipKeepsBoth(): void {
        $env = $this->member('admin', '100');
        $agentOwner = $this->member('owner', '200');

        (new AgentOwnerRoleUpgrade($this->db))->run('telegram', '100');

        self::assertSame(['admin', 'admin'], [$this->role($env), $this->role($agentOwner)]);
    }

    public function testTheAgentOwnerAgentOwnershipWasPassedToStaysTheFirst(): void {
        $env = $this->member('admin', '100');
        $agentOwner = $this->member('owner', '200');
        $this->db->execute('INSERT INTO agent_ownership_transfers (from_member, to_member) VALUES (?, ?)', [$env, $agentOwner]);
        (new AgentOwnerRoleUpgrade($this->db))->run('telegram', '100');

        self::assertSame($agentOwner, (new \OpenCCK\Infrastructure\Repository\PostgresMemberRepository($this->db))->agentOwner()?->id, 'the things of the agent stay with whom they were passed to');
    }

    public function testAnAdministratorAgentBecomesAUser(): void {
        $this->member('owner', '100');
        $agent = $this->db->execute("INSERT INTO members (type, role, display_name) VALUES ('agent', 'admin', 'peer') RETURNING id")->fetchRow()['id'] ?? null;
        self::assertIsInt($agent);

        (new AgentOwnerRoleUpgrade($this->db))->run('telegram', '100');

        self::assertSame('user', $this->role($agent), 'an agent never holds the owner role');
    }

    public function testSecondRunChangesNothing(): void {
        $this->member('owner', '100');
        $this->member('admin');
        $upgrade = new AgentOwnerRoleUpgrade($this->db);
        $upgrade->run('telegram', '100');

        self::assertSame(0, $upgrade->run('telegram', '100'));
    }

    public function testTheVisitorRoleIsNowReader(): void {
        $roles = $this->db->query("SELECT name, permissions::text AS p FROM roles WHERE name IN ('admin', 'reader', 'visitor') ORDER BY name");
        $found = [];
        foreach ($roles as $row) {
            $found[] = (is_string($row['name']) ? $row['name'] : '') . ':' . (is_string($row['p']) ? $row['p'] : '');
        }

        self::assertSame(['admin:{owner}', 'reader:{}'], $found);
    }
}
