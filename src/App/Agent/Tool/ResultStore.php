<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool;

use Amp\Cancellation;
use Closure;
use OpenCCK\App\Agent\Sandbox\Sandbox;
use OpenCCK\App\Agent\Sandbox\SandboxFailure;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Repository\ResultFileRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function Mercurius\I18n\t;

/**
 * The one place that writes and reads the files of results. They lie in the folder of the member whose run it is, not in the
 * folder of the project: a project has one user of the system, and the output of one member would be open to the others.
 * Whether a file holds outside data is known by the hash of its text, so a file changed or planted is never taken for the
 * agent's own.
 *
 * spec: brief/agent-loop.md#файлы-результатов
 * ref: references/hermes-agent/tools/tool_result_storage.py@e96221fa:L265-L275 (_safe_result_filename) — there a file is named
 *      by the call and nothing is known of where its text came from; here by the text, with a register
 */
final class ResultStore {
    public const DAYS = 14;
    private const HOLDER_BYTES = 100_000_000;
    private const HOLDER_FILES = 1000;
    /** ref: references/hermes-agent/tools/environments/base_output.py@e96221fa:L35 (_SPILL_CAP_CHARS) — five million characters */
    private const FILE_CHARS = 5_000_000;
    /** any file of FILE_CHARS characters comes whole */
    private const READ_BYTES = 20_100_000;

    /** @param (Closure(int): ?string)|null $outsideOf where outside data came into a run from; null — nowhere */
    public function __construct(
        private readonly Sandbox $sandbox,
        private readonly ResultFileRepository $files,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly ?Closure $outsideOf = null,
    ) {}

    /** @var array<int, true> holders whose folder of results is kept out of git, as this process knows */
    private array $ignored = [];

    /** Keeps a result, secrets masked; null — there is nowhere to keep it. */
    public function keep(string $text, ?string $frame, ?string $outside, ToolContext $context): ?KeptResult {
        $limits = $context->policy?->sandbox;
        if ($limits === null) {
            return null;
        }
        $text = SecretMasker::maskOutput($text);
        if (mb_strlen($text) > self::FILE_CHARS) {
            $head = mb_substr($text, 0, self::FILE_CHARS);
            $line = strrpos($head, "\n");
            $text = ($line === false ? $head : substr($head, 0, $line)) . "\n" . t('tool.result_store.file_cut');
        }
        $hash = hash('sha256', $text);
        $path = ResultFiles::path($hash);
        $holder = $context->member->id;
        try {
            if (!isset($this->ignored[$holder])) {
                // a repository the person makes in their folder does not take the results in
                $this->sandbox->write($holder, $limits, ResultFiles::DIR . '/.gitignore', "*\n", $context->cancellation);
                $this->ignored[$holder] = true;
            }
            $this->sandbox->write($holder, $limits, $path, $text, $context->cancellation);
        } catch (SandboxFailure $e) {
            $this->logger->warning('Could not keep a tool result', ['run' => $context->runId, 'error' => mb_substr($e->getMessage(), 0, 200)]);
            return null;
        }
        $this->files->save($holder, $hash, strlen($text), $frame, $outside ?? ($this->outsideOf === null ? null : ($this->outsideOf)($context->runId)));
        $this->evict($holder, $limits, $context->cancellation);
        return new KeptResult($path, $text);
    }

    /**
     * The whole of a kept result of this member. A text the register does not know is somebody's from outside.
     *
     * @return array{text: string, frame: ?string, outside: ?string}|null null — there is no such file
     * @throws SandboxFailure the sandbox did not answer
     */
    public function read(string $path, int $holder, SandboxLimits $limits, Cancellation $cancellation): ?array {
        try {
            $text = $this->sandbox->fetch($holder, $limits, $path, self::READ_BYTES, $cancellation);
        } catch (SandboxFailure $e) {
            if ($e->getCode() === SandboxFailure::UNREACHABLE) {
                throw $e;
            }
            return null;
        }
        $known = $this->files->find($holder, hash('sha256', $text));
        return ['text' => $text] + ($known ?? ['frame' => 'result file', 'outside' => 'result file']);
    }

    private function evict(int $holder, SandboxLimits $limits, Cancellation $cancellation): void {
        $names = array_map(ResultFiles::path(...), array_filter($this->files->evict($holder, self::HOLDER_BYTES, self::HOLDER_FILES), static fn(string $hash): bool => preg_match('~^[0-9a-f]{64}$~D', $hash) === 1));
        if ($names === []) {
            return;
        }
        try {
            $this->sandbox->exec($holder, $limits, 'results-' . $holder, 'rm -f -- ' . implode(' ', $names), '.', 30, $cancellation);
        } catch (SandboxFailure) {
            // the cleaner takes them by their age
        }
    }
}
