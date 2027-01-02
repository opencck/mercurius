<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool;

/** A result kept in a file: its path and the text as it was written, with secrets masked. */
final class KeptResult {
    public function __construct(
        public readonly string $path,
        public readonly string $text,
    ) {}
}
