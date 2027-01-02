<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Amp\NullCancellation;
use Closure;
use OpenCCK\App\Agent\Sandbox\BackgroundCommands;
use OpenCCK\App\Agent\Sandbox\SandboxFailure;
use OpenCCK\Domain\Agent\BackgroundCommand;
use OpenCCK\Domain\Entity\Member;

/**
 * The commands that go on in the background of a context, for the panel of jobs: what runs, its output, a stop. The rights
 * are those of the tool: the text and the output — for the author and the owners of the agent in their shared context,
 * the rest of a project see that a command runs; a foreign number is not told from one that does not exist.
 *
 * spec: brief/client-app.md#задания-и-службы-в-приложении
 */
final class AppBackground {
    private const OUTPUT = 8000;

    /**
     * @param Closure(Member, string): bool $sees whether a member sees a context
     * @param Closure(BackgroundCommand, Member): bool $stops whether a member may stop a command
     */
    public function __construct(
        private readonly BackgroundCommands $commands,
        private readonly Closure $sees,
        private readonly Closure $stops,
    ) {}

    /** @return list<array<string, mixed>>|null what runs, oldest first; null — no such context for the member */
    public function rows(Member $m, string $context): ?array {
        if (!($this->sees)($m, $context)) {
            return null;
        }
        return array_map(function (BackgroundCommand $c) use ($m): array {
            $text = BackgroundCommands::sees($c, $m);
            return [
                'id' => $c->id,
                'label' => $text ? $this->commands->textOf($c) : '',
                'machine' => $this->commands->machineOf($c),
                'began' => gmdate('Y-m-d\TH:i:s\Z', $c->startedAt->getTimestamp()),
                'life' => $c->lifeSeconds,
                'text' => $text,
                'stop' => ($this->stops)($c, $m),
            ];
        }, $this->commands->runningIn($context));
    }

    /** The end of what it has printed, secrets masked; null — no such command, or not theirs to read. */
    public function output(Member $m, int $id): ?string {
        $command = $this->found($m, $id);
        if ($command === null || !BackgroundCommands::sees($command, $m)) {
            return null;
        }
        try {
            return $this->commands->outputOf($command, self::OUTPUT, new NullCancellation());
        } catch (SandboxFailure $e) {
            return $e->getMessage();
        }
    }

    /** @return array{ok: bool, text: string}|null null — no such command, or no right to stop it */
    public function stop(Member $m, int $id): ?array {
        $command = $this->found($m, $id);
        if ($command === null || !($this->stops)($command, $m)) {
            return null;
        }
        try {
            return ['ok' => true, 'text' => $this->commands->line($this->commands->stop($command), BackgroundCommands::sees($command, $m))];
        } catch (SandboxFailure $e) {
            return ['ok' => false, 'text' => $e->getMessage()];
        }
    }

    private function found(Member $m, int $id): ?BackgroundCommand {
        $command = $this->commands->find($id);
        return $command !== null && ($this->sees)($m, $command->context) ? $command : null;
    }
}
