<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Step;

use Mercurius\Messenger\StepInfo;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Agent\Tool\ValidatedCall;

/**
 * A finished call as the observer of a run gets it: what the line of the step says and what is kept behind it.
 *
 * spec: brief/client-app.md#подробности-шага
 */
final class StepOutcome {
    private const TARGET_MAX = 200;
    private const REASON_MAX = 160;
    /** the argument that names what a call works on, the first one given */
    private const TARGETS = ['path', 'command', 'query', 'url', 'pattern', 'name', 'topic', 'task', 'title', 'server', 'machine', 'action'];

    private function __construct(
        public readonly bool $failed,
        public readonly StepInfo $info,
        public readonly ?StepDetail $detail,
    ) {}

    /** What is known of a call before it ran. */
    public static function begun(ValidatedCall $call): StepInfo {
        return self::info($call, '', '', false, false);
    }

    public static function of(ValidatedCall $call, ToolResult $result, bool $approved): self {
        $note = $result->step?->note() ?? '';
        $reason = $result->isError ? self::line(self::unwrapped($result->content), self::REASON_MAX) : '';
        return new self($result->isError, self::info($call, $note, $reason, $result->isError, $approved), $result->step);
    }

    private static function info(ValidatedCall $call, string $note, string $reason, bool $failed, bool $approved): StepInfo {
        $name = $call->call->name;
        $tool = $call->tool;
        if ($tool === null || $call->args === null) {
            return new StepInfo($name, StepKind::Other->value, '', $note, $reason, 'tool:' . $name, false, $approved);
        }
        $danger = $call->danger;
        $kind = StepKind::of($tool, $name, $call->args, $danger);
        return new StepInfo($name, $kind->value, self::target($call->args), $note, $reason, $kind->group($tool, $name), $kind->folds($danger, $failed, $approved), $approved);
    }

    /** What the tool said, without the frame that marks outside data for the model. */
    private static function unwrapped(string $content): string {
        return preg_match('~^<untrusted-data [^>]*>\n[^\n]*\n\n(.*)\n</untrusted-data>~s', $content, $m) === 1 ? $m[1] : $content;
    }

    /** @param array<string, mixed> $args */
    private static function target(array $args): string {
        foreach (self::TARGETS as $name) {
            $value = Args::string($args, $name) ?? '';
            if (trim($value) !== '') {
                return self::line($value, self::TARGET_MAX);
            }
        }
        return '';
    }

    /** One line of a text: masked, without control and hidden signs, cut. */
    private static function line(string $text, int $max): string {
        $one = preg_replace(['~\p{Cf}~u', '~[\s\x00-\x1F\x7F]+~u'], ['', ' '], mb_scrub(SecretMasker::mask($text))) ?? '';
        $one = trim($one);
        return mb_strlen($one) > $max ? mb_substr($one, 0, $max - 1) . '…' : $one;
    }
}
