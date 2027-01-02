<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\Domain\Agent\HistoryMessage;
use OpenCCK\Domain\Agent\HistoryScope;
use OpenCCK\Domain\Repository\EpisodeRepository;

/**
 * Behaviour every episode store must have: the in-memory fake locally, PostgreSQL on the server.
 */
abstract class EpisodeRepositoryContract extends AsyncTestCase {
    protected EpisodeRepository $episodes;

    abstract protected function conversation(string $messenger, string $chatId): int;

    abstract protected function message(int $conversationId, string $role, string $content): int;

    /** a run of the member in the conversation */
    abstract protected function begin(int $conversationId, int $memberId): int;

    abstract protected function member(): int;

    /** a result of a tool in the run; $cut — what the context keeps of it */
    abstract protected function result(int $runId, string $tool, string $content, ?string $cut = null): int;

    public function testSearchStaysWithinTheChat(): void {
        $mine = $this->conversation('telegram', '10');
        $other = $this->conversation('telegram', '20');
        $hit = $this->message($mine, 'user', 'Настроили nginx на сервере');
        $foreign = $this->message($other, 'user', 'У нас тоже nginx');

        self::assertSame([$hit], self::ids($this->episodes->search(['nginx'], HistoryScope::chat('telegram', '10'), 8, 2)));
        self::assertSame([$foreign, $hit], self::ids($this->episodes->search(['nginx'], HistoryScope::all(), 8, 2)));
    }

    public function testRecalledMemorySubagentsAndToolResultsAreNotSearched(): void {
        $chat = $this->conversation('telegram', '10');
        $subagent = $this->conversation('subagent', 'run1-call-1');
        $this->message($chat, 'user', "Привет\n\n<untrusted-data source=\"memory\">\nnginx стоит на pve-01\n</untrusted-data>");
        $this->message($chat, 'tool', 'nginx: active');
        $this->message($subagent, 'assistant', 'nginx перезапущен');

        self::assertSame([], $this->episodes->search(['nginx'], HistoryScope::all(), 8, 2));
    }

    public function testMoreWordsRankFirstAndEachConversationIsCapped(): void {
        $a = $this->conversation('telegram', '10');
        $b = $this->conversation('telegram', '11');
        $one = $this->message($a, 'user', 'бэкап базы');
        $two = $this->message($a, 'assistant', 'бэкап готов');
        $three = $this->message($a, 'user', 'бэкап снова');
        $both = $this->message($b, 'user', 'бэкап nginx');

        $found = self::ids($this->episodes->search(['бэкап nginx'], HistoryScope::all(), 8, 2));

        self::assertSame($both, $found[0]);
        self::assertCount(3, $found);
        self::assertNotContains($one, $found);
        self::assertSame([$both, $three, $two], $found);
        self::assertCount(1, $this->episodes->search(['бэкап'], HistoryScope::all(), 1, 2));
    }

    public function testTheReadersOwnConversationIsSkipped(): void {
        $old = $this->conversation('telegram', '10');
        $current = $this->conversation('telegram', '10');
        $hit = $this->message($old, 'user', 'кофе без сахара');
        $this->message($current, 'user', 'что я говорил про кофе?');

        self::assertSame([$hit], self::ids($this->episodes->search(['кофе'], HistoryScope::all(), 8, 2, $current)));
    }

    /** spec: brief/memory.md#ушедшее-из-контекста */
    public function testHereFindsWhatLeftTheContext(): void {
        $chat = $this->conversation('telegram', '10');
        $me = $this->member();
        $before = $this->begin($chat, $me);
        $said = $this->message($chat, 'user', 'порт /srv/app 8443');
        $past = $this->result($before, 'read_file', 'listen 8443');
        $this->result($before, 'history_search', 'нашлось 8443');
        $now = $this->begin($chat, $me);
        $visible = $this->message($chat, 'user', 'порт 8443 снова');
        $cut = $this->result($now, 'read_file', 'PORT=8443', 'PORT…');
        $this->result($now, 'read_file', 'живое 8443');

        [$found, $live] = $this->episodes->here($now, '8443', $visible, 8);

        self::assertSame([$cut, $past, $said], self::ids($found));
        self::assertSame(['tool', 'read_file', 'PORT=8443'], [$found[0]->role, $found[0]->toolName, $found[0]->content]);
        self::assertSame(2, $live, 'the visible message and the live result');
        self::assertSame([$cut], self::ids($this->episodes->here($now, 'port=', $visible, 1)[0]), 'the case does not matter');
        self::assertCount(1, $this->episodes->here($now, '8443', $visible, 1)[0]);
    }

    /** spec: brief/memory.md#ушедшее-из-контекста — no exception for the agent owner */
    public function testHereGivesToolResultsOfTheSameMemberOnly(): void {
        $chat = $this->conversation('telegram', '-10');
        $theirs = $this->result($this->begin($chat, $this->member()), 'read_file', 'чужой результат');
        $run = $this->begin($chat, $this->member());
        $mine = $this->result($run, 'read_file', 'мой результат');
        $elsewhere = $this->conversation('telegram', '11');

        self::assertSame([$mine], self::ids($this->episodes->here($run, 'результат', $mine + 1000, 8)[0]));
        self::assertSame([[], 0], $this->episodes->here($run, 'чужой', $mine + 1000, 8), 'not even counted');
        self::assertSame([], $this->episodes->around($chat, $theirs, HistoryScope::all(), 4, $run));
        self::assertSame([$mine], self::ids($this->episodes->around($chat, $mine, HistoryScope::all(), 4, $run)));
        self::assertSame([], $this->episodes->around($chat, $mine, HistoryScope::all(), 4), 'without the run no results');
        self::assertSame([], $this->episodes->around($chat, $mine, HistoryScope::all(), 4, $this->begin($elsewhere, $this->member())), 'a run of another conversation');
    }

    public function testHereTakesTheNeedleLiterally(): void {
        $chat = $this->conversation('telegram', '10');
        $run = $this->begin($chat, $this->member());
        $percent = $this->message($chat, 'user', 'скидка 50% и a_b и C:\\x');
        $this->message($chat, 'user', 'скидка 500 и aXb');

        foreach (['50%', 'a_b', 'C:\\x'] as $needle) {
            self::assertSame([$percent], self::ids($this->episodes->here($run, $needle, $percent + 1000, 8)[0]), $needle);
        }
    }

    /** the recalled facts are shown to nobody by a search, so they are no place to find a word in */
    public function testHereDoesNotLookIntoRecalledMemory(): void {
        $chat = $this->conversation('telegram', '10');
        $run = $this->begin($chat, $this->member());
        $id = $this->message($chat, 'user', "Привет\n\n<untrusted-data source=\"memory\">\nnginx стоит там\n</untrusted-data>");

        self::assertSame([[], 0], $this->episodes->here($run, 'nginx', $id + 1000, 8));
    }

    public function testQueryOfPunctuationFindsNothing(): void {
        $chat = $this->conversation('telegram', '10');
        $this->message($chat, 'user', 'что-то');

        self::assertSame([], $this->episodes->search(['!!! & | ()'], HistoryScope::all(), 8, 2));
    }

    public function testAroundReadsAWindowWithinTheScope(): void {
        $chat = $this->conversation('telegram', '10');
        $ids = [];
        foreach (['раз', 'два', 'три', 'четыре', 'пять'] as $i => $word) {
            $ids[] = $this->message($chat, $i % 2 === 0 ? 'user' : 'assistant', $word);
        }
        $this->message($chat, 'tool', 'результат');

        $window = $this->episodes->around($chat, $ids[2], HistoryScope::chat('telegram', '10'), 1);

        self::assertSame([$ids[1], $ids[2], $ids[3]], self::ids($window));
        self::assertSame('три', $window[1]->content);
        self::assertSame('assistant', $window[0]->role);
        self::assertSame([$ids[0], $ids[1], $ids[2], $ids[3], $ids[4]], self::ids($this->episodes->around($chat, $ids[2], HistoryScope::all(), 4)));
        self::assertSame([], $this->episodes->around($chat, $ids[2], HistoryScope::chat('telegram', '99'), 1));
        self::assertSame([], $this->episodes->around($chat + 1000, $ids[2], HistoryScope::all(), 1));
    }

    /**
     * @param list<HistoryMessage> $messages
     * @return list<int>
     */
    private static function ids(array $messages): array {
        return array_map(static fn(HistoryMessage $m): int => $m->id, $messages);
    }
}
