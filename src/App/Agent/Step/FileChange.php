<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Step;

use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Machine\MachinePaths;

/**
 * What a call changed in one file, ready to be kept and shown: the path, the counts and the lines. Secrets are masked
 * before the comparison; a place of secrets and a file that is not text get no lines, a long difference is cut.
 *
 * spec: brief/client-app.md#подробности-шага
 */
final class FileChange {
    /** a file larger than this is not read for the difference */
    public const READ_MAX = 262_144;
    private const LINES_MAX = 400;
    private const LINE_MAX = 2000;
    private const BYTES_MAX = 65_536;
    private const PATH_MAX = 1024;

    /** @param list<array{k: string, t: string, o?: int, n?: int}> $lines */
    private function __construct(
        public readonly string $path,
        public readonly bool $new,
        public readonly ?int $added,
        public readonly ?int $removed,
        public readonly array $lines,
        /** lines of the difference left out */
        public readonly int $more = 0,
    ) {}

    /**
     * @param string|null $before the file as it was; null — there was none
     * @param bool $known false — what was there is not known (too large, not read): only the fact of the change
     */
    public static function of(string $path, ?string $before, string $after, bool $known = true): self {
        $path = self::path($path);
        if (!$known || strlen($before ?? '') > self::READ_MAX || strlen($after) > self::READ_MAX || !self::text($before ?? '') || !self::text($after)) {
            return new self($path, $known && $before === null, null, null, []);
        }
        $diff = LineDiff::between(SecretMasker::mask($before ?? ''), SecretMasker::mask($after));
        if (MachinePaths::secret($path)) {
            return new self($path, $before === null, $diff['added'], $diff['removed'], []);
        }
        $lines = [];
        $bytes = 0;
        foreach ($diff['lines'] as $line) {
            if (mb_strlen($line['t']) > self::LINE_MAX) {
                $line['t'] = mb_substr($line['t'], 0, self::LINE_MAX) . '…';
            }
            $bytes += strlen($line['t']) + 24;
            if (count($lines) >= self::LINES_MAX || $bytes > self::BYTES_MAX) {
                break;
            }
            $lines[] = $line;
        }
        return new self($path, $before === null, $diff['added'], $diff['removed'], $lines, count($diff['lines']) - count($lines));
    }

    /** The path as it may be shown: one line without signs that turn or hide a text. */
    private static function path(string $path): string {
        $clean = preg_replace('~[\x00-\x1F\x7F]|\p{Cf}~u', '', mb_scrub($path)) ?? '';
        return mb_substr(SecretMasker::mask($clean), 0, self::PATH_MAX);
    }

    private static function text(string $content): bool {
        return !str_contains($content, "\0") && mb_check_encoding($content, 'UTF-8');
    }

    /** @return array{path: string, new: bool, added: ?int, removed: ?int, lines: list<array{k: string, t: string, o?: int, n?: int}>, more: int} */
    public function toArray(): array {
        return ['path' => $this->path, 'new' => $this->new, 'added' => $this->added, 'removed' => $this->removed, 'lines' => $this->lines, 'more' => $this->more];
    }
}
