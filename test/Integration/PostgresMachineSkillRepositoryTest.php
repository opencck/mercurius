<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\PHPUnit\AsyncTestCase;
use Amp\Postgres\PostgresConnection;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Infrastructure\Repository\PostgresMachineRepository;
use OpenCCK\Infrastructure\Repository\PostgresMachineSkillRepository;
use OpenCCK\Test\Support\TestDatabase;

/**
 * spec: brief/skills-mcp.md#раскрытие-по-проводу — the list of a folder is replaced whole; a revoked machine loses it
 * spec: brief/skills-mcp.md#согласие-и-проверка — a decision holds for the print it was made for
 *
 * @group integration
 */
final class PostgresMachineSkillRepositoryTest extends AsyncTestCase {
    private PostgresConnection $db;
    private PostgresMachineSkillRepository $skills;
    private int $machine;

    protected function setUp(): void {
        parent::setUp();
        $this->db = TestDatabase::connect();
        $this->skills = new PostgresMachineSkillRepository($this->db);
        [$member] = TestDatabase::conversation($this->db, 'skills');
        $m = (new PostgresMachineRepository($this->db))->add($member, null, 'desk', Machine::TYPE_MACHINE, 'SHA256:' . bin2hex(random_bytes(32)), 'k', ['os' => 'linux', 'arch' => 'amd64', 'host' => 'desk', 'user' => 'u'], Machine::ACTIVE, '1', null);
        $this->machine = $m->id;
    }

    protected function tearDown(): void {
        $this->db->close();
        parent::tearDown();
    }

    /** @return array{folder: string, name: string, description: string, hint: string, sha256: string, size: int, files: int, state: string, reason: string} */
    private static function row(string $folder, string $name): array {
        return ['folder' => $folder, 'name' => $name, 'description' => 'd ' . $name, 'hint' => str_repeat('a', 64), 'sha256' => str_repeat('b', 64), 'size' => 10, 'files' => 2, 'state' => 'ok', 'reason' => ''];
    }

    public function testAFolderIsReplacedWholeAndFoldersAreKept(): void {
        $this->skills->replace($this->machine, 'work', [self::row('work', 'lint'), self::row('work', 'build')]);
        $this->skills->replace($this->machine, 'project:7', [self::row('project:7', 'test')]);
        self::assertSame(['test', 'build', 'lint'], array_column($this->skills->of($this->machine), 'name'));
        $this->skills->replace($this->machine, 'work', [self::row('work', 'lint')]);
        self::assertSame(['test', 'lint'], array_column($this->skills->of($this->machine), 'name'), 'ordered by folder, then name');
        $this->skills->keep($this->machine, ['work']);
        self::assertSame(['lint'], array_column($this->skills->of($this->machine), 'name'));
        self::assertSame(2, $this->skills->of($this->machine)[0]['files'] ?? null);
    }

    public function testADecisionHoldsForItsPrintAndGoesWithTheMachine(): void {
        $this->skills->decide($this->machine, 'work', 'p1', 'asked');
        self::assertSame('asked', $this->skills->consent($this->machine, 'work', 'p1'));
        $this->skills->decide($this->machine, 'work', 'p1', 'yes', null);
        self::assertSame('yes', $this->skills->consent($this->machine, 'work', 'p1'));
        self::assertNull($this->skills->consent($this->machine, 'work', 'p2'), 'another path');
        $this->skills->replace($this->machine, 'work', [self::row('work', 'lint')]);
        $this->skills->forget($this->machine);
        self::assertSame([], $this->skills->of($this->machine));
        self::assertNull($this->skills->consent($this->machine, 'work', 'p1'));
    }
}
