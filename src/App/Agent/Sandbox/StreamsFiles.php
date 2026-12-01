<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Sandbox;

use Amp\Cancellation;
use OpenCCK\Domain\Agent\SandboxLimits;

/**
 * A sandbox that moves a file as a stream between a participant's folder and a local file of the app: a video of
 * hundreds of megabytes never sits in memory whole. The size is limited by where the file goes (the messenger), and by
 * the quota of the folder on the way in.
 *
 * spec: brief/channels.md#личные-сообщения-участникам — files of any size, the limit is the messenger's
 */
interface StreamsFiles {
    /**
     * Copies a file of the folder into $localFile; refuses one bigger than $maxBytes before reading it.
     *
     * @return int its size, bytes
     * @throws SandboxFailure
     */
    public function fetchTo(int $principalId, SandboxLimits $limits, string $path, int $maxBytes, string $localFile, Cancellation $cancellation): int;

    /**
     * Writes $localFile into the folder at $path; the quota of the folder is checked first.
     *
     * @throws SandboxFailure
     */
    public function putFrom(int $principalId, SandboxLimits $limits, string $path, string $localFile, Cancellation $cancellation): void;
}
