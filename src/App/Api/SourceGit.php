<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Amp\Cancellation;
use Closure;
use OpenCCK\App\Agent\Sandbox\FolderGit;
use OpenCCK\App\Agent\Sandbox\GitQuestion;
use OpenCCK\App\Agent\Sandbox\GitReading;
use OpenCCK\App\Agent\Sandbox\SandboxFailure;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\Domain\Entity\Member;
use Psr\Log\LoggerInterface;

/**
 * git of a source for a person in the client app: its repositories, the state of the files, what changed in one, a file
 * as it was; making and taking away the repository of a project's folder. The rights are those of the explorer, asked at
 * every call; a place of secrets keeps its rule for changes and for old versions too.
 *
 * spec: brief/client-app.md#чтение-git-в-песочнице
 */
final class SourceGit {
    /** bytes of a state in one answer */
    private const ANSWER_MAX = 700_000;
    /** commits a page may stand from the first one */
    private const SKIP_MAX = 100_000;
    /** the same under a path, where the list is made from its beginning every time */
    private const SKIP_PATH_MAX = 5_000;

    /** @param Closure(Member, string): bool $changes whether a member may change the files of a context */
    public function __construct(
        private readonly FileExplorer $explorer,
        private readonly FolderGit $folders,
        private readonly Closure $changes,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @return array{items: list<array<string, mixed>>, off: bool, make: bool, act: bool} `off` — the folder is marked to
     *         have none; `make` — the member may make a repository here; `act` — may change those that are
     * @throws AppChatError
     */
    public function repos(Member $m, string $source, Cancellation $cancellation): array {
        $told = GitReading::toldRepos($this->explorer->git($m, $source, GitQuestion::repos(), $cancellation)['out']);
        if (FileExplorer::ofMachine($source)) {
            // a repository on a machine is made by its person there
            return ['items' => $told['items'], 'off' => false, 'make' => false, 'act' => $this->explorer->acts($m, $source)];
        }
        [$context, $holder] = $this->explorer->place($m, $source, 'git.repos');
        return [
            'items' => $told['items'],
            'off' => $told['none'],
            'make' => \OpenCCK\Sandbox\Workspace::isProject($holder) && ($this->changes)($m, $context),
            'act' => ($this->changes)($m, $context),
        ];
    }

    /**
     * @return array{items: list<array{path: string, index: ?string, work: ?string, from?: string}>, more: bool, ...<string, mixed>}
     * @throws AppChatError
     */
    public function status(Member $m, string $source, string $repo, Cancellation $cancellation): array {
        $repo = $this->path($repo, true);
        $told = $this->inRepo($m, $source, GitQuestion::status($repo), $cancellation);
        $status = GitReading::toldStatus($told['out']) ?? throw new AppChatError(AppChatError::FOLDER);
        $bytes = 0;
        $fits = static function (mixed $one) use (&$bytes): bool {
            $bytes += strlen(json_encode($one, JSON_THROW_ON_ERROR)) + 1;
            return $bytes <= self::ANSWER_MAX;
        };
        [$items, $ignored] = [[], []];
        foreach ($status['items'] as $one) {
            if (!$fits($one)) {
                break;
            }
            $items[] = $one;
        }
        foreach ($status['ignored'] as $one) {
            if (!$fits($one)) {
                break;
            }
            $ignored[] = $one;
        }
        $more = $status['more'] || $told['cut'] || count($items) < count($status['items']) || count($ignored) < count($status['ignored']);
        return ['items' => $items, 'ignored' => $ignored, 'more' => $more] + $status;
    }

    /**
     * @return array<string, mixed> `consent` — the changes of a place of secrets wait for the member's word
     * @throws AppChatError
     */
    public function diff(Member $m, string $source, string $repo, string $path, string $base, bool $consent, Cancellation $cancellation, string $revision = '', string $from = ''): array {
        [$repo, $path, $from] = [$this->path($repo, true), $this->path($path), $from === '' ? '' : $this->path($from)];
        $known = $base === 'parent' ? self::hash($revision) : in_array($base, ['index', 'staged', 'head'], true) || GitReading::snapshot($base) !== null || self::hash($base);
        if (!$known) {
            throw new AppChatError(AppChatError::PATH);
        }
        // the name it had before tells of a place of secrets as well as the one it has
        $waits = $this->waits($m, $source, $repo, $path, $consent);
        if (($from !== '' && $this->waits($m, $source, $repo, $from, $consent)) || $waits) {
            return ['path' => $path, 'base' => $base, 'consent' => true];
        }
        return ['path' => $path, 'base' => $base, 'consent' => false]
            + GitReading::toldDiff($this->inRepo($m, $source, GitQuestion::diff($repo, $path, $base, $revision, $from), $cancellation)['out']);
    }

    /**
     * @return array<string, mixed>
     * @throws AppChatError
     */
    public function file(Member $m, string $source, string $repo, string $path, string $revision, bool $consent, Cancellation $cancellation): array {
        [$repo, $path] = [$this->path($repo, true), $this->path($path)];
        if ($revision !== 'index' && GitReading::snapshot($revision) === null && !GitReading::commit($revision)) {
            throw new AppChatError(AppChatError::PATH);
        }
        if ($this->waits($m, $source, $repo, $path, $consent)) {
            return ['path' => $path, 'revision' => $revision, 'consent' => true];
        }
        return ['path' => $path, 'revision' => $revision, 'consent' => false]
            + (GitReading::toldFile($this->inRepo($m, $source, GitQuestion::file($repo, $path, $revision), $cancellation)['out']) ?? throw new AppChatError(AppChatError::FILE));
    }

    /**
     * Commits, the newest first, by pages.
     *
     * spec: brief/client-app.md#панель-истории
     *
     * @param array{path?: string, from?: string, skip?: int, query?: string, by?: string} $o
     * @return array<string, mixed>
     * @throws AppChatError
     */
    public function log(Member $m, string $source, string $repo, array $o, Cancellation $cancellation): array {
        [$repo, $path] = [$this->path($repo, true), $this->path($o['path'] ?? '', true)];
        [$from, $skip, $query] = [$o['from'] ?? '', $o['skip'] ?? 0, trim($o['query'] ?? '')];
        if (($from !== '' && !self::hash($from)) || $skip < 0 || $skip > ($path === '' ? self::SKIP_MAX : self::SKIP_PATH_MAX) || mb_strlen($query) > 200 || preg_match('/[\p{Cc}]/u', $query) !== 0) {
            throw new AppChatError(AppChatError::PATH);
        }
        $by = ($o['by'] ?? '') === 'author' ? 'author' : 'text';
        $told = GitReading::toldLog($this->inRepo($m, $source, GitQuestion::log($repo, $path, $from, $skip, $query, $by), $cancellation)['out'], $path === '' ? 0 : $skip)
            ?? throw new AppChatError(AppChatError::FOLDER);
        $told['items'] = array_map(static fn(array $c): array => ['subject' => SecretMasker::mask($c['subject'])] + $c, $told['items']);
        $bytes = 0;
        foreach ($told['items'] as $i => $one) {
            $bytes += strlen(json_encode($one, JSON_THROW_ON_ERROR)) + 1;
            if ($bytes > self::ANSWER_MAX) {
                $told['items'] = array_slice($told['items'], 0, $i);
                $told['more'] = true;
                break;
            }
        }
        $told['more'] = $told['more'] && ($path === '' || $skip + count($told['items']) <= self::SKIP_PATH_MAX);
        return $told;
    }

    /**
     * @return array<string, mixed>
     * @throws AppChatError
     */
    public function commit(Member $m, string $source, string $repo, string $revision, Cancellation $cancellation): array {
        $repo = $this->path($repo, true);
        if (!self::hash($revision)) {
            throw new AppChatError(AppChatError::PATH);
        }
        $told = GitReading::toldCommit($this->inRepo($m, $source, GitQuestion::commit($repo, $revision), $cancellation)['out']) ?? throw new AppChatError(AppChatError::FOLDER);
        $bytes = 0;
        foreach ($told['files'] as $i => $file) {
            $bytes += strlen(json_encode($file, JSON_THROW_ON_ERROR)) + 1;
            if ($bytes > self::ANSWER_MAX) {
                $told['files'] = array_slice($told['files'], 0, $i);
                $told['more'] = true;
                break;
            }
        }
        return ['subject' => SecretMasker::mask($told['subject']), 'message' => SecretMasker::mask($told['message'])] + $told;
    }

    /** A commit is asked for by its whole hash. */
    private static function hash(string $text): bool {
        return $text !== 'HEAD' && GitReading::commit($text);
    }

    /**
     * Makes the repository of a project's folder; takes the mark "none here" away.
     *
     * spec: brief/scheduler.md#репозиторий-папки-проекта
     *
     * @return array{state: string}
     * @throws AppChatError
     */
    public function create(Member $m, string $source, Cancellation $cancellation): array {
        [$context, $holder, $limits] = $this->changed($m, $source, 'git.create');
        try {
            $state = $this->folders->create($holder, $limits, $cancellation);
        } catch (SandboxFailure) {
            throw new AppChatError(AppChatError::FOLDER);
        }
        $this->logger->notice('App made a repository', ['member' => $m->id, 'context' => $context, 'state' => $state]);
        return ['state' => $state];
    }

    /**
     * Takes away a repository the application made; without $agreed one that holds something answers `asks`.
     *
     * @return array{state: string, commits: ?int, remotes: int}
     * @throws AppChatError
     */
    public function drop(Member $m, string $source, bool $agreed, Cancellation $cancellation): array {
        [$context, $holder, $limits] = $this->changed($m, $source, 'git.drop');
        try {
            $done = $this->folders->drop($holder, $limits, $agreed, $cancellation);
        } catch (SandboxFailure) {
            throw new AppChatError(AppChatError::FOLDER);
        }
        $this->logger->notice('App took a repository away', ['member' => $m->id, 'context' => $context] + $done);
        return $done;
    }

    /**
     * @return array{string, int, \OpenCCK\Domain\Agent\SandboxLimits}
     * @throws AppChatError
     */
    private function changed(Member $m, string $source, string $action): array {
        $place = $this->explorer->place($m, $source, $action);
        if (!($this->changes)($m, $place[0])) {
            throw new AppChatError(AppChatError::FORBIDDEN);
        }
        return $place;
    }

    /** @throws AppChatError */
    private function waits(Member $m, string $source, string $repo, string $path, bool $consent): bool {
        $whole = $repo === '' ? $path : $repo . '/' . $path;
        return $this->explorer->secretIn($m, $source, $whole) && $this->explorer->waits($m, $source, $whole, $consent);
    }

    /**
     * @return array{exitCode: int, out: string, cut: bool, timedOut: bool}
     * @throws AppChatError
     */
    private function inRepo(Member $m, string $source, GitQuestion $question, Cancellation $cancellation): array {
        $told = $this->explorer->git($m, $source, $question, $cancellation);
        // 3 — no repository there, 4 — no such file, revision or snapshot in it
        if ($told['exitCode'] === 3 || $told['exitCode'] === 4) {
            throw new AppChatError(AppChatError::FILE);
        }
        return $told;
    }

    /** @throws AppChatError */
    private function path(string $path, bool $root = false): string {
        $good = AppProjects::path($path);
        return $good === null || ($good === '' && !$root) ? throw new AppChatError(AppChatError::PATH) : $good;
    }
}
