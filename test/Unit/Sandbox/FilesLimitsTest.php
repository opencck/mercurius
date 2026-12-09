<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Sandbox;

use OpenCCK\App\Agent\Tool\Messaging\SendFileTool;
use OpenCCK\Sandbox\Files;
use PHPUnit\Framework\TestCase;

/**
 * spec: brief/agent-loop.md#файлы-между-ядром-песочницей-и-чатом — a file read from the sandbox comes back whole up to the size a read allows
 *       (otherwise a video of 7.8 MB comes back as broken base64: a read window of 8 MB of base64 holds about 6 MB)
 */
final class FilesLimitsTest extends TestCase {
    public function testTheReadWindowHoldsTheBase64OfTheLargestFileARead(): void {
        self::assertGreaterThanOrEqual((int) ceil(Files::FETCH_MAX / 3) * 4, 2 * Files::READ_WINDOW, 'head and tail together hold the whole base64');
    }

    public function testWhatIsReadWholeIntoMemoryFitsWhatTheSandboxReads(): void {
        self::assertLessThanOrEqual(Files::FETCH_MAX, SendFileTool::MAX_BYTES);
    }
}
