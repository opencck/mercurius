<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use OpenCCK\App\Service\SettingsFile;
use PHPUnit\Framework\TestCase;

/** spec: brief/client-app.md#файл-настроек */
final class SettingsFileTest extends TestCase {
    public function testOnlyTheKnownKeysOfTheRightKindAreTaken(): void {
        self::assertSame(
            ['spinnerVerbs' => ['mode' => 'append', 'verbs' => ['Brewing tea']], 'prefersReducedMotion' => true],
            SettingsFile::parse('{"spinnerVerbs":{"mode":"append","verbs":["Brewing\n tea",7,"","Brewing tea","' . str_repeat('x', 41) . '"]},"prefersReducedMotion":true,"promptSuggestionEnabled":"yes","model":"x"}'),
        );
        self::assertSame([], SettingsFile::parse('{"spinnerVerbs":{"mode":"other","verbs":["A"]}}'));
        foreach (['', '[]', '{broken', '"x"', '{"a":"' . str_repeat('x', SettingsFile::MAX_BYTES) . '"}'] as $broken) {
            self::assertNull(SettingsFile::parse($broken));
        }
    }

    public function testAWordCannotTurnTheTextAround(): void {
        $verbs = SettingsFile::parse('{"spinnerVerbs":{"mode":"replace","verbs":["a\u202eb\u200bc"]}}')['spinnerVerbs']['verbs'] ?? null;
        self::assertSame(['abc'], $verbs);
    }

    public function testTheNearerLevelReplacesAndWordsAppend(): void {
        $words = static fn(string $mode, string ...$verbs): array => ['spinnerVerbs' => ['mode' => $mode === 'replace' ? 'replace' : 'append', 'verbs' => array_values($verbs)]];
        self::assertSame([], SettingsFile::merge([]));
        self::assertFalse(SettingsFile::merge([['promptSuggestionEnabled' => true], [], ['promptSuggestionEnabled' => false]])['promptSuggestionEnabled'] ?? null);
        self::assertSame($words('append', 'A', 'B'), SettingsFile::merge([$words('append', 'A'), $words('append', 'B', 'A')]));
        self::assertSame($words('replace', 'A', 'B'), SettingsFile::merge([$words('replace', 'A'), $words('append', 'B')]));
        self::assertSame($words('replace', 'B'), SettingsFile::merge([$words('append', 'A'), $words('replace', 'B')]));
        self::assertSame($words('append'), SettingsFile::merge([$words('replace', 'A'), $words('replace')]), 'an empty replace brings the words of the app back');
    }

    public function testAWrittenFileIsChecked(): void {
        self::assertTrue(SettingsFile::names('projects/3/.mercurius/settings.json'));
        self::assertTrue(SettingsFile::names('.mercurius\\settings.json'));
        self::assertFalse(SettingsFile::names('app/settings.json'));
        self::assertNull(SettingsFile::problem('{"prefersReducedMotion":true}'));
        self::assertSame('tool.write_file.settings_not_json', SettingsFile::problem('{')['key'] ?? null);
        self::assertSame(['key' => 'tool.write_file.settings_keys', 'value' => 'spinnerVerb, prefersReducedMotion'], SettingsFile::problem('{"spinnerVerb":{},"prefersReducedMotion":1}'));
    }
}
