<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\PHPUnit\AsyncTestCase;
use Amp\Postgres\PostgresConnection;
use OpenCCK\Domain\Agent\ShellKey;
use OpenCCK\Infrastructure\Repository\PostgresShellFolderRepository;
use OpenCCK\Test\Support\TestDatabase;

/**
 * spec: brief/connections.md#текущий-каталог-оболочки
 *
 * @group integration
 */
final class PostgresShellFolderRepositoryTest extends AsyncTestCase {
    private PostgresConnection $db;

    protected function setUp(): void {
        parent::setUp();
        $this->db = TestDatabase::connect();
    }

    protected function tearDown(): void {
        $this->db->close();
        parent::tearDown();
    }

    public function testAFolderIsKeptPerPlaceReplacedAndLetGo(): void {
        [$member, $conversation] = TestDatabase::conversation($this->db);
        $rows = new PostgresShellFolderRepository($this->db);
        $sandbox = new ShellKey($conversation, $member, ShellKey::SANDBOX, $member, 'bash');
        $machine = ShellKey::machine($conversation, $member, 3, $member, 'bash');
        self::assertNull($rows->find($sandbox));

        $rows->save($sandbox, 'app', '.');
        $rows->save($sandbox, 'проект/src', '.');
        $rows->save($machine, 'C:\\w\\game', 'C:\\w');
        self::assertSame(['folder' => 'проект/src', 'base' => '.'], $rows->find($sandbox));
        self::assertSame(['folder' => 'C:\\w\\game', 'base' => 'C:\\w'], $rows->find($machine));

        $rows->drop($sandbox);
        self::assertNull($rows->find($sandbox));
        $rows->prune(1);
        self::assertNotNull($rows->find($machine));
        $this->db->execute('DELETE FROM conversations WHERE id = ?', [$conversation]);
        self::assertNull($rows->find($machine), 'it goes with its conversation');
    }
}
