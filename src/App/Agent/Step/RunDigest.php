<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Step;

use Closure;
use Mercurius\Messenger\StepInfo;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\Domain\Repository\RunStepRepository;

use function Mercurius\I18n\t;
use function Mercurius\I18n\tp;

/**
 * What a run did, counted as its steps end: how many, how many failed, which files changed and by how much. One count
 * for every messenger: the line under an answer, the line of the status, the numbers a peer gets. Never the content of
 * a file or of an output — only names and numbers; in a chat others read, not even the names.
 *
 * spec: brief/channels.md#сводка-хода
 */
final class RunDigest {
    /** files named in the line; the rest is counted */
    private const NAMED = 3;
    private const NAME_MAX = 60;
    /** a run of this many steps is told of even when nothing changed and nothing failed */
    private const MANY = 5;
    /** what a name of a file drops: the marks of markup, of a link and of a line */
    private const DROPPED = '/[\p{Cc}\p{Cf}`*_~\[\]()<>|\\\\:]/u';

    private int $steps = 0;
    private int $failed = 0;
    /** steps that changed files whose details are read again when a digest is recalled */
    private const RECALLED = 50;

    /** @var array<string, array{path: string, name: string, added: ?int, removed: ?int, step: ?int, steps: list<int>}> by path, in the order of the first change */
    private array $files = [];

    /** @param int|null $number the number the details of the step are asked by, when it was kept */
    public function add(bool $failed, StepInfo $info, ?StepDetail $detail, ?int $number): void {
        $this->counted($failed);
        foreach ($detail === null ? [] : $detail->files as $file) {
            $this->changed($file->path, $file->added, $file->removed, $number);
        }
    }

    /**
     * The digest of a run from its kept steps: of one that goes on after a card or a restart, of one asked about later.
     */
    public static function recalled(RunStepRepository $kept, int $runId): self {
        $digest = new self();
        foreach ($kept->ofRun($runId) as $step) {
            if (!$step->isWords()) {
                $digest->counted($step->failed);
            }
        }
        foreach ($kept->changedOfRun($runId, self::RECALLED) as $step) {
            foreach (self::filesOf($step->detail) as $file) {
                $digest->changed($file['path'], $file['added'], $file['removed'], $step->id);
            }
        }
        return $digest;
    }

    /**
     * The files of a kept detail, what is not of their form left out.
     *
     * @param array<string, mixed>|null $detail
     * @return list<array{path: string, added: ?int, removed: ?int, lines: list<array{k: string, t: string, o: ?int, n: ?int}>}>
     */
    public static function filesOf(?array $detail): array {
        $int = static fn(mixed $v): ?int => is_int($v) ? $v : null;
        /** @var \Closure(mixed): list<array<array-key, mixed>> $list */
        $list = static fn(mixed $v): array => is_array($v) ? array_values(array_filter($v, is_array(...))) : [];
        $out = [];
        foreach ($list(($detail ?? [])['files'] ?? null) as $file) {
            $path = $file['path'] ?? null;
            if (!is_string($path)) {
                continue;
            }
            $lines = [];
            foreach ($list($file['lines'] ?? null) as $line) {
                /** @psalm-suppress MixedAssignment checked right below */
                [$kind, $text] = [$line['k'] ?? null, $line['t'] ?? null];
                if (is_string($kind) && is_string($text)) {
                    $lines[] = ['k' => $kind, 't' => $text, 'o' => $int($line['o'] ?? null), 'n' => $int($line['n'] ?? null)];
                }
            }
            $out[] = ['path' => $path, 'added' => $int($file['added'] ?? null), 'removed' => $int($file['removed'] ?? null), 'lines' => $lines];
        }
        return $out;
    }

    private function counted(bool $failed): void {
        $this->steps++;
        if ($failed) {
            $this->failed++;
        }
    }

    private function changed(string $path, ?int $added, ?int $removed, ?int $number): void {
        $known = $this->files[$path] ?? null;
        $this->files[$path] = [
            'path' => $path,
            'name' => self::name($path),
            'added' => $added === null ? $known['added'] ?? null : ($known['added'] ?? 0) + $added,
            'removed' => $removed === null ? $known['removed'] ?? null : ($known['removed'] ?? 0) + $removed,
            'step' => $number ?? $known['step'] ?? null,
            'steps' => [...($known['steps'] ?? []), ...($number === null ? [] : [$number])],
        ];
    }

    /** @return list<array{path: string, name: string, added: ?int, removed: ?int, steps: list<int>}> the changed files, in order */
    public function files(): array {
        $out = [];
        foreach ($this->files as $f) {
            $out[] = ['path' => $f['path'], 'name' => $f['name'], 'added' => $f['added'], 'removed' => $f['removed'], 'steps' => $f['steps']];
        }
        return $out;
    }

    public function steps(): int {
        return $this->steps;
    }

    /** @return array{steps: int, failed: int, changed: int} what a peer of the network may know of the work */
    public function counts(): array {
        return ['steps' => $this->steps, 'failed' => $this->failed, 'changed' => count($this->files)];
    }

    /**
     * For the line of the status while the run goes on: no names; `$running` — the step that has begun and not ended;
     * `$link` — the address of the run, then the line is Markdown.
     */
    public function progress(int $running = 0, ?string $link = null): string {
        $step = t('run.digest.step', ['count' => $this->steps + $running]);
        return implode(' · ', [$link === null ? $step : sprintf('[%s](%s)', $step, $link), ...($this->files === [] ? [] : [tp('run.digest.files', count($this->files))])]);
    }

    /** Whether the run is worth a line under its answer: `always` — any step, `off` — never, else what changed, failed or was long. */
    public function worthTelling(string $mode): bool {
        return match ($mode) {
            'off' => false,
            'always' => $this->steps > 0,
            default => $this->files !== [] || $this->failed > 0 || $this->steps >= self::MANY,
        };
    }

    /**
     * The line under an answer, in Markdown. In a chat others read there is no name of a file, only the way to the
     * details; the address is the caller's (null — no links), the text of a link is ours.
     *
     * @param (Closure(?int): string)|null $link the address of the run, or of a step of it
     * @param string $span how long the turn went and when it ended (TurnClock); '' — not said
     */
    public function line(bool $shared, ?Closure $link, string $span = ''): string {
        $steps = tp('run.digest.steps', $this->steps);
        $parts = [$link !== null && !$shared ? sprintf('[%s](%s)', $steps, $link(null)) : $steps];
        if ($this->files !== []) {
            $changed = tp('run.digest.files', count($this->files));
            if (!$shared) {
                $named = [];
                foreach (array_slice($this->files, 0, self::NAMED) as $file) {
                    $name = $link !== null && $file['step'] !== null ? sprintf('[%s](%s)', $file['name'], $link($file['step'])) : '`' . $file['name'] . '`';
                    $named[] = $file['added'] === null ? $name : sprintf('%s +%d −%d', $name, $file['added'], $file['removed'] ?? 0);
                }
                if (count($this->files) > self::NAMED) {
                    $named[] = t('run.digest.more', ['count' => count($this->files) - self::NAMED]);
                }
                $changed .= ': ' . implode(', ', $named);
            }
            $parts[] = $changed;
        }
        if ($this->failed > 0) {
            $parts[] = t('run.digest.failed', ['count' => $this->failed]);
        }
        if ($span !== '') {
            $parts[] = $span;
        }
        if ($shared && $link !== null) {
            $parts[] = sprintf('[%s](%s)', t('run.digest.details'), $link(null));
        }
        return implode(' · ', $parts);
    }

    /** The name of a file without its folders, safe inside a message: no secret, no markup, one short line. */
    private static function name(string $path): string {
        $base = preg_replace('~^.*[/\\\\]~s', '', rtrim($path, '/\\')) ?? $path;
        $clean = preg_replace(self::DROPPED, '', SecretMasker::mask($base)) ?? '';
        $clean = trim(preg_replace('/\s+/u', ' ', $clean) ?? '');
        if (mb_strlen($clean) > self::NAME_MAX) {
            $clean = mb_substr($clean, 0, self::NAME_MAX - 1) . '…';
        }
        return $clean === '' ? '?' : $clean;
    }
}
