<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Step;

/**
 * The number of a step everywhere the client app meets it: in the events of a stream, in a page of the history, in the
 * steps of a run. Made of the run and the call, so a step that ran and then was kept is the same step.
 *
 * spec: brief/client-app.md#порядок-ленты
 */
final class StepKey {
    public static function of(int $run, string $callId): string {
        return 'k' . substr(hash('sha256', $run . "\0" . $callId), 0, 16);
    }
}
