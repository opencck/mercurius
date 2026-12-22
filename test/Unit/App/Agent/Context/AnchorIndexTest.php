<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Context;

use OpenCCK\App\Agent\Context\AnchorIndex;
use PHPUnit\Framework\TestCase;

/**
 * The exact identifiers of the compacted part stay word for word: a summary may retell, the index may not.
 *
 * spec: brief/agent-loop.md#сжатие-контекста
 */
final class AnchorIndexTest extends TestCase {
    public function testIdentifiersOfTheTextAreCollectedOnceWithTheirCount(): void {
        $text = "Коммит 3802092a1f, ещё раз 3802092a1f. Файл src/App/Agent/AgentLoop.php и migrations/0057_http_cookies.sql.\n"
            . "Ошибка RuntimeException: duplicate key value. Задача #1234, адрес https://mercurius.srv.example.com/a2a/ws.";

        $index = AnchorIndex::build($text);

        self::assertStringContainsString(AnchorIndex::HEADING, $index);
        self::assertStringContainsString('3802092a1f(x2)', $index);
        self::assertStringContainsString('src/App/Agent/AgentLoop.php', $index);
        self::assertStringContainsString('migrations/0057_http_cookies.sql', $index);
        self::assertStringContainsString('RuntimeException: duplicate key value', $index);
        self::assertStringContainsString('#1234', $index);
        self::assertStringContainsString('https://mercurius.srv.example.com/a2a/ws', $index);
        self::assertSame('', AnchorIndex::build('просто разговор без идентификаторов'));
    }

    /**
     * An error line or a link with Cyrillic past the length cap is cut between letters, not inside one: a cut
     * letter made the summary invalid UTF-8, the database refused to store it, and every run of the conversation
     * crashed at compaction.
     */
    public function testErrorsAndLinksWithCyrillicAreCutBetweenLetters(): void {
        $text = 'Ошибка: RuntimeException не удалось записать файл в каталог проекта, причина неизвестна совсем никак' . "\n"
            . 'Ссылка https://пример.рф/' . str_repeat('страница', 20) . "\n";

        $index = AnchorIndex::build($text);

        self::assertTrue(mb_check_encoding($index, 'UTF-8'));
        self::assertStringContainsString('RuntimeException не удалось', $index);
        self::assertStringContainsString('https://пример.рф/страница', $index);
    }

    public function testAnOldIndexInASummaryIsCutOffBeforeANewOneIsAdded(): void {
        $summary = "Сводка.\n\n" . AnchorIndex::HEADING . "\nfiles: a/b.php";

        self::assertSame('Сводка.', AnchorIndex::strip($summary));
    }
}
