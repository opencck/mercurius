<?php

declare(strict_types=1);

namespace OpenCCK\Sandbox;

use OpenCCK\Domain\Agent\SandboxLimits;

/**
 * File operations in the member's home. Paths are relative to the home or absolute inside it.
 */
interface FileStore {
    /**
     * @return array{text: string, totalLines: int, startLine: int}
     * @throws SandboxError
     */
    public function read(int $memberId, SandboxLimits $limits, string $path, int $startLine, int $maxLines): array;

    /** @throws SandboxError */
    public function write(int $memberId, SandboxLimits $limits, string $path, string $content): void;

    /** @throws SandboxError */
    public function replace(int $memberId, SandboxLimits $limits, string $path, string $old, string $new): void;

    /**
     * Several replacements in one file, all of them or none.
     *
     * @param list<\OpenCCK\TextEdit\Edit> $edits
     * @return array{spots: list<array{line: int, count: int, how: string}>, changed: bool}
     * @throws SandboxError
     */
    public function edit(int $memberId, SandboxLimits $limits, string $path, array $edits): array;

    /**
     * @return list<array{path: string, type: string, size: int, modified?: int}> modified — seconds since the epoch
     * @throws SandboxError
     */
    public function list(int $memberId, SandboxLimits $limits, string $path, int $depth): array;

    /**
     * What a command of the core prints, whole up to $maxBytes: for reading the folder for a person, not for the agent.
     * Neither the quota nor the number of commands at once is counted.
     *
     * @param string $cwd relative to the home or absolute inside it
     * @param positive-int $timeoutSeconds
     * @param positive-int $maxBytes
     * @return array{exitCode: int, out: string, cut: bool, timedOut: bool}
     * @throws SandboxError
     */
    public function look(int $memberId, SandboxLimits $limits, string $command, string $cwd, int $timeoutSeconds, int $maxBytes): array;

    public function usage(int $memberId): int;

    /**
     * The file whole, as bytes, up to $maxBytes.
     *
     * @throws SandboxError
     */
    public function fetch(int $memberId, SandboxLimits $limits, string $path, int $maxBytes): string;

    /**
     * The file as a stream: the process whose stdout is its bytes, and its size; refused over $maxBytes.
     *
     * @return array{\Amp\Process\Process, int}
     * @throws SandboxError
     */
    public function openRead(int $memberId, SandboxLimits $limits, string $path, int $maxBytes): array;

    /**
     * Writes a stream of $size bytes into the folder; the quota is checked first.
     *
     * @throws SandboxError
     */
    public function writeFrom(int $memberId, SandboxLimits $limits, string $path, \Amp\ByteStream\ReadableStream $body, int $size): void;
}
