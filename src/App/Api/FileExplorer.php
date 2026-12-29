<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Amp\ByteStream\ReadableStream;
use Amp\Cancellation;
use Amp\Sync\LocalKeyedMutex;
use Closure;
use OpenCCK\App\Agent\Sandbox\LooksInSandbox;
use OpenCCK\App\Agent\Sandbox\SandboxFailure;
use OpenCCK\App\Machine\MachinePaths;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Agent\WorkContext;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use Psr\Log\LoggerInterface;

/**
 * The files of a context for a person in the client app: what sources there are, folders level by level, what a file is
 * and its content, names by a text. The right is asked at every call, once more when the content goes out; a source
 * the member may not see looks missing. The sandbox reads as the user of the folder, so the kernel keeps every read
 * inside it. A place of secrets is shown by its name; its content — only to who keeps the folder, after a question
 * the app asks, and with a line in the journal.
 *
 * spec: brief/client-app.md#источники-файлов
 * spec: brief/client-app.md#права-обозревателя
 * spec: brief/client-app.md#места-секретов-в-обозревателе
 */
final class FileExplorer {
    /** folders one call reads */
    public const FOLDERS_MAX = 16;
    /** bytes of the folders in one answer: what does not fit is asked for again */
    public const ANSWER_MAX = 700_000;
    public const QUERY_MAX = 200;
    /** the largest file that goes to a person */
    public const FILE_MAX = 2_147_483_648;
    private const SECONDS = 30;
    private const PREFIX = 'sandbox:';

    private readonly LocalKeyedMutex $one;

    /**
     * @param Closure(Member, string): bool $sees whether a member sees a context
     * @param Closure(Member, string): bool $keeps whether a member keeps the folder of a context: the one it belongs to
     * @param Closure(string): ?array{int, SandboxLimits} $folder whose folder a context has in the sandbox, and its limits
     */
    public function __construct(
        private readonly LooksInSandbox $sandbox,
        private readonly Closure $sees,
        private readonly Closure $keeps,
        private readonly Closure $folder,
        private readonly LoggerInterface $logger,
    ) {
        $this->one = new LocalKeyedMutex();
    }

    /**
     * @return list<array{id: string, kind: string, online: bool}>
     * @throws AppChatError
     */
    public function sources(Member $m, string $context): array {
        $this->seen($m, $context, 'sources');
        return ($this->folder)($context) === null ? [] : [['id' => self::PREFIX . $context, 'kind' => 'sandbox', 'online' => true]];
    }

    /**
     * Folders of a source, one level each. `state`: `ready`; `failed` — not a folder here; `later` — it did not fit the
     * answer. `more` — entries past the bound.
     *
     * @param list<string> $paths
     * @return list<array{path: string, state: string, repo?: bool, more?: int, items?: list<array<string, mixed>>}>
     * @throws AppChatError
     */
    public function list(Member $m, string $source, array $paths, Cancellation $cancellation): array {
        $asked = [];
        foreach ($paths as $path) {
            $asked[] = AppProjects::path($path) ?? throw new AppChatError(AppChatError::PATH);
        }
        if ($asked === [] || count($asked) > self::FOLDERS_MAX) {
            throw new AppChatError(AppChatError::PATH);
        }
        $context = $this->contextOf($m, $source, 'list');
        $read = SourceShell::listed($this->look($context, SourceShell::list($asked), $cancellation)['out']);
        $out = [];
        $bytes = 0;
        foreach ($asked as $i => $path) {
            if (!array_key_exists($i, $read)) {
                $out[] = ['path' => $path, 'state' => 'later'];
                continue;
            }
            $folder = $read[$i];
            if ($folder === null) {
                $out[] = ['path' => $path, 'state' => 'failed'];
                continue;
            }
            $items = array_map(static fn(array $e): array => ['name' => $e['name'], 'kind' => $e['kind'], 'size' => $e['size'], 'modified' => $e['modified']]
                + ($e['repo'] ? ['repo' => true] : [])
                + (self::secret($path === '' ? $e['name'] : $path . '/' . $e['name']) ? ['secret' => true] : []), $folder['items']);
            $row = ['path' => $path, 'state' => 'ready', 'repo' => $folder['repo'], 'more' => max(0, $folder['count'] - count($items)), 'items' => $items];
            $size = strlen(json_encode($row, JSON_THROW_ON_ERROR));
            // the first one always goes: a folder alone is below the text of the protocol
            if ($bytes > 0 && $bytes + $size > self::ANSWER_MAX) {
                $out[] = ['path' => $path, 'state' => 'later'];
                continue;
            }
            $bytes += $size;
            $out[] = $row;
        }
        return $out;
    }

    /**
     * What a file is. `consent` — the content of a place of secrets waits for the member's word; `file` — what a ticket
     * is issued for, null while it waits.
     *
     * @return array{path: string, size: int, modified: int, kind: string, secret: bool, consent: bool, file: ?string}
     * @throws AppChatError
     */
    public function about(Member $m, string $source, string $path, bool $consent, Cancellation $cancellation): array {
        $path = AppProjects::path($path) ?? throw new AppChatError(AppChatError::PATH);
        if ($path === '') {
            throw new AppChatError(AppChatError::PATH);
        }
        $context = $this->contextOf($m, $source, 'read');
        $told = SourceShell::told($this->look($context, SourceShell::about($path), $cancellation)['out']);
        // where the file really lies must be a path as well: the content is taken by it
        if ($told === null || AppProjects::path($told['real']) === null) {
            throw new AppChatError(AppChatError::FILE);
        }
        $secret = self::secret($path) || self::secret($told['real']);
        $waits = $secret && $this->waits($m, $source, $path, $consent);
        return [
            'path' => $path,
            'size' => $told['size'],
            'modified' => $told['modified'],
            'kind' => $waits ? 'unknown' : (self::text($told['head'], $told['size']) ? 'text' : 'binary'),
            'secret' => $secret,
            'consent' => $waits,
            'file' => $waits ? null : $told['real'],
        ];
    }

    /**
     * The content of a place of secrets is asked for: a refusal to who does not keep the folder, true — it waits for the
     * word of who does, false — the word is given, and the journal has a line.
     *
     * spec: brief/client-app.md#места-секретов-в-обозревателе
     *
     * @throws AppChatError
     */
    public function waits(Member $m, string $source, string $path, bool $consent): bool {
        if (!($this->keeps)($m, $this->contextOf($m, $source, 'read'))) {
            $this->logger->notice('App secret file refused', ['member' => $m->id, 'source' => $source, 'path' => $path]);
            throw new AppChatError(AppChatError::FORBIDDEN);
        }
        if ($consent) {
            $this->logger->notice('App secret file read', ['member' => $m->id, 'source' => $source, 'path' => $path]);
        }
        return !$consent;
    }

    /**
     * What a command of the core prints in the root of a source, by the rights of the member.
     *
     * @return array{exitCode: int, out: string, cut: bool, timedOut: bool}
     * @throws AppChatError
     */
    public function told(Member $m, string $source, string $action, string $command, Cancellation $cancellation): array {
        return $this->look($this->contextOf($m, $source, $action), $command, $cancellation);
    }

    /**
     * The context of a source and whose folder it is.
     *
     * @return array{string, int, SandboxLimits}
     * @throws AppChatError
     */
    public function place(Member $m, string $source, string $action): array {
        $context = $this->contextOf($m, $source, $action);
        return [$context, ...$this->folderOf($context)];
    }

    /**
     * The content by a ticket: the rights of now, not of when it was given.
     *
     * @param string $path where the file really lies, as `about` told
     * @return array{ReadableStream, int, string}|null the bytes, how many and the name; null — not theirs or gone
     */
    public function open(Member $m, string $source, string $path, Cancellation $cancellation): ?array {
        try {
            $context = $this->contextOf($m, $source, 'open');
            if (self::secret($path) && !($this->keeps)($m, $context)) {
                return null;
            }
            [$holder, $limits] = $this->folderOf($context);
            [$bytes, $size] = $this->sandbox->open($holder, $limits, $path, self::FILE_MAX, $cancellation);
        } catch (AppChatError | SandboxFailure) {
            return null;
        }
        return [$bytes, $size, basename($path)];
    }

    /**
     * @return array{items: list<array<string, mixed>>, more: bool} more — not everything: the bound or the time
     * @throws AppChatError
     */
    public function find(Member $m, string $source, string $query, Cancellation $cancellation): array {
        $query = trim($query);
        if ($query === '' || strlen($query) > self::QUERY_MAX || !mb_check_encoding($query, 'UTF-8') || preg_match('/\p{Cc}/u', $query) === 1) {
            throw new AppChatError(AppChatError::PATH);
        }
        $context = $this->contextOf($m, $source, 'find');
        $found = SourceShell::found($this->look($context, SourceShell::find($query), $cancellation)['out']);
        return ['items' => array_map(static fn(array $e): array => $e + (self::secret($e['path']) ? ['secret' => true] : []), $found['items']), 'more' => $found['more']];
    }

    /**
     * Whether a path of a source names a place of secrets: the list of machines, and the settings of an environment by
     * any name but a sample.
     *
     * spec: brief/client-app.md#места-секретов-в-обозревателе
     */
    public static function secret(string $path): bool {
        $name = mb_strtolower(basename($path));
        return MachinePaths::secret('/' . $path) || (str_starts_with($name, '.env.') && preg_match('/\.(example|sample|template|dist)$/D', $name) !== 1);
    }

    /**
     * The contexts whose trees show a change in a folder of the sandbox: its own and those its folder lies in.
     *
     * spec: brief/client-app.md#протокол-обозревателя
     *
     * @return list<string>
     */
    public static function contextsOf(int $holder): array {
        return match (true) {
            $holder < 0 => [WorkContext::project(\OpenCCK\Sandbox\Workspace::projectOf($holder)), WorkContext::member(\OpenCCK\Sandbox\Workspace::memberOf($holder)), WorkContext::GLOBAL],
            $holder === 0 => [WorkContext::GLOBAL],
            default => [WorkContext::member($holder), WorkContext::GLOBAL],
        };
    }

    /** Text as an editor shows it: no NUL and UTF-8, though the last character of the beginning may be cut. */
    private static function text(string $head, int $size): bool {
        if (str_contains($head, "\0")) {
            return false;
        }
        for ($cut = 0; $cut <= ($size > strlen($head) ? 3 : 0); $cut++) {
            if (mb_check_encoding($cut === 0 ? $head : substr($head, 0, -$cut), 'UTF-8')) {
                return true;
            }
        }
        return false;
    }

    /** @throws AppChatError */
    private function contextOf(Member $m, string $source, string $action): string {
        $context = str_starts_with($source, self::PREFIX) ? substr($source, strlen(self::PREFIX)) : '';
        $this->seen($m, $context, $action);
        return $context;
    }

    /** @throws AppChatError */
    private function seen(Member $m, string $context, string $action): void {
        if ($m->status !== MemberStatus::Active || preg_match('/^(member:\d{1,10}|project:\d{1,10}|global)$/D', $context) !== 1 || !($this->sees)($m, $context)) {
            $this->logger->notice('App explorer refused', ['member' => $m->id, 'context' => mb_substr(mb_scrub($context), 0, 40), 'action' => $action]);
            throw new AppChatError(AppChatError::NOT_FOUND);
        }
    }

    /**
     * @return array{int, SandboxLimits}
     * @throws AppChatError
     */
    private function folderOf(string $context): array {
        return ($this->folder)($context) ?? throw new AppChatError(AppChatError::FOLDER);
    }

    /**
     * One look at a folder at a time: a tree opened on ten devices does not become ten walks of one disk.
     *
     * @return array{exitCode: int, out: string, cut: bool, timedOut: bool}
     * @throws AppChatError
     */
    private function look(string $context, string $command, Cancellation $cancellation): array {
        [$holder, $limits] = $this->folderOf($context);
        $lock = $this->one->acquire((string) $holder);
        try {
            return $this->sandbox->look($holder, $limits, $command, '.', self::SECONDS, \OpenCCK\Sandbox\Files::LOOK_MAX, $cancellation);
        } catch (SandboxFailure $e) {
            $this->logger->notice('App explorer: the folder was not read', ['context' => $context, 'error' => mb_substr($e->getMessage(), 0, 200)]);
            throw new AppChatError(AppChatError::FOLDER);
        } finally {
            $lock->release();
        }
    }
}
