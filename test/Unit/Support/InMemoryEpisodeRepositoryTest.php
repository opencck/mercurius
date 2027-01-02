<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Support;

use OpenCCK\Test\Support\EpisodeRepositoryContract;
use OpenCCK\Test\Support\InMemoryEpisodeRepository;

final class InMemoryEpisodeRepositoryTest extends EpisodeRepositoryContract {
    private InMemoryEpisodeRepository $store;

    protected function setUp(): void {
        parent::setUp();
        $this->episodes = $this->store = new InMemoryEpisodeRepository();
    }

    protected function conversation(string $messenger, string $chatId): int {
        return $this->store->addConversation($messenger, $chatId);
    }

    protected function message(int $conversationId, string $role, string $content): int {
        return $this->store->addMessage($conversationId, $role, $content);
    }

    protected function begin(int $conversationId, int $memberId): int {
        return $this->store->addRun($conversationId, $memberId);
    }

    private int $members = 0;

    protected function member(): int {
        return ++$this->members;
    }

    protected function result(int $runId, string $tool, string $content, ?string $cut = null): int {
        return $this->store->addResult($runId, $tool, $content, $cut);
    }
}
