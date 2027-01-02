<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\Infrastructure\Repository\PostgresGroupTalkRepository;
use OpenCCK\Test\Support\TestDatabase;

/**
 * @group integration
 */
final class PostgresGroupTalkRepositoryTest extends AsyncTestCase {
    public function testTheTalkIsKeptByTopicAndForgottenWithTheChat(): void {
        $db = TestDatabase::connect();
        $talk = new PostgresGroupTalkRepository($db);
        foreach (['один', 'два', 'три'] as $line) {
            $talk->add('telegram', '-100', '12', $line);
        }
        $talk->add('telegram', '-100', '13', 'чужая тема');

        self::assertSame([['два', 'три'], 3], self::shown($talk->unseen('telegram', '-100', '12', '12', 0, 3600, 2)), 'the latest, oldest first');
        self::assertSame([['чужая тема'], 1], self::shown($talk->unseen('telegram', '-100', '13', '13', 0, 3600, 10)));
        self::assertSame([[], 0], self::shown($talk->unseen('telegram', '-100', '', '', 0, 3600, 10)));
        $seen = $talk->unseen('telegram', '-100', '12', '12', 0, 3600, 10)[0][1]->id ?? 0;
        self::assertSame([['три'], 1], self::shown($talk->unseen('telegram', '-100', '12', '12', $seen, 3600, 10)), 'after the mark');

        $talk->forget('telegram', '-100');
        self::assertSame([[], 0], self::shown($talk->unseen('telegram', '-100', '12', '12', 0, 3600, 10)));
        $db->close();
    }

    /** spec: brief/agent-loop.md#чужое-сообщение-в-группе */
    public function testALineOfSomebodyElsesTextIsKnown(): void {
        $db = TestDatabase::connect();
        $talk = new PostgresGroupTalkRepository($db);
        $talk->forget('telegram', '-102');
        $talk->add('telegram', '-102', '3', 'Анна: своё', '10');
        self::assertFalse($talk->outsiderSince('telegram', '-102', '3', 3600));
        $talk->add('telegram', '-102', '3', 'Анна: пересланное', '10', true);
        self::assertTrue($talk->outsiderSince('telegram', '-102', '3', 3600));
        self::assertFalse($talk->outsiderSince('telegram', '-102', '4', 3600), 'another topic');
        self::assertSame([false, true], array_map(static fn(\OpenCCK\Domain\Group\TalkLine $line): bool => $line->outsider, $talk->unseen('telegram', '-102', '3', '', 0, 3600, 10)[0]));
        $talk->forget('telegram', '-102');
        $db->close();
    }

    public function testUnseenLeavesOutTheTurnsOfTheConversation(): void {
        $db = TestDatabase::connect();
        $talk = new PostgresGroupTalkRepository($db);
        $talk->forget('telegram', '-101');
        $talk->add('telegram', '-101', '', 'Анна: сделай отчёт', '10');
        $talk->turn('telegram', '-101', '', '10', '');
        $talk->add('telegram', '-101', '', 'Борис: а я за чай', '11');
        $talk->add('telegram', '-101', '', 'Анна: просто мысль вслух', '10');

        $unseen = $talk->unseen('telegram', '-101', '', '', 0, 3600, 10);
        self::assertSame([['Борис: а я за чай', 'Анна: просто мысль вслух'], 2], self::shown($unseen));
        self::assertSame('11', $unseen[0][0]->userId ?? null);
        self::assertSame(3, $talk->unseen('telegram', '-101', '', '77', 0, 3600, 10)[1], 'a turn of another conversation is talk for this one');

        $talk->forget('telegram', '-101');
        $db->close();
    }

    /**
     * @param array{list<\OpenCCK\Domain\Group\TalkLine>, int} $unseen
     * @return array{list<string>, int}
     */
    private static function shown(array $unseen): array {
        return [array_map(static fn(\OpenCCK\Domain\Group\TalkLine $line): string => $line->line, $unseen[0]), $unseen[1]];
    }
}
