<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Sandbox;

use Amp\ByteStream\ReadableStream;
use Amp\Cancellation;
use OpenCCK\Domain\Agent\SandboxLimits;

/**
 * Reading a folder of the sandbox for a person: what a command written by the core prints, whole up to a bound, and a
 * file as a stream. Not for tools: the command is never the agent's.
 *
 * spec: brief/agent-loop.md#чтение-папки-для-человека
 */
interface LooksInSandbox {
    /**
     * @param positive-int $timeoutSeconds
     * @param positive-int $maxBytes
     * @return array{exitCode: int, out: string, cut: bool, timedOut: bool} `cut` — it printed more than $maxBytes
     * @throws SandboxFailure
     */
    public function look(int $holder, SandboxLimits $limits, string $command, string $cwd, int $timeoutSeconds, int $maxBytes, Cancellation $cancellation): array;

    /**
     * A file as it is read, never whole in the memory; refused over $maxBytes.
     *
     * @return array{ReadableStream, int} the bytes and how many there are
     * @throws SandboxFailure
     */
    public function open(int $holder, SandboxLimits $limits, string $path, int $maxBytes, Cancellation $cancellation): array;
}
