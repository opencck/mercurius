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

        $calls->record(new LlmCall($conversation, 'agent', 'a/one', null, null, 100, 10, 900, 50, 0, null, 5));
        $calls->record(new LlmCall($conversation, 'compaction', 'a/cheap', null, null, 5000, 10, 0, 0, 0, null, 5));
        $calls->record(new LlmCall($conversation, 'agent', 'a/two', null, 'timeout', 0, 10, 0, 0, 0, null, 5));

        self::assertSame(['model' => 'a/one', 'tokens' => 1050], $calls->lastPrompt($conversation));
        $db->close();
    }
}
