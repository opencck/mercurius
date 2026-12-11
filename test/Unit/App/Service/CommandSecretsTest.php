<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use OpenCCK\App\Service\CommandSecrets;
use PHPUnit\Framework\TestCase;

/** spec: brief/client-app.md#секрет-набранный-в-приложении — what the chat service deletes, the copy masks */
final class CommandSecretsTest extends TestCase {
    public function testTheValuesOfCommandsAreMasked(): void {
        self::assertSame('/secret db •••', CommandSecrets::mask('/secret db s3cr3t'));
        self::assertSame('/secret Shop: •••', CommandSecrets::mask('/secret Shop: db s3cr3t example.com'));
        self::assertSame('/set OPENROUTER_API_KEY •••', CommandSecrets::mask('/set OPENROUTER_API_KEY sk-or-v1-x'));
        self::assertSame('/claude code •••', CommandSecrets::mask('/claude code abc#def'));
        self::assertSame('/antigravity code •••', CommandSecrets::mask('/antigravity code 4/0Ab'));
        self::assertSame('/export •••', CommandSecrets::mask('/export pass word'));
        self::assertSame('/import •••', CommandSecrets::mask('/import hunter2'));
        self::assertSame('/project export •••', CommandSecrets::mask('/project export hunter2'));
        self::assertSame("/new\n/secret db •••", CommandSecrets::mask("/new\n/secret db s3cr3t"));
    }

    public function testWhatCarriesNoValueStays(): void {
        foreach (['/secret - db', '/secret', '/set PLACE_FEED_DAYS 3', '/claude login', '/import yes', '/project Work', 'hello', '/skills'] as $text) {
            self::assertSame($text, CommandSecrets::mask($text));
            self::assertFalse(CommandSecrets::carries($text), $text);
        }
    }

    public function testARemovalIsOnlyADashAndANameAndAMentionOfTheBotIsTheCommand(): void {
        self::assertSame('/secret - foo: •••', CommandSecrets::mask('/secret - foo: db s3cr3t'), 'a project named "- foo"');
        self::assertSame('/secret@bot db •••', CommandSecrets::mask('/secret@bot db s3cr3t'));
        self::assertFalse(CommandSecrets::carries('/secret - db-pass'));
    }

    public function testATextWithoutASecretStaysAsItIs(): void {
        foreach (["/stop\n\nhi", "/new\r\nhello\r\n\r\nthere", '  hi  '] as $text) {
            self::assertFalse(CommandSecrets::carries($text), $text);
            self::assertSame($text, CommandSecrets::mask($text));
        }
    }

    public function testAKeyOnTheLinesAfterTheCommandIsMaskedWhole(): void {
        $masked = CommandSecrets::mask("/secret key -----BEGIN OPENSSH PRIVATE KEY-----\nAAAA\n-----END OPENSSH PRIVATE KEY-----");

        self::assertSame('/secret key •••', $masked);
    }
}
