<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Agent;

/** A file the agent sent: where it lies and what it was like then. Chats of every messenger have ids of their own. */
final class SentFile {
    public function __construct(
        public readonly string $chatId,
        public readonly string $messageId,
        /** whose folder of the sandbox the path is in */
        public readonly int $holder,
        public readonly string $path,
        public readonly int $size,
        /** when it was changed last, unix seconds */
        public readonly int $modified,
    ) {}
}
