<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\PHPUnit\AsyncTestCase;
use DateTimeImmutable;
use OpenCCK\Domain\Ops\CleanupMark;
use OpenCCK\Infrastructure\Repository\PostgresCleanupMarkRepository;
use OpenCCK\Test\Support\TestDatabase;

/**
 * spec: brief/operations.md#суточные-чистки
 *
 * @group integration
 */
final class PostgresCleanupMarkRepositoryTest extends AsyncTestCase {
    public function testAMarkKeepsItsLastSuccessOverAFailure(): void {
        $db = TestDatabase::connect();
        $marks = new PostgresCleanupMarkRepository($db);
        $marks->keepOnly([]);
        $at = new DateTimeImmutable('2027-01-01T10:00:00Z');
        $marks->done('feed', $at);
        $marks->failed('feed', $at->modify('+1 day'), 'RuntimeException');
        $marks->failed('new', $at, 'RuntimeException');
        $view = static fn(CleanupMark $m): array => [$m->name, $m->doneAt?->getTimestamp(), $m->triedAt->getTimestamp(), $m->error];
        self::assertSame([
            ['feed', $at->getTimestamp(), $at->getTimestamp() + 86_400, 'RuntimeException'],
            ['new', null, $at->getTimestamp(), 'RuntimeException'],
        ], array_map($view, $marks->all()));
        $marks->done('feed', $at->modify('+2 days'));
        self::assertSame(1, $marks->keepOnly(['feed']));
        self::assertSame([['feed', $at->getTimestamp() + 2 * 86_400, $at->getTimestamp() + 2 * 86_400, null]], array_map($view, $marks->all()));
        $marks->keepOnly([]);
        $db->close();
    }
}
