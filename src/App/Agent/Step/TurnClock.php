<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Step;

use DateTimeImmutable;
use DateTimeZone;

use function Mercurius\I18n\t;

/**
 * The time of a turn as the people of its chat read it: when something began and how long the turn went, in their zone. No
 * seconds: a message of a messenger stands still between its edits, and a second there is wrong as soon as it is read.
 *
 * spec: brief/agent-loop.md#пульс-и-долг-статуса
 */
final class TurnClock {
    public function __construct(
        private readonly DateTimeZone $zone,
        /** when the turn began, before a card or a restart too */
        private readonly float $began,
    ) {}

    /** «18:43» */
    public function at(float $time): string {
        return (new DateTimeImmutable('@' . (int) $time))->setTimezone($this->zone)->format('H:i');
    }

    /** «52 мин»; '' — less than a minute */
    public static function long(float $seconds): string {
        $minutes = intdiv((int) $seconds, 60);
        return match (true) {
            $minutes < 1 => '',
            $minutes < 60 => t('run.digest.minutes', ['count' => $minutes]),
            default => t('run.digest.hours', ['hours' => intdiv($minutes, 60), 'minutes' => $minutes % 60]),
        };
    }

    /** «52 мин · до 18:38»: how long the turn went and when it ended; '' — less than a minute */
    public function span(float $now): string {
        $long = self::long($now - $this->began);
        return $long === '' ? '' : $long . ' · ' . t('run.digest.until', ['time' => $this->at($now)]);
    }
}
