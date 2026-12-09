<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\CommandPolicy;

use OpenCCK\CommandPolicy\CardText;
use PHPUnit\Framework\TestCase;

/**
 * spec: brief/agent-loop.md#приостановленный-вызов-и-исход — the card shows what will run, not its harmless beginning
 */
final class CardTextTest extends TestCase {
    public function testPaddingCannotHideTheEnd(): void {
        $shown = CardText::command('type a.txt' . str_repeat(' ', 400) . '& del /s /q C:\Users\b\*');

        self::assertStringContainsString('& del /s /q', $shown);
        self::assertStringNotContainsString('  ', $shown);
    }

    public function testControlCharactersAreVisible(): void {
        $shown = CardText::command("dir\rdel x\x1b[2K\ttab");

        self::assertStringNotContainsString("\r", $shown);
        self::assertStringNotContainsString("\x1b", $shown);
        self::assertStringContainsString('del x', $shown);
    }

    public function testALongCommandShowsItsHeadTailAndWhatWasLeftOut(): void {
        $command = 'A' . str_repeat('x', 4000) . 'Z';
        $shown = CardText::command($command);

        self::assertStringStartsWith('A', $shown);
        self::assertStringEndsWith('Z', $shown);
        self::assertLessThan(2100, mb_strlen($shown));
        self::assertMatchesRegularExpression('/\d{4}/', $shown, 'how much is left out is said');
        self::assertSame('ls -la', CardText::command('ls -la'));
    }
}
