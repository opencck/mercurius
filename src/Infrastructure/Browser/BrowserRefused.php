<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Browser;

use RuntimeException;

/** The browser service answered a call with a refusal: its status and its words for the model. */
final class BrowserRefused extends RuntimeException {
    public function __construct(public readonly int $status, string $message) {
        parent::__construct($message);
    }
}
