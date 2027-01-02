<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper;
use OpenCCK\Domain\Group\TalkLine;

use function Mercurius\I18n\t;

/**
 * What a group said since the agent was last asked there: put before the message that is written into the conversation,
 * as data, and only once.
 *
 * spec: brief/channels.md#разговор-группы
 * ref: references/hermes-agent/gateway/run.py@e96221fa:L1343-L1361 (_wrap_current_message_with_observed_context) — the
 *      observed talk before the current message, each under its own header; here the talk is also in a frame of data
 */
final readonly class GroupTalkBlock {
    /** lines shown at once, and of them to a conversation that has seen none */
    public const LINES = 40;
    public const FIRST = 20;
    private const CHARS = 6000;

    /** @param list<int> $authors members whose lines are shown; 0 — someone who is no member */
    private function __construct(
        public string $text,
        public array $authors,
        /** the last line shown */
        public int $upto,
        /** a line of somebody who is no member, or whose text is not of its sender, is among those shown */
        public bool $outsider = false,
    ) {}

    /**
     * @param list<TalkLine> $lines oldest first
     * @param int $all how many lines there are with those not given
     * @param \Closure(string): int $memberOf the member of a user of the messenger; 0 — none
     * @return self|null null — there is nothing to show
     */
    public static function of(array $lines, int $all, \Closure $memberOf): ?self {
        $shown = [];
        $left = self::CHARS;
        foreach (array_reverse($lines) as $line) {
            $left -= mb_strlen($line->line) + 1;
            if ($left < 0 && $shown !== []) {
                break;
            }
            array_unshift($shown, $line);
        }
        if ($shown === []) {
            return null;
        }
        $hidden = $all - count($shown);
        $talk = t('service.group_gate.poslednie_soobscheniya_gruppy')
            . ($hidden > 0 ? sprintf(t('service.group_gate.talk_earlier'), $hidden) : '')
            . implode("\n", array_map(static fn(TalkLine $line): string => $line->line, $shown));
        $authors = [];
        foreach ($shown as $line) {
            // a copy from another place of the project has no author here: it changes nobody's rights
            if ($line->userId !== '') {
                $authors[$memberOf($line->userId)] = true;
            }
        }
        return new self(UntrustedWrapper::wrap('group-chat', $talk), array_keys($authors), $shown[count($shown) - 1]->id, isset($authors[0]) || in_array(true, array_map(static fn(TalkLine $line): bool => $line->outsider, $shown), true));
    }

    public function before(string $message): string {
        return $this->text . "\n\n" . t('service.group_gate.current_message') . "\n" . $message;
    }
}
