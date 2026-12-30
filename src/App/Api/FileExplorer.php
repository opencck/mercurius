<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Amp\ByteStream\ReadableStream;
use Amp\Cancellation;
use Amp\Sync\LocalKeyedMutex;
use Closure;
use OpenCCK\App\Agent\Sandbox\GitQuestion;
use OpenCCK\App\Agent\Sandbox\LooksInSandbox;
use OpenCCK\App\Agent\Sandbox\SandboxFailure;
use OpenCCK\App\Machine\MachineExplorer;
use OpenCCK\App\Machine\MachineFailure;
use OpenCCK\App\Machine\MachinePaths;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Agent\WorkContext;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Machine\Machine;
use Psr\Log\LoggerInterface;

/**
 * The files of a context for a person in the client app: what sources there are, folders level by level, what a file is
 * and its content, names by a text. The right is asked at every call, once more when the content goes out; a source
 * the member may not see looks missing. The sandbox reads as the user of the folder, so the kernel keeps every read
 * inside it. A place of secrets is shown by its name; its content — only to who keeps the folder, after a question
 * the app asks, and with a line in the journal. On a machine of another member git is only read, and what starts by itself
 * at its holder's is not changed.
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
    /** names with a dot another member may write on a machine: nothing starts from them */
    private const PLAIN_DOTS = ['.gitignore', '.editorconfig', '.dockerignore'];

    private readonly LocalKeyedMutex $one;
    private ?MachineExplorer $machines = null;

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

    /** spec: brief/connections.md#чтение-git-на-машине */
    public function useMachines(MachineExplorer $machines): void {
        $this->machines = $machines;
    }

    public function hasMachines(): bool {
        return $this->machines !== null;
    }

    /**
     * `why` — why a machine is not read now: `offline`, or `old` — its client does not know how.
     *
     * @return list<array{id: string, kind: string, online: bool, name?: string, holder?: string, why?: string}>
     * @throws AppChatError
     */
    public function sources(Member $m, string $context): array {
        $this->seen($m, $context, 'sources');
        $items = ($this->folder)($context) === null ? [] : [['id' => self::PREFIX . $context, 'kind' => 'sandbox', 'online' => true]];
        foreach ($this->machines?->in($m, $context) ?? [] as [$machine]) {
            $why = $this->machines?->why($machine);
            $items[] = ['id' => sprintf('machine:%d:%s', $machine->id, $context), 'kind' => 'machine', 'online' => $why === null, 'name' => mb_substr(mb_scrub($machine->name), 0, 100)]
                + ($machine->memberId === $m->id ? [] : ['holder' => mb_substr(mb_scrub($this->machines?->holder($machine) ?? ''), 0, 100)])
                + ($why === null ? [] : ['why' => $why]);
        }
        return $items;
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
        $read = $this->onMachine($m, $source, $context, static fn(MachineExplorer $on, Machine $at, string $dir): array => $on->list($at, $dir, $asked, $cancellation))
            ?? SourceShell::listed($this->look($context, SourceShell::list($asked), $cancellation)['out']);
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
        $told = $this->onMachine($m, $source, $context, static fn(MachineExplorer $on, Machine $at, string $dir): array => $on->about($at, $dir, $path, $cancellation), AppChatError::FILE);
        if ($told === null) {
            $told = SourceShell::told($this->look($context, SourceShell::about($path), $cancellation)['out']);
            $told = $told === null ? null : ['text' => self::text($told['head'], $told['size'])] + $told;
        }
        // where the file really lies must be a path as well: the content is taken by it
        if ($told === null || AppProjects::path($told['real']) === null) {
            throw new AppChatError(AppChatError::FILE);
        }
        $secret = $this->secretIn($m, $source, $path) || $this->secretIn($m, $source, $told['real']);
        $waits = $secret && $this->waits($m, $source, $path, $consent);
        return [
            'path' => $path,
            'size' => $told['size'],
            'modified' => $told['modified'],
            'kind' => $waits ? 'unknown' : ($told['text'] ? 'text' : 'binary'),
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
        // the folder of a machine belongs to its holder, whoever keeps the project
        $context = $this->contextOf($m, $source, 'read');
        if (self::ofMachine($source) ? ($this->holds($m, $source) ?? throw new AppChatError(AppChatError::NOT_FOUND)) === false : !($this->keeps)($m, $context)) {
            $this->logger->notice('App secret file refused', ['member' => $m->id, 'source' => $source, 'path' => $path]);
            throw new AppChatError(AppChatError::FORBIDDEN);
        }
        if ($consent) {
            $this->logger->notice('App secret file read', ['member' => $m->id, 'source' => $source, 'path' => $path]);
        }
        return !$consent;
    }

    /**
     * What git prints to a question about a source, by the rights of the member.
     *
     * @return array{exitCode: int, out: string, cut: bool, timedOut: bool}
     * @throws AppChatError
     */
    public function git(Member $m, string $source, GitQuestion $question, Cancellation $cancellation): array {
        $context = $this->contextOf($m, $source, 'git.' . $question->op);
        return $this->onMachine($m, $source, $context, static fn(MachineExplorer $on, Machine $at, string $dir): array => $on->git($m, $at, $dir, $question, $cancellation), AppChatError::FILE)
            ?? $this->look($context, $question->command, $cancellation);
    }

    /**
     * A deed of git on a machine, by the rights of the member; null — the source is not one.
     *
     * @param array<string, mixed> $fields
     * @return array{code: int, out: string}|null
     * @throws AppChatError
     */
    public function act(Member $m, string $source, string $op, array $fields, float $seconds, Cancellation $cancellation): ?array {
        $context = $this->contextOf($m, $source, 'git.' . $op);
        // git there goes by the name and the access of the holder
        if (self::ofMachine($source) && $this->holds($m, $source) === false) {
            throw new AppChatError(AppChatError::FORBIDDEN);
        }
        return $this->onMachine($m, $source, $context, static fn(MachineExplorer $on, Machine $at, string $dir): array => $on->act($m, $at, $dir, $op, $fields, $seconds, $cancellation), AppChatError::FORBIDDEN);
    }

    /**
     * The same for an edit of a file: the state it ended with.
     *
     * @param array<string, string> $fields
     * @throws AppChatError
     */
    public function edit(Member $m, string $source, string $op, array $fields, float $seconds, Cancellation $cancellation): ?string {
        $context = $this->contextOf($m, $source, 'edit.' . $op);
        if (self::ofMachine($source) && $this->holds($m, $source) === false) {
            $this->mayTouch($m, $source, $context, array_intersect_key($fields, ['path' => 1, 'to' => 1]));
        }
        $told = $this->onMachine($m, $source, $context, static fn(MachineExplorer $on, Machine $at, string $dir): array => [$on->edit($m, $at, $dir, $op, $fields, $seconds, $cancellation)], AppChatError::FORBIDDEN);
        return $told[0] ?? null;
    }

    /**
     * The folders of a machine a device shows: a change there is told as `explorer.changed`. In the sandbox a change is
     * told anyway.
     *
     * @param list<string> $paths
     * @return int seconds it goes; 0 — there is nothing to watch
     * @throws AppChatError
     */
    public function watch(Member $m, string $source, int $device, array $paths, Cancellation $cancellation): int {
        $asked = [];
        foreach ($paths as $path) {
            $asked[] = AppProjects::path($path) ?? throw new AppChatError(AppChatError::PATH);
        }
        if (count($asked) > MachineExplorer::WATCH_FOLDERS) {
            throw new AppChatError(AppChatError::PATH);
        }
        $context = $this->contextOf($m, $source, 'watch');
        return $this->onMachine($m, $source, $context, static fn(MachineExplorer $on, Machine $at, string $dir): array => [$on->watch($at, $dir, $device, $asked, $cancellation)])[0] ?? 0;
    }

    /** Whether the client of a machine does deeds of git. */
    public function acts(Member $m, string $source): bool {
        return $this->can($m, $source, 'git.act');
    }

    /** Whether a machine is the member's own; null — it is none of those they reach. */
    public function holds(Member $m, string $source): ?bool {
        foreach ($this->machines?->in($m, $this->contextOf($m, $source, 'read')) ?? [] as [$machine]) {
            if (str_starts_with($source, 'machine:' . $machine->id . ':')) {
                return $machine->memberId === $m->id;
            }
        }
        return null;
    }

    /**
     * What another member may change on a machine: files of the folder of a project, but nothing its holder's programs start
     * from — entries of MCP, skills, hooks, the settings of an editor or a shell all lie under names with a dot.
     *
     * spec: brief/connections.md#машина-участника-для-проекта
     *
     * @param array<string, string> $paths
     * @throws AppChatError
     */
    private function mayTouch(Member $m, string $source, string $context, array $paths): void {
        $good = str_starts_with($context, 'project:');
        foreach ($paths as $path) {
            $parts = explode('/', $path);
            foreach ($parts as $i => $part) {
                $plain = $i === count($parts) - 1 && in_array($part, self::PLAIN_DOTS, true);
                // a name with signs that are not seen, or the short name of Windows, stands for another one
                $good = $good && ($plain || !str_starts_with(ltrim($part), '.')) && preg_match('/[\p{C}]|~\d/u', $part) === 0;
            }
        }
        if (!$good) {
            $this->logger->notice('App explorer refused a change on a machine of another member', ['member' => $m->id, 'source' => mb_substr($source, 0, 60), 'paths' => $paths]);
            throw new AppChatError(AppChatError::FORBIDDEN);
        }
    }

    /** Whether the client of a machine says it does something, and the member may have it done. */
    public function can(Member $m, string $source, string $capability): bool {
        if ($this->holds($m, $source) === false && ($capability === 'git.act' || ($capability === 'explore.edit' && !str_contains($source, ':project:')))) {
            return false;
        }
        foreach ($this->machines?->in($m, $this->contextOf($m, $source, $capability)) ?? [] as [$machine]) {
            if (str_starts_with($source, 'machine:' . $machine->id . ':')) {
                return in_array($capability, $machine->capabilities, true);
            }
        }
        return false;
    }

    /**
     * The context of a source the member sees.
     *
     * @throws AppChatError
     */
    public function context(Member $m, string $source, string $action): string {
        return $this->contextOf($m, $source, $action);
    }

    public static function ofMachine(string $source): bool {
        return str_starts_with($source, 'machine:');
    }

    /**
     * The context of a source of the sandbox and whose folder it is.
     *
     * @return array{string, int, SandboxLimits}
     * @throws AppChatError
     */
    public function place(Member $m, string $source, string $action): array {
        $context = $this->contextOf($m, $source, $action);
        if (self::ofMachine($source)) {
            throw new AppChatError(AppChatError::FORBIDDEN);
        }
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
            if (self::ofMachine($source) ? $this->holds($m, $source) !== true && $this->secretIn($m, $source, $path) : self::secret($path) && !($this->keeps)($m, $context)) {
                return null;
            }
            $read = $this->onMachine($m, $source, $context, static fn(MachineExplorer $on, Machine $at, string $dir): array => $on->read($m, $at, $dir, $path, $cancellation));
            if ($read !== null) {
                return [...$read, basename($path)];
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
        $found = $this->onMachine($m, $source, $context, static fn(MachineExplorer $on, Machine $at, string $dir): array => $on->find($at, $dir, $query, $cancellation))
            ?? SourceShell::found($this->look($context, SourceShell::find($query), $cancellation)['out']);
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
     * The same for a path of a source: the folder of a machine may itself lie in a place of secrets, and to another member
     * the entries of MCP there are one, for the keys in them.
     *
     * @throws AppChatError
     */
    public function secretIn(Member $m, string $source, string $path): bool {
        if (self::secret($path)) {
            return true;
        }
        $context = $this->contextOf($m, $source, 'read');
        foreach (self::ofMachine($source) ? ($this->machines?->in($m, $context) ?? []) : [] as [$machine, $dir]) {
            if ($source === sprintf('machine:%d:%s', $machine->id, $context) && (MachinePaths::secret(rtrim($dir, '/\\') . '/' . $path) || ($machine->memberId !== $m->id && MachinePaths::instructions('/' . $path) === 'mcp'))) {
                return true;
            }
        }
        return false;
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
        $context = match (true) {
            str_starts_with($source, self::PREFIX) => substr($source, strlen(self::PREFIX)),
            preg_match('/^machine:\d{1,10}:(.+)$/D', $source, $p) === 1 => $p[1],
            default => '',
        };
        $this->seen($m, $context, $action);
        return $context;
    }

    /**
     * The same on a machine; null — the source is not one. Whose the machine is and which folder it has in the context is
     * asked at every call: another's looks missing.
     *
     * @template T of array
     * @param Closure(MachineExplorer, Machine, string): T $do
     * @param AppChatError::FOLDER|AppChatError::FILE|AppChatError::FORBIDDEN $refused what a refusal of the machine means to the person
     * @return T|null
     * @throws AppChatError
     */
    private function onMachine(Member $m, string $source, string $context, Closure $do, string $refused = AppChatError::FOLDER): ?array {
        if (!self::ofMachine($source)) {
            return null;
        }
        foreach ($this->machines?->in($m, $context) ?? [] as [$machine, $dir]) {
            if ($this->machines === null || $source !== sprintf('machine:%d:%s', $machine->id, $context)) {
                continue;
            }
            if ($this->machines->why($machine) !== null) {
                throw new AppChatError(AppChatError::MACHINE);
            }
            try {
                return $do($this->machines, $machine, $dir);
            } catch (MachineFailure $e) {
                $this->logger->notice('App explorer: the machine did not answer', ['machine' => $machine->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
                throw new AppChatError($e->lost ? AppChatError::MACHINE : ($e->refused ? $refused : AppChatError::FOLDER));
            }
        }
        $this->logger->notice('App explorer refused', ['member' => $m->id, 'source' => mb_substr(mb_scrub($source), 0, 60)]);
        throw new AppChatError(AppChatError::NOT_FOUND);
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
