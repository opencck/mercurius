<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\I18n;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\I18n\CatalogTranslator;
use OpenCCK\Infrastructure\I18n\ScopedTranslator;

use function Amp\async;
use function Amp\delay;

/** spec: brief/client-app.md#чтения-разделов-управления */
final class ScopedTranslatorTest extends AsyncTestCase {
    private const CATALOGS = ['ru' => ['hi' => 'привет'], 'en' => ['hi' => 'hello'], 'zh' => ['hi' => '你好']];

    private static function languages(): ScopedTranslator {
        return new ScopedTranslator(new CatalogTranslator('ru', self::CATALOGS), self::CATALOGS);
    }

    public function testOnlyALanguageOfTheListIsTaken(): void {
        $l = self::languages();
        self::assertSame(['ru', 'en', 'zh'], array_map($l->allowed(...), ['ru', 'en', 'zh']));
        foreach (['de', 'RU', 'ru-RU', '../en', "en\n", str_repeat('en', 150), 1, ['en'], null, true] as $bad) {
            self::assertNull($l->allowed($bad));
        }
    }

    public function testALanguageHoldsInsideTheReadAndEndsWithIt(): void {
        $l = self::languages();
        self::assertSame(['hello', 'en', 'привет'], [$l->within('en', static fn(): string => $l->t('hi')), $l->within('en', static fn(): string => $l->language()), $l->t('hi')]);
        self::assertSame('привет', $l->within(null, static fn(): string => $l->t('hi')));
        try {
            $l->within('zh', static fn(): int => intdiv(1, (int) ($l->t('hi') === 'hi')));
        } catch (\DivisionByZeroError) {
            // the scope ends with the read all the same
        }
        self::assertSame('привет', $l->t('hi'));
    }

    public function testAnotherFiberKeepsTheLanguageOfTheAgent(): void {
        $l = self::languages();
        $read = async(static fn(): string => $l->within('en', static function () use ($l): string {
            delay(0.02);
            return $l->t('hi');
        }));
        $other = async(static function () use ($l): string {
            delay(0.01);
            return $l->t('hi');
        });
        self::assertSame(['привет', 'hello'], [$other->await(), $read->await()]);
    }
}
