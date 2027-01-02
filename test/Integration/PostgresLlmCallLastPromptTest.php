<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\Domain\Entity\LlmCall;
use OpenCCK\Infrastructure\Repository\PostgresLlmCallRepository;
use OpenCCK\Test\Support\TestDatabase;

/**
 * spec: brief/client-app.md#сведения-для-шапки-чата — the prompt of the last call of the agent's loop in a conversation
 *
 * @group integration
 */
final class PostgresLlmCallLastPromptTest extends AsyncTestCase {
    public function testTheLastCallOfTheLoopThatWentThrough(): void {
        $db = TestDatabase::connect();
        [, $conversation] = TestDatabase::conversation($db, 'prompt-' . bin2hex(random_bytes(4)));
        $calls = new PostgresLlmCallRepository($db);
        self::assertNull($calls->lastPrompt($conversation));

        $calls->record(new LlmCall($conversation, 'agent', 'a/one', null, null, 100, 10, 900, 50, 0, null, 5, fixedTokens: 700));
        $calls->record(new LlmCall($conversation, 'compaction', 'a/cheap', null, null, 5000, 10, 0, 0, 0, null, 5));
        $calls->record(new LlmCall($conversation, 'agent', 'a/two', null, 'timeout', 0, 10, 0, 0, 0, null, 5));

        self::assertSame(['model' => 'a/one', 'tokens' => 1050, 'fixed' => 700], $calls->lastPrompt($conversation));
        $db->close();
    }

    /** spec: brief/client-app.md#токены-хода — a subagent that goes on is counted, another run is not */
    public function testTheTokensOfARunAndOfTheRunsBelowIt(): void {
        $db = TestDatabase::connect();
        [$member, $conversation] = TestDatabase::conversation($db, 'under-' . bin2hex(random_bytes(4)));
        [, $inner] = TestDatabase::conversation($db, 'inner-' . bin2hex(random_bytes(4)));
        [, $other] = TestDatabase::conversation($db, 'other-' . bin2hex(random_bytes(4)));
        $runs = new \OpenCCK\Infrastructure\Repository\PostgresRunRepository($db);
        $limits = new \OpenCCK\Domain\Agent\RunLimits(30, 100_000, 900, 120);
        $top = $runs->start($conversation, $member, 'a/one', $limits);
        self::assertNotNull($top);
        $child = $runs->start($inner, $member, 'a/one', $limits, $top->id);
        $otherRun = $runs->start($other, $member, 'a/one', $limits);
        self::assertNotNull($child);
        self::assertNotNull($otherRun);
        $calls = new PostgresLlmCallRepository($db);
        self::assertSame(0, $calls->tokensUnder($top->id));
        $calls->record(new LlmCall($conversation, 'agent', 'a/one', null, null, 100, 10, 905, 50, 0, null, 5, $top->id));
        $calls->record(new LlmCall($inner, 'agent', 'a/one', null, null, 1000, 20, 0, 0, 0, null, 5, $child->id));
        $calls->record(new LlmCall($other, 'agent', 'a/one', null, null, 7000, 20, 0, 0, 0, null, 5, $otherRun->id));
        self::assertSame(100 + 10 + 2 * 50 + 91 + 1020, $calls->tokensUnder($top->id));
        self::assertSame(30, $calls->writtenUnder($top->id));
        $db->close();
    }
}
