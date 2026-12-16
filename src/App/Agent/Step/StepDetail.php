<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Step;

use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Agent\Tool\Sandbox\SandboxTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\Sandbox\Workspace;

/**
 * What a call did, beyond its line: the files it changed, the beginning and the end of what a command printed. A tool gives it with
 * its result; it is kept apart from the conversation, never reaches the model, and is shown only to who may see the
 * place it is about (`scope`).
 *
 * spec: brief/client-app.md#подробности-шага
 */
final class StepDetail {
    private const OUTPUT_LINES = 10;
    /** the last lines kept besides the first: an error is at the end more often */
    private const TAIL_LINES = 190;
    /** all the lines of an output kept */
    private const OUTPUT_BYTES = 32_768;
    private const LINE_MAX = 500;
    private const COMMAND_MAX = 2000;
    private const FILES_MAX = 20;
    /** all the files of one step */
    private const BYTES_MAX = 131_072;

    /**
     * @param list<FileChange> $files
     * @param list<string> $output the first lines
     * @param list<string> $tail the last lines, none of them among the first
     */
    private function __construct(
        /** `member:<n>`, `project:<n>` or `owners`: whose folder or machine it is about */
        public readonly string $scope,
        public readonly array $files,
        public readonly ?string $command = null,
        public readonly ?int $exit = null,
        public readonly array $output = [],
        public readonly int $total = 0,
        public readonly array $tail = [],
    ) {}

    public static function files(string $scope, FileChange ...$files): self {
        return new self($scope, array_slice(array_values($files), 0, self::FILES_MAX));
    }

    /** @param string $output what it printed, already masked of the secrets the call was given */
    public static function command(string $scope, string $command, ?int $exit, string $output, FileChange ...$files): self {
        $lines = LineDiff::lines(SecretMasker::mask(self::text(rtrim($output))));
        $cut = static fn(string $l): string => mb_strlen($l) > self::LINE_MAX ? mb_substr($l, 0, self::LINE_MAX) . '…' : $l;
        $head = array_map($cut, array_slice($lines, 0, self::OUTPUT_LINES));
        $tail = array_map($cut, array_slice($lines, max(self::OUTPUT_LINES, count($lines) - self::TAIL_LINES)));
        // over the bound the lines nearest to the middle go first: the very end is what tells why a command failed
        $bytes = array_sum(array_map(strlen(...), $head)) + array_sum(array_map(strlen(...), $tail));
        while ($tail !== [] && $bytes > self::OUTPUT_BYTES) {
            $bytes -= strlen(array_shift($tail));
        }
        return new self(
            $scope,
            array_slice(array_values($files), 0, self::FILES_MAX),
            mb_substr(SecretMasker::mask(self::text($command)), 0, self::COMMAND_MAX),
            $exit,
            $head,
            count($lines),
            $tail,
        );
    }

    /** Text a JSON column of PostgreSQL takes: UTF-8 without zero bytes (`find -print0`). */
    private static function text(string $bytes): string {
        return str_replace("\0", '', mb_scrub($bytes));
    }

    /** Whose folder a run works in, in the words of a scope. */
    public static function scopeOf(int $holder): string {
        return match (true) {
            $holder === SandboxTool::AGENT_OWNERS_AREA => 'owners',
            Workspace::isProject($holder) => 'project:' . Workspace::projectOf($holder),
            default => 'member:' . $holder,
        };
    }

    public static function scopeOfRun(ToolContext $context): string {
        return self::scopeOf(SandboxTool::holderOf($context));
    }

    /** The outcome in numbers, safe for everybody who reads the chat. */
    public function note(): string {
        $counted = array_filter($this->files, static fn(FileChange $f): bool => $f->added !== null);
        $parts = [];
        if (count($this->files) > 1) {
            $parts[] = '×' . count($this->files);
        }
        if ($counted !== []) {
            $parts[] = sprintf('+%d −%d', array_sum(array_map(static fn(FileChange $f): int => $f->added ?? 0, $counted)), array_sum(array_map(static fn(FileChange $f): int => $f->removed ?? 0, $counted)));
        }
        if ($this->exit !== null && $this->exit !== 0) {
            $parts[] = 'exit ' . $this->exit;
        }
        return implode(' ', $parts);
    }

    /** @return array{files: list<array<string, mixed>>, command: ?string, exit: ?int, output: list<string>, total: int, tail?: list<string>} */
    public function toArray(): array {
        $files = [];
        $bytes = 0;
        foreach ($this->files as $file) {
            $f = $file->toArray();
            $bytes += strlen((string) json_encode($f, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
            if ($bytes > self::BYTES_MAX) {
                $f['more'] += count($f['lines']);
                $f['lines'] = [];
            }
            $files[] = $f;
        }
        return ['files' => $files, 'command' => $this->command, 'exit' => $this->exit, 'output' => $this->output, 'total' => $this->total]
            + ($this->tail === [] ? [] : ['tail' => $this->tail]);
    }
}
