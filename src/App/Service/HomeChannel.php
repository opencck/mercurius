<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

/**
 * The messenger a participant is reached in when no chat is given: the private chat a job reports to, the inbox of a
 * participant, the notice about memory rules. The setting `HOME_CHANNEL` names it; without it — Telegram, when it is
 * connected, otherwise the first connected channel.
 *
 * spec: brief/channels.md#домашний-канал — a setting, not the name of Telegram in the code
 */
final class HomeChannel {
    /** the home when the setting names none: the spec's default while it is connected */
    public const PREFERRED = 'telegram';

    /** @param list<string> $connected the names of the messenger channels of the instance, in their order */
    public static function choose(?string $setting, array $connected): string {
        $setting = trim($setting ?? '');
        if ($setting !== '' && in_array($setting, $connected, true)) {
            return $setting;
        }
        if (in_array(self::PREFERRED, $connected, true) || $connected === []) {
            return self::PREFERRED;
        }
        return $connected[0];
    }
}
