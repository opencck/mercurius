<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool;

use Amp\NullCancellation;
use OpenCCK\App\Agent\Sandbox\Sandbox;
use OpenCCK\App\Agent\Sandbox\SandboxFailure;
use OpenCCK\App\Agent\Tool\Sandbox\SandboxTool;
use OpenCCK\App\Service\PolicyService;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Repository\MemberRepository;
use OpenCCK\Domain\Repository\ResultFileRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Takes away the files of results whose term is over, as each member in their own home: also those of the projects they
 * hold, where results lay before. The command is constant; a link put in place of the folder is not followed.
 *
 * spec: brief/agent-loop.md#файлы-результатов
 */
final class ResultCleaner {
    /** `find` does not follow a link it is given, nor one it meets */
    public const COMMAND = 'for d in .mercurius/results projects/*/.mercurius/results; do [ -d "$d" ] && [ ! -L "$d" ] && find "$d" -xdev -type f -name "*.txt" -mtime +%1$d -delete '
        . '&& find "$d" -xdev -mindepth 1 -type d -empty -delete; done 2>/dev/null; true';

    public function __construct(
        private readonly MemberRepository $members,
        private readonly PolicyService $policies,
        private readonly Sandbox $sandbox,
        private readonly ResultFileRepository $files,
        private readonly LoggerInterface $logger = new NullLogger(),
        /** the register of sent files has a term too */
        private readonly ?\OpenCCK\Domain\Repository\SentFileRepository $sent = null,
    ) {}

    /** @return int homes looked at */
    public function run(): int {
        $this->files->expire(ResultStore::DAYS);
        $this->sent?->expire(\OpenCCK\App\Agent\Media\SentFiles::DAYS);
        $command = self::command();
        $done = 0;
        foreach ($this->members->all() as $member) {
            $limits = $this->policies->forMember($member)->sandbox;
            if ($limits === null || $member->status === MemberStatus::Rejected) {
                continue;
            }
            // the shared folder of the owners held results too
            foreach ([$member->id, ...($member->isAgentOwner() ? [SandboxTool::AGENT_OWNERS_AREA] : [])] as $holder) {
                try {
                    $this->sandbox->exec($holder, $limits, 'results-' . $holder, $command, '.', 60, new NullCancellation());
                    $done++;
                } catch (SandboxFailure $e) {
                    $this->logger->notice('Results were not cleaned', ['holder' => $holder, 'error' => mb_substr($e->getMessage(), 0, 200)]);
                }
            }
        }
        return $done;
    }

    /** What is older than the term: `-mtime +13` is fourteen whole days and more. */
    public static function command(): string {
        return sprintf(self::COMMAND, ResultStore::DAYS - 1);
    }
}
