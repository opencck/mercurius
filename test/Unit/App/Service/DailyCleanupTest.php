<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use DateTimeImmutable;
use OpenCCK\App\Service\DailyCleanup;
use OpenCCK\Test\Support\InMemoryCleanupMarkRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** spec: brief/operations.md#суточные-чистки */
final class DailyCleanupTest extends TestCase {
    private InMemoryCleanupMarkRepository $marks;
    private DateTimeImmutable $now;
    /** @var list<string> */
    private array $ran = [];

    protected function setUp(): void {
        $this->marks = new InMemoryCleanupMarkRepository();
        $this->now = new DateTimeImmutable('2027-01-02T12:00:00Z');
    }

    private function cleanup(): DailyCleanup {
        $daily = new DailyCleanup($this->marks, new NullLogger(), fn(): DateTimeImmutable => $this->now);
        foreach (['one', 'two'] as $name) {
            $daily->add($name, function () use ($name): void {
                $this->ran[] = $name;
            });
        }
        return $daily;
    }

    private function error(string $name): ?string {
        return $this->marks->marks[$name]->error;
    }

    public function testAWorkGoesByItsMarkAndNotByTheStart(): void {
        $this->marks->done('one', $this->now->modify('-25 hours'));
        $this->marks->done('two', $this->now->modify('-2 hours'));
        self::assertSame(1, $this->cleanup()->pass());
        self::assertSame('one', implode(',', $this->ran), 'the one done today is not repeated after a restart');
        self::assertSame(0, $this->cleanup()->pass());
        $this->now = $this->now->modify('+23 hours');
        self::assertSame(1, $this->cleanup()->pass());
        self::assertSame('one,two', implode(',', $this->ran));
        self::assertGreaterThanOrEqual(300, DailyCleanup::FIRST_AFTER);
        self::assertLessThanOrEqual(600, DailyCleanup::FIRST_AFTER);
    }

    public function testAFailedWorkIsTriedAgainAndStopsNoOther(): void {
        $before = $this->now->modify('-3 days');
        $this->marks->done('broken', $before);
        $daily = new DailyCleanup($this->marks, new NullLogger(), fn(): DateTimeImmutable => $this->now);
        /** @var \ArrayObject<string, bool> $state */
        $state = new \ArrayObject(['fails' => true]);
        $daily->add('broken', static function () use ($state): void {
            if ($state['fails'] === true) {
                throw new \RuntimeException('the text of it may hold anything');
            }
        });
        $daily->add('after', function () use ($daily): void {
            $this->ran[] = 'after';
            self::assertSame(0, $daily->pass(), 'passes do not overlap');
        });
        self::assertSame(1, $daily->pass());
        self::assertSame(['after'], $this->ran);
        self::assertEquals($before, $this->marks->marks['broken']->doneAt);
        self::assertSame(\RuntimeException::class, $this->error('broken'), 'the class, not the text');
        self::assertSame(['broken'], array_map(static fn($m): string => $m->name, DailyCleanup::overdue($this->marks->all(), $this->now)));
        $state['fails'] = false;
        self::assertSame(1, $daily->pass());
        self::assertNull($this->error('broken'));
        self::assertSame([], DailyCleanup::overdue($this->marks->all(), $this->now));
    }

    public function testANameIsGivenOnce(): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->cleanup()->add('one', static fn() => null);
    }

    /** No part of the start hangs a work on a day from it. */
    public function testNoWorkHangsOnADayFromTheStart(): void {
        $files = glob(dirname(__DIR__, 4) . '/bootstrap/*.php');
        self::assertIsArray($files);
        foreach ($files as $file) {
            self::assertDoesNotMatchRegularExpression('/repeat\(\s*86_?400/', (string) file_get_contents($file), basename($file));
        }
    }
}
