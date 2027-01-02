<?php

declare(strict_types=1);

namespace OpenCCK\Sandbox;

use Amp\NullCancellation;
use OpenCCK\Domain\Agent\SandboxLimits;

use function Mercurius\I18n\t;

/**
 * File operations as the member's user: the kernel enforces the home boundary (homes are 0700), so a symlink
 * to another home or a root-only file fails like it would for the member. Only the size check runs as root.
 *
 * spec: brief/agent-loop.md#исполнитель — paths only inside the member's home; size checked before writing
 */
final class Files implements FileStore {
    private const LIST_LIMIT = 500;
    /** how deep a folder is listed at once: a skill keeps its files in folders of folders */
    public const DEPTH_MAX = 6;
    /** the largest file a read gives (send_file, a download sent on): its base64 must fit the read window whole */
    public const FETCH_MAX = 25_000_000;
    /**
     * Head and tail of the output a read keeps: together they hold the base64 of FETCH_MAX. A window of 4 MB + 4 MB
     * would cut the middle out of a 7.8 MB video, and its base64 would come back broken.
     */
    public const READ_WINDOW = 16_700_000;
    /** the longest output of a look: below the read window, so its beginning is never cut in the middle */
    public const LOOK_MAX = 8_000_000;
    // Below the read window, so a file read for replace always comes back whole.
    private const REPLACE_MAX = 4_000_000;
    private const TIMEOUT = 60;

    private ?CommandRunner $runner = null;

    public function __construct(
        private readonly Workspace $workspace,
        private readonly Users $users,
        private readonly Proc $proc = new Proc(windowBytes: self::READ_WINDOW),
    ) {}

    /** The runner and the file store need each other: the runner asks for usage, files run as the member. */
    public function attach(CommandRunner $runner): void {
        $this->runner = $runner;
    }

    public function read(int $memberId, SandboxLimits $limits, string $path, int $startLine, int $maxLines): array {
        $file = $this->workspace->resolve($memberId, $path);
        // a last line without a line break is a line too: `wc -l` did not count it
        $result = $this->asUser($memberId, $limits, sprintf(
            'test -f %1$s || { echo "not a file" >&2; exit 2; }; n=$(sed -n "$=" < %1$s); n=${n:-0}; s=%2$d; [ "$s" -ge 1 ] || s=$((n + s + 1)); [ "$s" -ge 1 ] || s=1; echo "$n $s"; sed -n "$s,$((s + %3$d))p" < %1$s',
            escapeshellarg($file),
            $startLine,
            $maxLines - 1,
        ));
        if ($result->exitCode !== 0) {
            throw new SandboxError(sprintf(t('sandbox.files.ne_udalos_prochitat'), $path, self::reason($result)), 404);
        }
        [$count, $text] = explode("\n", $result->stdout, 2) + [1 => ''];
        if (!mb_check_encoding($text, 'UTF-8')) {
            throw new SandboxError(sprintf(t('sandbox.files.dvoichnyy_fayl_ego_ne_pokazat'), $path), 409);
        }
        [$total, $from] = explode(' ', trim($count), 2) + [1 => '1'];
        return ['text' => $text, 'totalLines' => (int) $total, 'startLine' => (int) $from];
    }

    /**
     * The whole file as bytes, read as the member: the shell gives it in base64 so binary files come whole.
     *
     * spec: brief/agent-loop.md#файлы-между-ядром-песочницей-и-чатом — a file the agent made goes to the chat
     */
    public function fetch(int $memberId, SandboxLimits $limits, string $path, int $maxBytes): string {
        $file = $this->workspace->resolve($memberId, $path);
        $result = $this->asUser($memberId, $limits, sprintf(
            'test -f %1$s || { echo "not a file" >&2; exit 2; }; s=$(stat -c %%s -- %1$s); [ "$s" -le %2$d ] || { echo "bigger than %2$d bytes" >&2; exit 3; }; base64 -w0 -- %1$s',
            escapeshellarg($file),
            $maxBytes,
        ));
        if ($result->exitCode !== 0) {
            throw new SandboxError(sprintf(t('sandbox.files.ne_udalos_prochitat'), $path, self::reason($result)), $result->exitCode === 3 ? 413 : 404);
        }
        $bytes = base64_decode(trim($result->stdout), true);
        if ($bytes === false) {
            throw new SandboxError(sprintf(t('sandbox.files.ne_udalos_prochitat'), $path, 'base64'), 500);
        }
        return $bytes;
    }

    public function write(int $memberId, SandboxLimits $limits, string $path, string $content): void {
        $file = $this->workspace->resolve($memberId, $path);
        $this->checkRoom($memberId, $limits, strlen($content));
        $result = $this->asUser($memberId, $limits, sprintf(
            'mkdir -p -- %s && cat > %s',
            escapeshellarg(dirname($file)),
            escapeshellarg($file),
        ), $content);
        if ($result->exitCode !== 0) {
            throw new SandboxError(sprintf(t('sandbox.files.ne_udalos_zapisat'), $path, self::reason($result)), 409);
        }
    }

    public function replace(int $memberId, SandboxLimits $limits, string $path, string $old, string $new): void {
        if ($old === '') {
            throw new SandboxError(t('sandbox.files.fragment_dlya_zameny_pust'));
        }
        $text = $this->whole($memberId, $limits, $path);
        $count = substr_count($text, $old);
        if ($count !== 1) {
            throw new SandboxError(sprintf(t('sandbox.files.fragment_vstrechaetsya_v_raz_nuzhno'), $path, $count), 409);
        }
        $this->write($memberId, $limits, $path, str_replace($old, $new, $text));
    }

    /** spec: brief/agent-loop.md#точечная-правка-файла-песочницы */
    public function edit(int $memberId, SandboxLimits $limits, string $path, array $edits): array {
        try {
            $done = \OpenCCK\TextEdit\TextEdit::apply($this->whole($memberId, $limits, $path), $edits);
        } catch (\OpenCCK\TextEdit\EditFailure $e) {
            throw new SandboxError(\OpenCCK\TextEdit\EditWords::failure($e, $path), 409);
        }
        if ($done->changed) {
            $this->write($memberId, $limits, $path, $done->text);
        }
        return ['spots' => $done->spots, 'changed' => $done->changed];
    }

    /** A text file to be changed, never a part of it. */
    private function whole(int $memberId, SandboxLimits $limits, string $path): string {
        $file = $this->workspace->resolve($memberId, $path);
        // The output window keeps at most REPLACE_MAX bytes whole; a bigger file would come back cut and be saved so.
        $result = $this->asUser($memberId, $limits, sprintf(
            'test "$(stat -c %%s -- %1$s)" -le %2$d || { echo too-large >&2; exit 3; }; cat -- %1$s',
            escapeshellarg($file),
            self::REPLACE_MAX,
        ));
        if ($result->exitCode === 3 && str_contains($result->stderr, 'too-large')) {
            throw new SandboxError(sprintf(t('sandbox.files.fayl_bolshe_mb_prav_ego'), $path, intdiv(self::REPLACE_MAX, 1024 * 1024)), 413);
        }
        if ($result->exitCode !== 0) {
            throw new SandboxError(sprintf(t('sandbox.files.ne_udalos_prochitat'), $path, self::reason($result)), 404);
        }
        return $result->stdout;
    }

    public function list(int $memberId, SandboxLimits $limits, string $path, int $depth): array {
        $dir = $this->workspace->resolve($memberId, $path);
        $result = $this->asUser($memberId, $limits, sprintf(
            'find %s -mindepth 1 -maxdepth %d -printf %s | head -n %d',
            escapeshellarg($dir),
            max(1, min(self::DEPTH_MAX, $depth)),
            escapeshellarg('%y\t%s\t%T@\t%P\n'),
            self::LIST_LIMIT,
        ));
        if ($result->exitCode !== 0) {
            throw new SandboxError(sprintf(t('sandbox.files.ne_udalos_prochitat_katalog'), $path, self::reason($result)), 404);
        }
        $entries = [];
        foreach (explode("\n", trim($result->stdout)) as $line) {
            // spec: brief/client-app.md#страница-проекта — the time a file changed, for the files of a project in the client app
            $parts = explode("\t", $line, 4);
            if (count($parts) === 4) {
                $entries[] = ['path' => $parts[3], 'type' => $parts[0] === 'd' ? 'dir' : ($parts[0] === 'l' ? 'link' : 'file'), 'size' => (int) $parts[1], 'modified' => (int) $parts[2]];
            }
        }
        return $entries;
    }

    /** spec: brief/agent-loop.md#чтение-папки-для-человека */
    public function look(int $memberId, SandboxLimits $limits, string $command, string $cwd, int $timeoutSeconds, int $maxBytes): array {
        $result = $this->asUser($memberId, $limits, $command, null, $this->workspace->resolve($memberId, $cwd), $timeoutSeconds);
        $cut = strlen($result->stdout) > $maxBytes;
        return ['exitCode' => $result->exitCode, 'out' => $cut ? substr($result->stdout, 0, $maxBytes) : $result->stdout, 'cut' => $cut, 'timedOut' => $result->timedOut];
    }

    public function usage(int $memberId): int {
        $result = $this->proc->run(['du', '-sb', '--', $this->workspace->home($memberId)], '/', 60);
        return (int) strtok($result->stdout, "\t");
    }

    /** @throws SandboxError */
    /**
     * A file of the folder as a stream: its size is checked first, then `cat` runs as the member and its stdout is
     * the file. Nothing is held in memory: a video of hundreds of megabytes goes through as it is read.
     *
     * spec: brief/channels.md#личные-сообщения-участникам — files of any size, the limit is the messenger's
     *
     * @return array{\Amp\Process\Process, int} the process and the size of the file
     * @throws SandboxError
     */
    public function openRead(int $memberId, SandboxLimits $limits, string $path, int $maxBytes): array {
        $file = $this->workspace->resolve($memberId, $path);
        $checked = $this->asUser($memberId, $limits, sprintf(
            'test -f %1$s || { echo "not a file" >&2; exit 2; }; s=$(stat -c %%s -- %1$s); [ "$s" -le %2$d ] || { echo "bigger than %2$d bytes" >&2; exit 3; }; echo "$s"',
            escapeshellarg($file),
            $maxBytes,
        ));
        if ($checked->exitCode !== 0) {
            throw new SandboxError(sprintf(t('sandbox.files.ne_udalos_prochitat'), $path, self::reason($checked)), $checked->exitCode === 3 ? 413 : 404);
        }
        $process = $this->started($memberId, $limits, 'cat -- ' . escapeshellarg($file));
        $process->getStdin()->end();
        return [$process, (int) trim($checked->stdout)];
    }

    /**
     * Writes a stream of $size bytes into the folder as the member; the quota is checked first, and a stream that
     * brings more than it said is cut.
     *
     * @throws SandboxError
     */
    public function writeFrom(int $memberId, SandboxLimits $limits, string $path, \Amp\ByteStream\ReadableStream $body, int $size): void {
        $file = $this->workspace->resolve($memberId, $path);
        $this->checkRoom($memberId, $limits, $size);
        $process = $this->started($memberId, $limits, sprintf('mkdir -p -- %s && cat > %s', escapeshellarg(dirname($file)), escapeshellarg($file)));
        $stderr = \Amp\async(static fn(): string => \Amp\ByteStream\buffer($process->getStderr()));
        $written = 0;
        try {
            while (($chunk = $body->read()) !== null) {
                $written += strlen($chunk);
                if ($written > $size) {
                    throw new SandboxError(t('sandbox.files.stream_longer'), 400);
                }
                $process->getStdin()->write($chunk);
            }
            $process->getStdin()->end();
        } catch (SandboxError $e) {
            $process->kill();
            throw $e;
        } catch (\Amp\ByteStream\StreamException) {
            // the shell stopped reading: its exit code says why
        }
        $code = $process->join();
        if ($code !== 0) {
            /** @var string $error */
            $error = $stderr->await();
            throw new SandboxError(sprintf(t('sandbox.files.ne_udalos_zapisat'), $path, mb_substr(trim($error), 0, 300)), 500);
        }
    }

    /** The member's shell with the command already written to it; what follows on stdin is the command's input. */
    private function started(int $memberId, SandboxLimits $limits, string $command): \Amp\Process\Process {
        $this->users->ensure($memberId);
        if ($this->runner === null) {
            throw new SandboxError(t('sandbox.files.ispolnitel_ne_nastroen'), 500);
        }
        $process = \Amp\Process\Process::start($this->runner->argv($memberId, $limits, $this->workspace->home($memberId)), $this->workspace->home($memberId));
        $process->getStdin()->write(CommandRunner::input($command));
        return $process;
    }

    private function checkRoom(int $memberId, SandboxLimits $limits, int $adding): void {
        $this->users->ensure($memberId);
        // the owners' area has no quota of its own: its files lie in the members' folders and in the root
        if ($memberId !== Workspace::AGENT_OWNERS && $this->usage($memberId) + $adding > $limits->diskBytes) {
            throw new SandboxError(sprintf(
                t('sandbox.files.rabochiy_katalog_zapolnen_limit_mb'),
                intdiv($limits->diskBytes, 1024 * 1024),
            ), 413);
        }
    }

    /** @param positive-int $timeoutSeconds */
    private function asUser(int $memberId, SandboxLimits $limits, string $command, ?string $stdin = null, ?string $cwd = null, int $timeoutSeconds = self::TIMEOUT): CommandResult {
        $this->users->ensure($memberId);
        if ($this->runner === null) {
            throw new SandboxError(t('sandbox.files.ispolnitel_ne_nastroen'), 500);
        }
        return $this->proc->run(
            $this->runner->argv($memberId, $limits, $cwd ?? $this->workspace->home($memberId)),
            $this->workspace->home($memberId),
            $timeoutSeconds,
            CommandRunner::input($command, $stdin),
            new NullCancellation(),
        );
    }

    private static function reason(CommandResult $result): string {
        $text = trim($result->stderr);
        return $text === '' ? t('sandbox.files.kod') . $result->exitCode : mb_substr($text, 0, 300);
    }
}
