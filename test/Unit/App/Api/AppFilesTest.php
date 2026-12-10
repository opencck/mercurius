<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use OpenCCK\App\Api\AppFiles;
use PHPUnit\Framework\TestCase;

/** spec: brief/client-app.md#файлы-клиентского-приложения — the bytes of files of app chats kept for download */
final class AppFilesTest extends TestCase {
    private float $now = 1000.0;

    public function testAFileIsKeptByChatAndId(): void {
        $files = new AppFiles();
        $files->keep('ws:c1', 'm1', 'a.txt', 'text/plain', 'hello');

        self::assertSame(['name' => 'a.txt', 'mime' => 'text/plain', 'bytes' => 'hello'], $files->get('ws:c1', 'm1'));
        self::assertTrue($files->has('ws:c1', 'm1'));
        self::assertNull($files->get('ws:c2', 'm1'), 'another chat does not see it');
        self::assertNull($files->get('ws:c1', 'm2'));
    }

    public function testTheLeastRecentlyUsedGoesPastTheBoundAndABigFileIsNotKept(): void {
        $files = new AppFiles(totalBytes: 10, fileMax: 6);
        $files->keep('ws:c1', 'a', 'a', null, '1234');
        $files->keep('ws:c1', 'b', 'b', null, '1234');
        $files->get('ws:c1', 'a');
        $files->keep('ws:c1', 'c', 'c', null, '1234');
        $files->keep('ws:c1', 'd', 'd', null, '1234567');

        self::assertTrue($files->has('ws:c1', 'a'), 'read lately');
        self::assertFalse($files->has('ws:c1', 'b'), 'the least recently used');
        self::assertTrue($files->has('ws:c1', 'c'));
        self::assertFalse($files->has('ws:c1', 'd'), 'larger than a file may be');
        self::assertSame(8, $files->bytes());
    }

    public function testTheDefaultBoundsAreThoseOfTheSpec(): void {
        self::assertSame(256_000_000, AppFiles::TOTAL_BYTES);
        self::assertSame(64_000_000, AppFiles::FILE_MAX);
    }

    public function testAFileFrameOfTheBotIsKeptFromTheRecorder(): void {
        $files = new AppFiles();
        $files->recorded('ws:p7', ['type' => 'file', 'id' => 'm9', 'kind' => 'document', 'name' => 'r.pdf', 'content_base64' => base64_encode('%PDF'), 'chat' => 'ws:p7', 'seq' => 3]);
        $files->recorded('ws:p7', ['type' => 'message', 'id' => 'm10', 'text' => 'hi']);
        $files->recorded('ws:p7', ['type' => 'file', 'id' => 'm11', 'name' => 'x', 'content_base64' => '%%%']);

        self::assertSame(['name' => 'r.pdf', 'mime' => null, 'bytes' => '%PDF'], $files->get('ws:p7', 'm9'));
        self::assertFalse($files->has('ws:p7', 'm10'));
        self::assertFalse($files->has('ws:p7', 'm11'), 'content that is not base64 is not kept');
    }

    public function testAnUploadIsBoundToItsMemberAndChatAndUsedOnce(): void {
        $files = new AppFiles(clock: fn(): float => $this->now);
        $id = $files->expect(7, 'ws:c1', 'a.txt', 'text/plain', 5);
        self::assertNotNull($id);

        self::assertSame(['member' => 7, 'chat' => 'ws:c1', 'name' => 'a.txt', 'mime' => 'text/plain', 'size' => 5], $files->expected($id));
        self::assertNull($files->claim($id, 7, 'ws:c1'), 'not arrived yet');
        $files->arrived($id, 'ws:u1');
        self::assertNull($files->expected($id), 'the bytes came once');
        self::assertNull($files->claim($id, 8, 'ws:c1'), 'another member');
        self::assertNull($files->claim($id, 7, 'ws:c2'), 'another chat');
        self::assertSame('ws:u1', $files->claim($id, 7, 'ws:c1'));
        $files->used($id);
        self::assertNull($files->claim($id, 7, 'ws:c1'), 'used');
    }

    public function testAnUploadNotUsedInTimeIsForgotten(): void {
        $files = new AppFiles(clock: fn(): float => $this->now);
        $id = $files->expect(7, 'ws:c1', 'a.txt', null, 5);
        self::assertNotNull($id);
        $files->arrived($id, 'ws:u1');
        $this->now += (float) AppFiles::UPLOAD_TTL + 1.0;

        self::assertNull($files->claim($id, 7, 'ws:c1'));
    }

    public function testNamesAreCleaned(): void {
        self::assertSame('passwd', AppFiles::cleanName('../../etc/passwd'));
        self::assertSame('b.txt', AppFiles::cleanName('C:\\a\\b.txt'));
        self::assertSame('ab.txt', AppFiles::cleanName("a\x00\x1b\u{202E}b.txt"));
        self::assertSame('отчёт.pdf', AppFiles::cleanName('  отчёт.pdf '));
        self::assertNull(AppFiles::cleanName(''));
        self::assertNull(AppFiles::cleanName("\x01\x02"));
        self::assertNull(AppFiles::cleanName('..'));
        $long = AppFiles::cleanName(str_repeat('я', 300));
        self::assertNotNull($long);
        self::assertLessThanOrEqual(255, strlen($long));
        self::assertTrue(mb_check_encoding($long, 'UTF-8'));
    }

    /** spec: brief/client-app.md#файлы-клиентского-приложения — one member cannot spend the memory of all */
    public function testAMemberHasABudgetOfUploadsInBytesAndInNumber(): void {
        $files = new AppFiles(clock: fn(): float => $this->now);
        $ids = [];
        for ($i = 0; $i < 10; $i++) {
            $ids[] = $files->expect(7, 'ws:c1', 'a', null, 20_000_000);
        }
        self::assertNotContains(null, $ids);
        self::assertNull($files->expect(7, 'ws:c1', 'a', null, 1), 'past 10 files of 20 MB');
        self::assertNotNull($files->expect(8, 'ws:c1', 'a', null, 20_000_000), 'another member has a budget of their own');

        $files->arrived((string) $ids[0], 'ws:u1');
        $files->used((string) $ids[0]);
        self::assertNull($files->expect(7, 'ws:c1', 'a', null, 1), 'a sent file stays in the budget while it is kept for the agent');
        $this->now += (float) AppFiles::UPLOAD_KEPT + 1.0;
        self::assertNotNull($files->expect(7, 'ws:c1', 'a', null, 1));

        $small = new AppFiles();
        for ($i = 0; $i < AppFiles::MEMBER_UPLOADS; $i++) {
            self::assertNotNull($small->expect(9, 'ws:c1', 'a', null, 1));
        }
        self::assertNull($small->expect(9, 'ws:c1', 'a', null, 1), 'past the number of uploads of a member');
    }
}
