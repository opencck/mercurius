<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent;

/**
 * The size of the system prompt and the tools out of the counts of a provider: what the smallest request took less its
 * messages. A share of the whole by characters drifts as the conversation grows, since Russian text and JSON weigh
 * differently; a segment does not.
 *
 * spec: brief/agent-loop.md#постоянная-часть-отрезком
 * ref: references/kimi-code/packages/agent-core-v2/src/session/tokenCounting/tokenCountingAgentModel.ts@a6ac07d:L148-L157
 *      — the count of the provider is the base and only what was added is estimated by characters; here the same is done
 *      backwards, for the part that stands before the messages
 */
final readonly class FixedSegment {
    /** two requests closer than this tell nothing of how many tokens a character takes */
    private const LEAST = 2000;

    private function __construct(
        public int $tokens,
        /** whether the weight of the messages was measured too, not guessed */
        public bool $measured,
    ) {}

    /**
     * @param non-empty-list<array{tokens: int, chars: int}> $requests what requests with the same prompt and tools took,
     *        and how many characters their messages had
     */
    public static function of(array $requests): self {
        $small = $large = $requests[0];
        foreach ($requests as $request) {
            $small = $request['chars'] < $small['chars'] ? $request : $small;
            $large = $request['chars'] > $large['chars'] ? $request : $large;
        }
        $chars = $large['chars'] - $small['chars'];
        $tokens = $large['tokens'] - $small['tokens'];
        $measured = $chars >= self::LEAST && $tokens > 0;
        $messages = $measured ? $small['chars'] * $tokens / $chars : $small['chars'] / FixedPart::CHARS_PER_TOKEN;
        return new self(max(0, min($small['tokens'], $small['tokens'] - (int) round($messages))), $measured);
    }
}
