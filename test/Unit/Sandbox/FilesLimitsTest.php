<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Sandbox;

use OpenCCK\App\Agent\Tool\Messaging\SendFileTool;
use OpenCCK\Infrastructure\Browser\BrowserClient;
use OpenCCK\Sandbox\Files;
use PHPUnit\Framework\TestCase;

/**
 * spec: brief/agent-loop.md#песочница — a file read from the sandbox comes back whole up to the size a read allows
 *       (found on F: a video of 7.8 MB came back as broken base64 — the read window held 8 MB of base64, about 6 MB)
 */
final class FilesLimitsTest extends TestCase {
    public function testTheReadWindowHoldsTheBase64OfTheLargestFileARead(): void {
        self::assertGreaterThanOrEqual((int) ceil(Files::FETCH_MAX / 3) * 4, 2 * Files::READ_WINDOW, 'head and tail together hold the whole base64');
    }

    public function testWhatTheAgentSendsAndDownloadsFitsWhatTheSandboxReadsAndWrites(): void {
        self::assertLessThanOrEqual(Files::FETCH_MAX, SendFileTool::MAX_BYTES);
        self::assertLessThanOrEqual(Files::FETCH_MAX, BrowserClient::DOWNLOAD_MAX, 'a download is read back to be sent');
    }
}
