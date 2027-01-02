<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Media;

use Amp\Cancellation;
use OpenCCK\App\Agent\Sandbox\Sandbox;
use OpenCCK\App\Agent\Sandbox\SandboxFailure;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Agent\SentFile;
use OpenCCK\Domain\Repository\SentFileRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * The files the agent sent: a reply to one of them is about the file in the folder, and one more copy of it in `inbox/` made
 * the agent work on the copy. The path is given only in the same folder and only while the file is as it was sent.
 *
 * spec: brief/internet.md#приём
 * ref: references/hermes-agent/plugins/platforms/telegram/telegram_media_fetch.py@e96221fa:L102-L122 — hermes downloads the
 *      file of a message replied to every time; the register of sent files is ours
 */
final class SentFiles {
    public const DAYS = 30;

    public function __construct(
        private readonly SentFileRepository $files,
        private readonly Sandbox $sandbox,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {}

    /** Remembers a file that has just been sent; a failure only costs a copy later. */
    public function sent(string $chatId, ?string $messageId, int $holder, SandboxLimits $limits, string $path, Cancellation $cancellation): void {
        if ($messageId === null || $messageId === '') {
            return;
        }
        try {
            $state = $this->state($holder, $limits, $path, $cancellation);
            if ($state !== null) {
                $this->files->save(new SentFile($chatId, $messageId, $holder, $path, $state[0], $state[1]));
            }
        } catch (Throwable $e) {
            $this->logger->notice('A sent file was not remembered', ['error' => $e::class]);
        }
    }

    /** The path of the file of a message the agent sent, when it lies unchanged in this folder. */
    public function path(string $chatId, ?string $messageId, int $holder, SandboxLimits $limits, Cancellation $cancellation): ?string {
        $file = $messageId === null ? null : $this->files->find($chatId, $messageId);
        if ($file === null || $file->holder !== $holder) {
            return null;
        }
        try {
            return $this->state($holder, $limits, $file->path, $cancellation) === [$file->size, $file->modified] ? $file->path : null;
        } catch (SandboxFailure) {
            return null;
        }
    }

    /**
     * @return array{int, int}|null the size and the time of the last change; null — no such file
     * @throws SandboxFailure
     */
    private function state(int $holder, SandboxLimits $limits, string $path, Cancellation $cancellation): ?array {
        $seen = $this->sandbox->exec($holder, $limits, 'sent-' . $holder, "stat -L -c '%s %Y' -- '" . str_replace("'", "'\\''", $path) . "'", '.', 15, $cancellation);
        return $seen->exitCode === 0 && preg_match('~^(\d+) (\d+)$~', trim($seen->stdout), $m) === 1 ? [(int) $m[1], (int) $m[2]] : null;
    }
}
