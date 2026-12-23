<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool;

final class ToolResult {
    public function __construct(
        public readonly string $content,
        public readonly bool $isError = false,
        /** what the call did, for who watches the run: never given to the model; spec: brief/client-app.md#подробности-шага */
        public readonly ?\OpenCCK\App\Agent\Step\StepDetail $step = null,
        /** the text is the agent's own although the tool usually brings outside data: no frame around it */
        public readonly bool $own = false,
    ) {}

    /** A result of a tool of outside data that this time holds only the agent's own text. */
    public static function own(string $content): self {
        return new self($content, own: true);
    }

    public static function ok(string $content, ?\OpenCCK\App\Agent\Step\StepDetail $step = null): self {
        return new self($content, false, $step);
    }

    public static function error(string $content): self {
        return new self($content, true);
    }
}
