<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Step;

use Amp\Cancellation;
use OpenCCK\App\Agent\Sandbox\Sandbox;
use OpenCCK\App\Agent\Sandbox\SandboxFailure;
use OpenCCK\Domain\Agent\SandboxLimits;

/**
 * A file as it was before a call changes it. Not knowing it never stops the call: the step then tells only that the
 * file was written.
 *
 * spec: brief/client-app.md#подробности-шага
 */
final class FileBefore {
    /** @param string|null $content null with `known` — there was no such file */
    public function __construct(
        public readonly bool $known,
        public readonly ?string $content = null,
    ) {}

    public static function inSandbox(Sandbox $sandbox, int $holder, SandboxLimits $limits, string $path, Cancellation $cancellation): self {
        try {
            return new self(true, $sandbox->fetch($holder, $limits, $path, FileChange::READ_MAX, $cancellation));
        } catch (SandboxFailure) {
            // no file, or one too large to read: the folder tells which
        }
        $folder = dirname(str_replace('\\', '/', $path));
        try {
            foreach ($sandbox->list($holder, $limits, $folder, 1, $cancellation) as $entry) {
                if (basename($entry['path']) === basename(str_replace('\\', '/', $path))) {
                    return new self(false);
                }
            }
        } catch (SandboxFailure) {
            // no folder: the write makes it
        }
        return new self(true);
    }

    /** The change that made $after of it. */
    public function changed(string $path, string $after): FileChange {
        return FileChange::of($path, $this->content, $after, $this->known);
    }
}
