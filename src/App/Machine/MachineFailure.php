<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

/** A transfer or a request to a machine that did not go: the message is for the model and the person. */
final class MachineFailure extends \RuntimeException {
    public function __construct(
        string $message,
        /** the machine said no by its local policy: a refusal with a reason, not a fault */
        public readonly bool $refused = false,
        /** the link was lost on the way: the same may be asked again when the machine is back */
        public readonly bool $lost = false,
    ) {
        parent::__construct($message);
    }
}
