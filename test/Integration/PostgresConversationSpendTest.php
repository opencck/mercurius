<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Entity\LlmCall;
use OpenCCK\Infrastructure\Repository\PostgresLlmCallRepository;
use OpenCCK\Infrastructure\Repository\PostgresRunRepository;
use OpenCCK\Test\Support\TestDatabase;

/**
 * spec: brief/client-app.md#расход-беседы
 *
 * @group integration
 */
final class PostgresConversationSpendTest extends AsyncTestCase {
    public function testTheSpendCountsTheRunsTheirSubagentsAndTheLooseCallsOfThisConversationAlone(): void {
        $db = TestDatabase::connect();
        [$member, $conversation] = TestDatabase::conversation($db, 'spend-' . bin2hex(random_bytes(4)));
        [, $inner] = TestDatabase::conversation($db, 'spend-in-' . bin2hex(random_bytes(4)));
        [, $other] = TestDatabase::conversation($db, 'spend-other-' . bin2hex(random_bytes(4)));
        $runs = new PostgresRunRepository($db);
        $limits = new RunLimits(30, 100_000, 900, 120);
        $top = $runs->start($conversation, $member, 'a/one', $limits);
        self::assertNotNull($top);
        $child = $runs->start($inner, $member, 'a/one', $limits, $top->id);
        $stranger = $runs->start($other, $member, 'a/one', $limits);
        self::assertNotNull($child);
        self::assertNotNull($stranger);
        $calls = new PostgresLlmCallRepository($db);
        self::assertSame(['usd' => 0.0, 'unknown' => 0], $calls->spentIn($conversation));
        $told = new \ArrayObject();
        $calls->watch(static function () use ($told): void {
            $told->append(true);
        });
        $call = static fn(int $in, ?float $cost, ?int $run): LlmCall => new LlmCall($in, 'agent', 'a/one', null, null, 100, 10, 0, 0, 0, $cost, 5, $run);
        $calls->record($call($conversation, 0.5, $top->id));
        $calls->record($call($inner, 0.25, $child->id));
        $calls->record($call($conversation, 0.125, null));
        $calls->record($call($other, 7.0, $stranger->id));
        self::assertSame(0.875, $calls->spentIn($conversation)['usd']);
        self::assertSame(7.0, $calls->spentIn($other)['usd']);
        self::assertCount(4, $told, 'every call is told of');
        $db->execute("UPDATE llm_calls SET cost_usd = NULL, cost_status = 'unknown' WHERE run_id = ?", [$child->id]);
        self::assertSame(['usd' => 0.625, 'unknown' => 1], $calls->spentIn($conversation));
        $db->close();
    }
}
