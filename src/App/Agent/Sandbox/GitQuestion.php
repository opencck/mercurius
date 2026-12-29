<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Sandbox;

/**
 * A question to git of a source: a command for the sandbox, and the same by name for a machine, whose client asks its git
 * itself and gives back what it printed in the form of the command. `GitReading::told*` takes both apart.
 *
 * spec: brief/client-app.md#чтение-git-в-песочнице
 * spec: brief/connections.md#чтение-git-на-машине
 */
final class GitQuestion {
    /** @param array<string, string|int|bool> $fields */
    private function __construct(
        public readonly string $op,
        public readonly string $command,
        public readonly array $fields = [],
        /** what is read is the content of a file, not names */
        public readonly bool $content = false,
        /** asked only of a machine whose client says `git.branches` */
        public readonly bool $later = false,
    ) {}

    public static function repos(): self {
        return new self('repos', GitReading::repos());
    }

    public static function status(string $repo): self {
        return new self('status', GitReading::status($repo), ['repo' => $repo]);
    }

    public static function diff(string $repo, string $path, string $base, string $revision = '', string $from = ''): self {
        return new self('diff', GitReading::diff($repo, $path, $base, $revision, $from), ['repo' => $repo, 'path' => $path, 'base' => $base, 'revision' => $revision, 'from' => $from], true, $revision !== '' && $base !== 'parent');
    }

    public static function file(string $repo, string $path, string $revision): self {
        return new self('file', GitReading::file($repo, $path, $revision), ['repo' => $repo, 'path' => $path, 'revision' => $revision], true);
    }

    public static function log(string $repo, string $path, string $from, int $skip, string $query, string $by, bool $all = false, string $without = ''): self {
        // an older client refuses a field it does not know
        $more = ($all ? ['all' => true] : []) + ($without === '' ? [] : ['without' => $without]);
        return new self('log', GitReading::log($repo, $path, $from, $skip, $query, $by, $all, $without), ['repo' => $repo, 'path' => $path, 'from' => $from, 'skip' => $skip, 'query' => $query, 'by' => $by] + $more, later: $more !== []);
    }

    public static function branches(string $repo): self {
        return new self('branches', GitReading::branches($repo), ['repo' => $repo], later: true);
    }

    public static function compare(string $repo, string $from, string $to): self {
        return new self('compare', GitReading::compare($repo, $from, $to), ['repo' => $repo, 'from' => $from, 'revision' => $to], later: true);
    }

    public static function blame(string $repo, string $path): self {
        return new self('blame', GitReading::blame($repo, $path), ['repo' => $repo, 'path' => $path], true, true);
    }

    public static function commit(string $repo, string $revision): self {
        return new self('commit', GitReading::show($repo, $revision), ['repo' => $repo, 'revision' => $revision]);
    }
}
