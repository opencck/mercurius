<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Amp\Cancellation;
use Amp\Sync\LocalKeyedMutex;
use Closure;
use OpenCCK\App\Agent\Sandbox\Sandbox;
use OpenCCK\App\Agent\Sandbox\SandboxFailure;
use OpenCCK\Domain\Entity\Member;
use Psr\Log\LoggerInterface;

/**
 * What a person does to the files of a source from the client app: writes a text over the one that was read, makes a file
 * or a folder, gives it another name, deletes it. The right is that of a person who may change the folder; a place of
 * secrets — of who keeps it, after a question. Nothing of git is written, moved or deleted by its path: a setting or a
 * hook there would be a program the next command of git starts.
 *
 * spec: brief/client-app.md#правка-файлов
 */
final class SourceEdits {
    /** bytes of a text a person writes */
    public const TEXT_MAX = 10_485_760;
    private const SECONDS = 80;
    /** where the text waits for the command that puts it in its place: snapshots and the tree of git leave the folder out */
    private const WAITING = '.cache/mercurius-edit-';

    private readonly LocalKeyedMutex $one;

    /**
     * @param Closure(Member, string): bool $changes the member may change what lies in the folder of a context
     * @param Closure(string, string): void $changed a source and its context, after a change
     */
    public function __construct(
        private readonly FileExplorer $explorer,
        private readonly Sandbox $sandbox,
        private readonly Closure $changes,
        private readonly Closure $changed,
        private readonly LoggerInterface $logger,
    ) {
        $this->one = new LocalKeyedMutex();
    }

    /** Whether the member edits the files of a source of the context. */
    public function may(Member $m, string $source, string $context): bool {
        return FileExplorer::ofMachine($source) ? $this->explorer->can($m, $source, 'explore.edit') : ($this->changes)($m, $context);
    }

    /**
     * @param string $sha256 of the text the person began with; '' — a new file
     * @return array{state: string, sha256?: string} `asks` — a place of secrets waits for the member's word
     * @throws AppChatError
     */
    public function write(Member $m, string $source, string $path, string $text, string $sha256, bool $consent, Cancellation $cancellation): array {
        $path = self::path($path);
        if (strlen($text) > self::TEXT_MAX || !mb_check_encoding($text, 'UTF-8') || str_contains($text, "\0") || ($sha256 !== '' && preg_match('/^[0-9a-f]{64}$/D', $sha256) !== 1)) {
            throw new AppChatError(AppChatError::LIMIT);
        }
        $context = $this->right($m, $source, 'write');
        if ($this->asks($m, $source, $path, $consent)) {
            return ['state' => 'asks'];
        }
        $done = $this->alone($m, $source, $context, 'write', $path, ['path' => $path, 'text' => base64_encode($text), 'sha256' => $sha256], function (int $holder, \OpenCCK\Domain\Agent\SandboxLimits $limits) use ($path, $text, $sha256, $cancellation): string {
            $from = self::WAITING . bin2hex(random_bytes(8));
            $this->sandbox->put($holder, $limits, $from, $text, $cancellation);
            return EditShell::write($path, $from, $sha256);
        }, $cancellation);
        return $done['state'] === EditShell::DONE ? $done + ['sha256' => hash('sha256', $text)] : $done;
    }

    /**
     * @return array{state: string}
     * @throws AppChatError
     */
    public function folder(Member $m, string $source, string $path, Cancellation $cancellation): array {
        $path = self::path($path);
        $context = $this->right($m, $source, 'folder');
        return $this->alone($m, $source, $context, 'folder', $path, ['path' => $path], static fn(): string => EditShell::folder($path), $cancellation);
    }

    /**
     * @return array{state: string}
     * @throws AppChatError
     */
    public function move(Member $m, string $source, string $path, string $to, bool $consent, Cancellation $cancellation): array {
        [$path, $to] = [self::path($path), self::path($to)];
        $context = $this->right($m, $source, 'move');
        // under another name a secret would be shown without a question
        if ($this->asks($m, $source, $path, $consent) || $this->asks($m, $source, $to, $consent)) {
            return ['state' => 'asks'];
        }
        return $this->alone($m, $source, $context, 'move', $path, ['path' => $path, 'to' => $to], static fn(): string => EditShell::move($path, $to), $cancellation);
    }

    /**
     * @param bool $forever the person was told that nothing keeps what is deleted
     * @return array{state: string} `unkept` — no snapshot has it: nothing was deleted
     * @throws AppChatError
     */
    public function drop(Member $m, string $source, string $path, bool $agreed, bool $forever, Cancellation $cancellation): array {
        $path = self::path($path);
        $context = $this->right($m, $source, 'drop');
        if (!$agreed) {
            throw new AppChatError(AppChatError::FORBIDDEN);
        }
        $this->asks($m, $source, $path, true);
        return $this->alone($m, $source, $context, 'drop', $path, ['path' => $path], static fn(): string => EditShell::drop($path, $forever), $cancellation);
    }

    /**
     * @param array<string, string> $fields for a machine
     * @param Closure(int, \OpenCCK\Domain\Agent\SandboxLimits): string $command for the sandbox
     * @return array{state: string}
     * @throws AppChatError
     */
    private function alone(Member $m, string $source, string $context, string $op, string $path, array $fields, Closure $command, Cancellation $cancellation): array {
        $lock = $this->one->acquire($source);
        try {
            $state = $this->explorer->edit($m, $source, $op, $fields, (float) self::SECONDS, $cancellation);
            if ($state === null) {
                [, $holder, $limits] = $this->explorer->place($m, $source, 'edit.' . $op);
                try {
                    $out = $this->sandbox->exec($holder, $limits, 'edit-' . bin2hex(random_bytes(4)), $command($holder, $limits), '.', self::SECONDS, $cancellation);
                } catch (SandboxFailure $e) {
                    $this->logger->notice('App edit did not run', ['context' => $context, 'op' => $op, 'error' => mb_substr($e->getMessage(), 0, 200)]);
                    throw new AppChatError(AppChatError::FOLDER);
                }
                $state = $out->timedOut ? EditShell::FAILED : EditShell::state($out->exitCode);
            }
        } finally {
            $lock->release();
        }
        $this->logger->notice('App edit', ['member' => $m->id, 'source' => $source, 'op' => $op, 'path' => $path, 'state' => $state] + (isset($fields['to']) ? ['to' => $fields['to']] : []));
        if ($state === EditShell::DONE) {
            ($this->changed)($source, $context);
        }
        return ['state' => $state];
    }

    /**
     * True — a place of secrets waits for the word of who keeps the folder; to anybody else it is a refusal.
     *
     * @throws AppChatError
     */
    private function asks(Member $m, string $source, string $path, bool $consent): bool {
        return $this->explorer->secretIn($m, $source, $path) && $this->explorer->waits($m, $source, $path, $consent);
    }

    /** @throws AppChatError */
    private function right(Member $m, string $source, string $op): string {
        $context = $this->explorer->context($m, $source, 'edit.' . $op);
        // whose the machine is, the machine itself is asked at the call
        if (!FileExplorer::ofMachine($source) && !($this->changes)($m, $context)) {
            $this->logger->notice('App edit refused', ['member' => $m->id, 'source' => mb_substr(mb_scrub($source), 0, 60), 'op' => $op]);
            throw new AppChatError(AppChatError::FORBIDDEN);
        }
        return $context;
    }

    /**
     * A path below the root that names nothing of git, however a system would read its name: case, a dot or a space at the
     * end, the short name of Windows.
     *
     * @throws AppChatError
     */
    private static function path(string $path): string {
        $path = AppProjects::path($path);
        if ($path === null || $path === '') {
            throw new AppChatError(AppChatError::PATH);
        }
        foreach (explode('/', $path) as $part) {
            $name = strtolower(rtrim((string) preg_replace('/[\x{200c}-\x{200f}\x{202a}-\x{202e}\x{2060}-\x{206f}\x{feff}]/u', '', explode(':', $part)[0]), '. '));
            if ($name === '.git' || preg_match('/^(git|gi[0-9a-f]{4})~\d+$/D', $name) === 1) {
                throw new AppChatError(AppChatError::PATH);
            }
        }
        return $path;
    }
}
