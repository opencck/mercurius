<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent;

use OpenCCK\App\Agent\Silence;
use PHPUnit\Framework\TestCase;

/** spec: brief/scheduler.md#молчание-задания */
final class SilenceTest extends TestCase {
    /** @return iterable<string, array{string, bool}> */
    public static function autonomous(): iterable {
        yield 'the marker alone' => ['[SILENT]', true];
        yield 'at the start' => ['[SILENT] nothing new', true];
        yield 'at the end of one line' => ['Новых ответов нет. [SILENT]', true];
        yield 'the last line' => ["Проверил почту.\nНовых писем нет.\n[SILENT]", true];
        yield 'the first line' => ["[SILENT]\nничего не изменилось", true];
        yield 'bold and a dot' => ["Пусто.\n**[SILENT]**.", true];
        yield 'in the middle' => ['Ответ [SILENT] значит молчание, но тут отчёт', false];
        yield 'a line in the middle' => ["Отклик отправлен.\n[SILENT]\nОсталось 3 вакансии.", false];
        yield 'empty' => ['  ', false];
        yield 'a report' => ['Отправлено 2 отклика.', false];
    }

    /** @dataProvider autonomous */
    public function testAutonomous(string $text, bool $silent): void {
        self::assertSame($silent, Silence::autonomous($text));
    }

    public function testChatKeepsTheMarkerAtTheStart(): void {
        self::assertTrue(Silence::opens("  [SILENT] ok"));
        self::assertFalse(Silence::opens('Новых нет. [SILENT]'));
    }
}
