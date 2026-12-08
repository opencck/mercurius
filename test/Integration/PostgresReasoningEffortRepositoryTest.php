<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\PHPUnit\AsyncTestCase;
use Amp\Postgres\PostgresConnection;
use OpenCCK\Domain\Agent\EffortScope;
use OpenCCK\Infrastructure\Repository\PostgresReasoningEffortRepository;
use OpenCCK\Test\Support\TestDatabase;

/**
 * The efforts of the roles in a context: kept by scope and role, a null lifts one.
 *
 * spec: brief/models.md#усилие-мышления
 *
 * @group integration
 */
final class PostgresReasoningEffortRepositoryTest extends AsyncTestCase {
    private PostgresConnection $db;

    protected function setUp(): void {
        parent::setUp();
        $this->db = TestDatabase::connect();
    }

    public function testEffortsAreKeptByScopeAndRoleAndLifted(): void {
        $efforts = new PostgresReasoningEffortRepository($this->db);
        $project = EffortScope::project(random_int(1_000_000, 9_000_000));
        $member = EffortScope::member($project->id);
        self::assertSame([], $efforts->get($project));

        $efforts->set($project, 'main', 'high');
        $efforts->set($project, 'main', 'max');
        $efforts->set($project, 'cheap', 'low');
        $efforts->set($member, 'strong', 'xhigh');
        $efforts->set(EffortScope::agentOwners(), 'strong', 'medium');

        self::assertSame(['cheap' => 'low', 'main' => 'max'], $efforts->get($project));
        self::assertSame(['strong' => 'xhigh'], $efforts->get($member));
        self::assertSame('medium', $efforts->get(EffortScope::agentOwners())['strong'] ?? null);

        $efforts->set($project, 'main', null);
        self::assertSame(['cheap' => 'low'], $efforts->get($project));
        $efforts->set(EffortScope::agentOwners(), 'strong', null);
    }

    public function testARunKeepsItsRoleEffortAndScope(): void {
        [$member, $conversation] = TestDatabase::conversation($this->db);
        $runs = new \OpenCCK\Infrastructure\Repository\PostgresRunRepository($this->db);

        $run = $runs->start($conversation, $member, 'm/x', new \OpenCCK\Domain\Agent\RunLimits(30, 1000, 900, 120), null, null, 'strong', 'max', 'project:12');

        self::assertNotNull($run);
        $found = $runs->find($run->id);
        self::assertSame(['strong', 'max', 'project:12'], [$found?->role, $found?->reasoningEffort, $found?->effortScope]);
    }
}
