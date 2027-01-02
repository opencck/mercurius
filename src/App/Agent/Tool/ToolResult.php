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
        /** where outside data in the text came from: the run is marked before the model reads it; null — none, or the tool
         *  marks the run itself (ReadsOutside); spec: brief/agent-loop.md#запуск-начатый-внешними-данными */
        public readonly ?string $outside = null,
        /** words of the application about the result: they stand first and outside the frame of outside data, where the
         *  text of the result cannot write them */
        public readonly ?string $notice = null,
        /** the file the whole of it is kept in, from the folder of the member; null — none */
        public readonly ?string $path = null,
        /** the source in the frame of outside data around the text; null — no frame */
        public readonly ?string $frame = null,
        /** the text without the frame and the words of the application: results are compared and made smaller by it; null —
         *  the result may not go into a file */
        public readonly ?string $plain = null,
    ) {}

    public function withNotice(?string $notice): self {
        return new self($this->content, $this->isError, $this->step, $this->own, $this->outside, $notice, $this->path, $this->frame, $this->plain);
    }

    /** The same result with another text, the rest as it was. */
    public function withContent(string $content, ?string $path = null): self {
        return new self($content, $this->isError, $this->step, $this->own, $this->outside, $this->notice, $path ?? $this->path, $this->frame, $this->plain);
    }

    /** A result whose text someone outside wrote, or may have: known only once the call has ended. */
    public static function outside(string $content, string $source): self {
        return new self($content, outside: $source);
    }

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
