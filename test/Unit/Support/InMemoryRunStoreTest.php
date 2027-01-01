<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Support;

use OpenCCK\Test\Support\InMemoryConversationRepository;
use OpenCCK\Test\Support\InMemoryRunRepository;
use OpenCCK\Test\Support\InMemoryTranscriptRepository;
use OpenCCK\Test\Support\RunStoreContract;

final class InMemoryRunStoreTest extends RunStoreContract {
    protected function setUp(): void {
        parent::setUp();
        $this->runs = new InMemoryRunRepository();
        $this->transcript = new InMemoryTranscriptRepository();
        $this->transcript->runs = $this->runs;
        $this->conversations = new InMemoryConversationRepository();
        $this->conversations->pinned = true;
        $this->conversations->transcript = $this->transcript;
        $this->conversations->openConversation(1, 'test', '1');
        $this->memberId = 1;
        $this->conversationId = 1;
    }

    protected function forgetStart(): void {
        \assert($this->conversations instanceof InMemoryConversationRepository);
        unset($this->conversations->starts[$this->conversationId]);
    }
}
