<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Sandbox;

use Amp\Cancellation;
use OpenCCK\Domain\Agent\SandboxLimits;

/**
 * The sandbox as the core sees it: every call names the member and their limits. Paths are relative to the
 * member's home or absolute inside it.
 *
 * spec: brief/agent-loop.md#участники-и-лимиты-в-песочнице
 */
interface Sandbox {
    /**
     * @param positive-int $timeoutSeconds
     * @throws SandboxFailure
     */
    public function exec(int $memberId, SandboxLimits $limits, string $callId, string $command, string $cwd, int $timeoutSeconds, Cancellation $cancellation): CommandOutcome;

    /**
     * @param int $startLine from one; below zero — from the end: −100 is the last hundred lines
     * @return array{text: string, totalLines: int, startLine: int} startLine — the number of the first line read
     * @throws SandboxFailure
     */
    public function read(int $memberId, SandboxLimits $limits, string $path, int $startLine, int $maxLines, Cancellation $cancellation): array;

    /** @throws SandboxFailure */
    public function write(int $memberId, SandboxLimits $limits, string $path, string $content, Cancellation $cancellation): void;

    /**
     * Writes bytes as they are (a binary file).
     *
     * @throws SandboxFailure
     */
    public function put(int $memberId, SandboxLimits $limits, string $path, string $bytes, Cancellation $cancellation): void;

    /** @throws SandboxFailure */
    public function replace(int $memberId, SandboxLimits $limits, string $path, string $old, string $new, Cancellation $cancellation): void;

    /**
     * Several replacements in one file, all of them or none.
     *
     * @param list<\OpenCCK\TextEdit\Edit> $edits
     * @return array{spots: list<array{line: int, count: int, how: string}>, changed: bool}
     * @throws SandboxFailure
     */
    public function edit(int $memberId, SandboxLimits $limits, string $path, array $edits, Cancellation $cancellation): array;

    /**
     * @return list<array{path: string, type: string, size: int, modified?: int}> modified — seconds since the epoch
     * @throws SandboxFailure
     */
    public function list(int $memberId, SandboxLimits $limits, string $path, int $depth, Cancellation $cancellation): array;

    /**
     * The whole file as bytes, up to $maxBytes.
     *
     * @throws SandboxFailure
     */
    public function fetch(int $memberId, SandboxLimits $limits, string $path, int $maxBytes, Cancellation $cancellation): string;
}
